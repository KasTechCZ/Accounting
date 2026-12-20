<?php declare(strict_types=1);

namespace App\Model\Common;

use Nette;


/**
 * Normalization and validation of Czech business identifiers.
 */
final class CzechIdentifiers
{
	use Nette\StaticClass;

	public static function normalizeIco(string $ico): string
	{
		$ico = preg_replace('~\s+~', '', $ico);
		return ctype_digit($ico) && strlen($ico) < 8 ? str_pad($ico, 8, '0', STR_PAD_LEFT) : $ico;
	}


	/** IČO: 8 digits, the last one is a mod-11 checksum. */
	public static function isValidIco(string $ico): bool
	{
		$ico = self::normalizeIco($ico);
		if (!preg_match('~^\d{8}$~', $ico)) {
			return false;
		}

		$sum = 0;
		for ($i = 0; $i < 7; $i++) {
			$sum += (int) $ico[$i] * (8 - $i);
		}

		return (11 - $sum % 11) % 10 === (int) $ico[7];
	}


	public static function normalizeDic(string $dic): string
	{
		return strtoupper(preg_replace('~\s+~', '', $dic));
	}


	/** DIČ: CZ + 8–10 digits; other EU VAT numbers are checked only for shape. */
	public static function isValidDic(string $dic): bool
	{
		$dic = self::normalizeDic($dic);
		return str_starts_with($dic, 'CZ')
			? (bool) preg_match('~^CZ\d{8,10}$~', $dic)
			: (bool) preg_match('~^[A-Z]{2}[0-9A-Z+*.]{2,13}$~', $dic);
	}


	/** PSČ "12345" → "123 45" */
	public static function normalizeZip(string $zip): string
	{
		$digits = preg_replace('~\s+~', '', $zip);
		return preg_match('~^\d{5}$~', $digits) ? substr($digits, 0, 3) . ' ' . substr($digits, 3) : trim($zip);
	}


	public static function isValidCzechZip(string $zip): bool
	{
		return (bool) preg_match('~^\d{3}\s?\d{2}$~', trim($zip));
	}


	/** Czech account number: [prefix-]number/bank code, with mod-11 checks of prefix and number. */
	public static function isValidBankAccount(string $account): bool
	{
		if (!preg_match('~^(?:(\d{1,6})-)?(\d{2,10})/(\d{4})$~', preg_replace('~\s+~', '', $account), $m)) {
			return false;
		}

		$weights = [6, 3, 7, 9, 10, 5, 8, 4, 2, 1];
		foreach ([$m[1], $m[2]] as $part) {
			$part = str_pad($part, 10, '0', STR_PAD_LEFT);
			$sum = 0;
			for ($i = 0; $i < 10; $i++) {
				$sum += (int) $part[$i] * $weights[$i];
			}
			if ($sum % 11 !== 0) {
				return false;
			}
		}

		return true;
	}


	public static function normalizeIban(string $iban): string
	{
		return strtoupper(preg_replace('~\s+~', '', $iban));
	}


	/** IBAN: shape + ISO 7064 mod-97 checksum. */
	public static function isValidIban(string $iban): bool
	{
		$iban = self::normalizeIban($iban);
		if (!preg_match('~^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$~', $iban)) {
			return false;
		}

		$rearranged = substr($iban, 4) . substr($iban, 0, 4);
		$numeric = '';
		foreach (str_split($rearranged) as $char) {
			$numeric .= ctype_alpha($char) ? (string) (ord($char) - 55) : $char;
		}

		return self::mod97($numeric) === 1;
	}


	public static function isValidSwift(string $swift): bool
	{
		return (bool) preg_match('~^[A-Z]{4}[A-Z]{2}[A-Z0-9]{2}([A-Z0-9]{3})?$~', strtoupper(trim($swift)));
	}


	/** Converts a Czech account number ([prefix-]number/bank) to IBAN; null if invalid. */
	public static function bankAccountToIban(string $account): ?string
	{
		$account = preg_replace('~\s+~', '', $account);
		if (!self::isValidBankAccount($account) || !preg_match('~^(?:(\d{1,6})-)?(\d{2,10})/(\d{4})$~', $account, $m)) {
			return null;
		}

		$bban = $m[3] . str_pad($m[1], 6, '0', STR_PAD_LEFT) . str_pad($m[2], 10, '0', STR_PAD_LEFT);
		$checksum = 98 - self::mod97($bban . '123500'); // "CZ" = 12 35, check digits 00
		return 'CZ' . str_pad((string) $checksum, 2, '0', STR_PAD_LEFT) . $bban;
	}


	private static function mod97(string $digits): int
	{
		$remainder = 0;
		foreach (str_split($digits, 7) as $chunk) {
			$remainder = (int) ($remainder . $chunk) % 97;
		}
		return $remainder;
	}
}
