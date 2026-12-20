<?php declare(strict_types=1);

namespace App\Model\Common;

use Nette;


/**
 * Normalizes subject form data: trims, '' → NULL, unifies IČO/DIČ/PSČ/IBAN.
 */
final class SubjectNormalizer
{
	use Nette\StaticClass;

	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	public static function normalize(array $data, string ...$addressPrefixes): array
	{
		$addressPrefixes = $addressPrefixes ?: [''];

		foreach ($data as $key => $value) {
			if (is_string($value)) {
				$value = trim($value);
				$data[$key] = $value === '' ? null : $value;
			}
		}

		if (isset($data['ico'])) {
			$data['ico'] = CzechIdentifiers::normalizeIco($data['ico']);
		}
		if (isset($data['dic'])) {
			$data['dic'] = CzechIdentifiers::normalizeDic($data['dic']);
		}
		if (isset($data['iban'])) {
			$data['iban'] = CzechIdentifiers::normalizeIban($data['iban']);
		}
		if (isset($data['swift'])) {
			$data['swift'] = strtoupper($data['swift']);
		}
		if (array_key_exists('vat_payer', $data)) {
			$data['vat_payer'] = (bool) $data['vat_payer'];
		}

		foreach ($addressPrefixes as $prefix) {
			if (isset($data[$prefix . 'zip']) && ($data[$prefix . 'country'] ?? 'CZ') === 'CZ') {
				$data[$prefix . 'zip'] = CzechIdentifiers::normalizeZip($data[$prefix . 'zip']);
			}
		}

		return $data;
	}
}
