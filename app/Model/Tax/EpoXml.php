<?php declare(strict_types=1);

namespace App\Model\Tax;

use Nette;
use Nette\Database\Table\ActiveRow;


/** XML for the EPO tax portal: VAT return DPHDP3 and control statement DPHKH1 (validate in EPO). */
final class EpoXml
{
	use Nette\StaticClass;

	public const ReturnVersion = '01.02';
	public const ControlVersion = '03.01';


	/** @param ActiveRow|array<string, mixed> $company */
	public static function vatReturn(ActiveRow|array $company, TaxPeriod $period, VatSummary $s, \DateTimeInterface $filed): string
	{
		$czk = VatSummary::czk(...);
		$result = $s->result();

		return self::document('DPHDP3', self::ReturnVersion, [
			['VetaD', [
				'dokument' => 'DP3',
				'k_uladis' => 'DPH',
				'dapdph_forma' => 'B',
				'typ_platce' => 'P',
				'trans' => $s->invoiceCount || $s->expenseCount ? 'A' : 'N',
				'c_okec' => $company['nace'],
				'rok' => $period->year,
				'mesic' => $period->month,
				'ctvrt' => $period->quarter,
				'd_poddp' => $filed->format('d.m.Y'),
			]],
			['VetaP', self::taxpayer($company)],
			['Veta1', [
				'obrat23' => $czk($s->outBase21),
				'dan23' => $czk($s->outVat21),
				'obrat5' => $czk($s->outBase12),
				'dan5' => $czk($s->outVat12),
			]],
			['Veta4', [
				'pln23' => $czk($s->inBase21),
				'odp_tuz23_nar' => $czk($s->inVat21),
				'pln5' => $czk($s->inBase12),
				'odp_tuz5_nar' => $czk($s->inVat12),
				'odp_sum_nar' => $s->inputVat(),
			]],
			['Veta6', [
				'dan_zocelk' => $s->outputVat(),
				'odp_zocelk' => $s->inputVat(),
				'dano_da' => $result > 0 ? $result : null,
				'dano_no' => $result < 0 ? -$result : null,
			]],
		]);
	}


	/**
	 * Control statement for one month (legal entities) or the quarter (natural persons).
	 * @param ActiveRow|array<string, mixed> $company
	 */
	public static function controlStatement(ActiveRow|array $company, TaxPeriod $period, VatSummary $s, \DateTimeInterface $filed): string
	{
		$amount = fn(int $hundredths): string => number_format($hundredths / 100, 2, '.', '');
		$parts = fn(ControlRow|array $r): array => [
			'zakl_dane1' => $amount(is_array($r) ? $r['base21'] : $r->base21),
			'dan1' => $amount(is_array($r) ? $r['vat21'] : $r->vat21),
			'zakl_dane2' => $amount(is_array($r) ? $r['base12'] : $r->base12),
			'dan2' => $amount(is_array($r) ? $r['vat12'] : $r->vat12),
		];

		$rows = [
			['VetaD', [
				'dokument' => 'KH1',
				'k_uladis' => 'DPH',
				'khdph_forma' => 'B',
				'rok' => $period->year,
				'mesic' => $period->month,
				'ctvrt' => $period->quarter,
				'd_poddp' => $filed->format('d.m.Y'),
			]],
			['VetaP', self::taxpayer($company)],
		];
		foreach ($s->a4 as $i => $row) {
			$rows[] = ['VetaA4', ['c_radku' => $i + 1, 'dic_odb' => $row->dic, 'c_evid_dd' => $row->number,
				'dppd' => $row->date->format('d.m.Y')] + $parts($row) + ['kod_rezim_pl' => '0', 'zdph_44' => 'N']];
		}
		if (array_filter($s->a5)) {
			$rows[] = ['VetaA5', $parts($s->a5)];
		}
		foreach ($s->b2 as $i => $row) {
			$rows[] = ['VetaB2', ['c_radku' => $i + 1, 'dic_dod' => $row->dic, 'c_evid_dd' => $row->number,
				'dppd' => $row->date->format('d.m.Y')] + $parts($row) + ['pomer' => 'N', 'zdph_44' => 'N']];
		}
		if (array_filter($s->b3)) {
			$rows[] = ['VetaB3', $parts($s->b3)];
		}
		$rows[] = ['VetaC', [
			'obrat23' => $amount($s->outBase21),
			'obrat5' => $amount($s->outBase12),
			'pln23' => $amount($s->inBase21),
			'pln5' => $amount($s->inBase12),
		]];

		return self::document('DPHKH1', self::ControlVersion, $rows);
	}


	/**
	 * VetaP – identification of the taxpayer.
	 * @param ActiveRow|array<string, mixed> $company
	 * @return array<string, mixed>
	 */
	private static function taxpayer(ActiveRow|array $company): array
	{
		$person = $company['legal_form'] === 'person';
		$name = trim((string) $company['name']);
		[$street, $houseNumber, $orientation] = self::splitStreet((string) $company['street']);
		$names = preg_split('~\s+~', $name) ?: [$name];

		return [
			'c_ufo' => $company['tax_office'],
			'c_pracufo' => $company['tax_workplace'],
			'dic' => VatFacade::czechDic($company['dic']),
			'typ_ds' => $person ? 'F' : 'P',
			'zkrobchjm' => $person ? null : $name,
			'jmeno' => $person ? (string) array_shift($names) : null,
			'prijmeni' => $person ? implode(' ', $names) : null,
			'ulice' => $street,
			'c_pop' => $houseNumber,
			'c_orient' => $orientation,
			'naz_obce' => $company['city'],
			'psc' => str_replace(' ', '', (string) $company['zip']),
			'stat' => $company['country'] === 'CZ' ? 'ČESKÁ REPUBLIKA' : $company['country'],
			'email' => $company['email'],
			'c_telef' => $company['phone'],
		];
	}


	/** @return array{string, ?string, ?string} "Dlouhá 12/3a" → street, číslo popisné, číslo orientační */
	private static function splitStreet(string $street): array
	{
		if (preg_match('~^(.*?)\s+(\d+[a-zA-Z]?)(?:/(\d+[a-zA-Z]?))?$~u', trim($street), $m)) {
			return [$m[1], $m[2], $m[3] ?? null];
		}
		return [trim($street), null, null];
	}


	/** @param list<array{string, array<string, mixed>}> $rows */
	private static function document(string $type, string $version, array $rows): string
	{
		$xml = new \DOMDocument('1.0', 'UTF-8');
		$xml->formatOutput = true;
		$root = $xml->appendChild($xml->createElement('Pisemnost'));
		$root->setAttribute('nazevSW', 'Účetnictví KasTech');
		$root->setAttribute('verzeSW', '1.0');
		$doc = $root->appendChild($xml->createElement($type));
		$doc->setAttribute('verzePis', $version);

		foreach ($rows as [$name, $attributes]) {
			$element = $doc->appendChild($xml->createElement($name));
			foreach ($attributes as $key => $value) {
				if ($value !== null && $value !== '') {
					$element->setAttribute($key, is_scalar($value) ? (string) $value : '');
				}
			}
		}
		return (string) $xml->saveXML();
	}
}
