<?php declare(strict_types=1);

namespace App\Model\Expense\Extraction;

use App\Model\Common\CzechIdentifiers;
use Nette;


/** Heuristics over the text layer of a Czech invoice PDF. */
final class PdfTextReader
{
	use Nette\StaticClass;

	private const Amount = '-?\d{1,3}(?:[ .]\d{3})+(?:,\d{1,2})?|-?\d+(?:[.,]\d{1,2})?';

	private const Date = '(\d{1,2})\.\s?(\d{1,2})\.\s?(\d{4})';

	private const DateLabels = [
		'issue_date' => 'datum\s+vystaven[íi]|vystaveno|date\s+of\s+issue|issue\s+date',
		'due_date' => 'datum\s+splatnosti|splatnost|due\s+date',
		'taxable_date' => 'DUZP|datum\s+(?:uskute[čc]n[ěe]n[íi]\s+)?zdaniteln\S*\s+pln[ěe]n[íi]|datum\s+zd\.\s*pln',
	];


	/**
	 * @param list<string> $ownIds own IČO/DIČ, never the supplier
	 * @return array<string, string|float>
	 */
	public static function read(string $text, array $ownIds = []): array
	{
		$text = self::normalize($text);
		$fields = [];

		foreach (self::DateLabels as $field => $label) {
			if (preg_match('~(?:' . $label . ')[^\n\d]{0,40}?(?:\n[^\n\d]{0,40}?)?' . self::Date . '~iu', $text, $m)) {
				$fields[$field] = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
			}
		}

		$ownDigits = array_map(fn(string $id): string => (string) preg_replace('~\D~', '', $id), $ownIds);
		preg_match_all('~\bI[ČC]\s*O?\s*[:.]?\s*(\d{8})\b~u', $text, $m);
		foreach ($m[1] as $ico) {
			if (CzechIdentifiers::isValidIco($ico) && !in_array($ico, $ownDigits, true)) {
				$fields['supplier_ico'] = $ico;
				break;
			}
		}

		preg_match_all('~\bDI[ČC]\s*[:.]?\s*((?:CZ|SK)\s?\d{8,10})\b~u', $text, $m);
		$dics = array_values(array_filter(
			array_map(fn(string $dic): string => str_replace(' ', '', $dic), $m[1]),
			fn(string $dic): bool => !in_array(substr($dic, 2), $ownDigits, true),
		));
		$ico = $fields['supplier_ico'] ?? null;
		$dic = current(array_filter($dics, fn(string $dic): bool => $ico !== null && str_contains($dic, $ico))) ?: ($dics[0] ?? null);
		if ($dic !== null) {
			$fields['supplier_dic'] = $dic;
		}

		if (preg_match('~(?:variabiln[íi]\s+symbol|var\.\s*symbol|\bVS)\s*[:.]?\s*(\d{1,10})\b~iu', $text, $m)) {
			$fields['variable_symbol'] = $m[1];
		}
		if (preg_match('~(?:[čc][íi]slo\s+(?:faktury|dokladu)|faktura\s*[-–]?\s*(?:da[ňn]ov[ýy]\s+doklad)?\s*(?:[čc]\.|[čc][íi]slo)|da[ňn]ov[ýy]\s+doklad\s*(?:[čc]\.|[čc][íi]slo)|invoice\s+(?:no\.?|number))\s*[:.]?\s*([A-Z]{0,5}[-/]?\d[\w/-]{1,24})~iu', $text, $m)) {
			$fields['document_number'] = $m[1];
		}

		if (preg_match('~(?:celkem\s+k\s+[úu]hrad[ěe]|k\s+[úu]hrad[ěe]|[čc][áa]stka\s+k\s+[úu]hrad[ěe]|celkem\s+v[čc]etn[ěe]\s+DPH|total\s+due)\s*[:.]?\s*(?:CZK|K[čc])?\s*(' . self::Amount . ')~iu', $text, $m)) {
			$fields['total'] = self::amount($m[1]);
		}

		$fields += self::vatRecap($text);
		$name = self::supplierName($text);
		if ($name !== null) {
			$fields['supplier_name'] = $name;
		}
		return $fields;
	}


	/** @return array<string, float> per rate from the last line where base × rate ≈ VAT */
	private static function vatRecap(string $text): array
	{
		$result = [];
		foreach (explode("\n", $text) as $line) {
			if (!preg_match_all('~\b(21|12|15|10)\s*%~', $line, $rates)) {
				continue;
			}
			preg_match_all('~(?<![\d,.])(' . self::Amount . ')(?![\d%])~', (string) preg_replace('~\b\d{1,2}\s*%~', ' ', $line), $m);
			$amounts = array_map(self::amount(...), $m[1]);
			foreach (array_unique($rates[1]) as $rate) {
				for ($i = 0; $i < count($amounts) - 1; $i++) {
					$base = $amounts[$i];
					$vat = $amounts[$i + 1];
					if ($base != 0 && abs($base * (int) $rate / 100 - $vat) <= 1) {
						$result['base_' . $rate] = $base;
						$result['vat_' . $rate] = $vat;
						break;
					}
				}
			}
		}
		return $result;
	}


	private static function supplierName(string $text): ?string
	{
		if (!preg_match('~\b(?:dodavatel|prodávající|supplier)\b\s*:?\s*\n?([^\n]+)~iu', $text, $m)) {
			return null;
		}
		$name = trim($m[1]);
		return preg_match('~\p{L}{2}~u', $name) && !preg_match('~^(?:I[ČC]|DI[ČC]|odb[ěe]ratel)~iu', $name)
			? mb_substr($name, 0, 255)
			: null;
	}


	private static function normalize(string $text): string
	{
		$text = str_replace(["\u{A0}", "\u{202F}", "\t", "\r"], [' ', ' ', ' ', ''], $text);
		return (string) preg_replace('~ {2,}~', ' ', $text);
	}


	private static function amount(string $value): float
	{
		$value = str_replace(' ', '', $value);
		if (str_contains($value, ',')) {
			$value = str_replace(['.', ','], ['', '.'], $value);
		} elseif (preg_match('~\.\d{3}(?:\.|$)~', $value)) {
			$value = str_replace('.', '', $value);
		}
		return (float) $value;
	}
}
