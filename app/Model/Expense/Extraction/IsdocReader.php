<?php declare(strict_types=1);

namespace App\Model\Expense\Extraction;

use Nette;


/** Reads an ISDOC invoice (Czech XML standard, isdoc.cz); namespace-version agnostic. */
final class IsdocReader
{
	use Nette\StaticClass;

	public static function isIsdoc(string $content): bool
	{
		$head = ltrim(substr($content, 0, 2000), "\xEF\xBB\xBF \t\r\n");
		return str_starts_with($head, '<') && str_contains($head, 'isdoc.cz/namespace');
	}


	/** @return array<string, string|float> */
	public static function read(string $xml): array
	{
		$dom = new \DOMDocument;
		if (!@$dom->loadXML($xml, LIBXML_NONET)) {
			return [];
		}
		$xpath = new \DOMXPath($dom);
		$get = function (string $path, ?\DOMNode $context = null) use ($xpath): ?string {
			$query = implode('/', array_map(fn(string $name): string => "*[local-name()='$name']", explode('/', $path)));
			$nodes = $xpath->query(($context ? '' : '/') . $query, $context);
			$node = $nodes ? $nodes->item(0) : null;
			$value = $node instanceof \DOMNode ? trim((string) $node->textContent) : '';
			return $value !== '' ? $value : null;
		};

		$sign = $get('Invoice/DocumentType') === '2' ? -1 : 1; // 2 = credit note
		$supplier = 'Invoice/AccountingSupplierParty/Party';
		$payment = 'Invoice/PaymentMeans/Payment/Details';
		$fields = array_filter([
			'document_number' => $get('Invoice/ID'),
			'issue_date' => $get('Invoice/IssueDate'),
			'taxable_date' => $get('Invoice/TaxPointDate'),
			'due_date' => $get("$payment/PaymentDueDate"),
			'variable_symbol' => $get("$payment/VariableSymbol"),
			'supplier_name' => $get("$supplier/PartyName/Name"),
			'supplier_ico' => $get("$supplier/PartyIdentification/ID"),
			'supplier_dic' => $get("$supplier/PartyTaxScheme/CompanyID"),
			'description' => $get('Invoice/InvoiceLines/InvoiceLine/Item/Description'),
		], fn(?string $value): bool => $value !== null);

		foreach ($xpath->query("/*[local-name()='Invoice']/*[local-name()='TaxTotal']/*[local-name()='TaxSubTotal']") ?: [] as $subTotal) {
			if (!$subTotal instanceof \DOMElement) {
				continue;
			}
			$rate = (int) round((float) $get('TaxCategory/Percent', $subTotal));
			$base = $sign * (float) $get('TaxableAmount', $subTotal);
			$vat = $sign * (float) $get('TaxAmount', $subTotal);
			if ($base == 0 && $vat == 0) {
				continue;
			}
			$fields['base_' . $rate] = ($fields['base_' . $rate] ?? 0) + $base;
			if ($rate !== 0) {
				$fields['vat_' . $rate] = ($fields['vat_' . $rate] ?? 0) + $vat;
			}
		}

		$total = $get('Invoice/LegalMonetaryTotal/TaxInclusiveAmount') ?? $get('Invoice/LegalMonetaryTotal/PayableAmount');
		if ($total !== null) {
			$fields['total'] = $sign * (float) $total;
		}
		return $fields;
	}
}
