<?php declare(strict_types=1);

namespace App\Model\Invoice;

use App\Model\Common\CzechIdentifiers;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Nette;
use Nette\Utils\Strings;


/**
 * Czech "QR Platba" (SPAYD 1.0, https://qr-platba.cz/pro-vyvojare/specifikace-formatu/).
 */
final class QrPayment
{
	use Nette\StaticClass;

	/**
	 * Builds the SPAYD string; null when no usable account is given.
	 */
	public static function spayd(
		?string $iban,
		?string $bankAccount,
		int $amountHundredths,
		string $currency,
		string $variableSymbol,
		string $message,
		?\DateTimeInterface $dueDate = null,
		?string $swift = null,
	): ?string
	{
		$iban = $iban ? CzechIdentifiers::normalizeIban($iban) : null;
		$iban ??= $bankAccount ? CzechIdentifiers::bankAccountToIban($bankAccount) : null;
		if ($iban === null || $amountHundredths <= 0) {
			return null;
		}

		$fields = [
			'ACC' => $iban . ($swift ? '+' . strtoupper($swift) : ''),
			'AM' => InvoiceCalculator::toDecimal($amountHundredths),
			'CC' => strtoupper($currency),
			'DT' => $dueDate?->format('Ymd'),
			'MSG' => self::clean($message, 60),
			'X-VS' => preg_replace('~\D~', '', $variableSymbol) ?: null,
		];

		$parts = ['SPD', '1.0'];
		foreach ($fields as $key => $value) {
			if ($value !== null && $value !== '') {
				$parts[] = $key . ':' . $value;
			}
		}

		return implode('*', $parts);
	}


	/** SVG QR code as data URI for <img src> */
	public static function toDataUri(string $spayd): string
	{
		$options = new QROptions([
			'eccLevel' => 'M',
			'addQuietzone' => true,
			'svgAddXmlHeader' => false,
		]);
		return (new QRCode($options))->render($spayd);
	}


	/** SPAYD values must not contain "*"; ASCII is the safest choice for banking apps */
	private static function clean(string $value, int $maxLength): string
	{
		return Strings::truncate(trim(str_replace('*', '', Strings::toAscii($value))), $maxLength, '');
	}
}
