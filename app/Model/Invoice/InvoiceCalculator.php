<?php declare(strict_types=1);

namespace App\Model\Invoice;

use Nette;


/**
 * Invoice totals in hundredths (haléře); VAT is calculated from the base sum per rate.
 */
final class InvoiceCalculator
{
	use Nette\StaticClass;

	/** Czech VAT rates since 2024 */
	public const VatRates = [21, 12, 0];


	/** @param iterable<array<string, mixed>> $items quantity, unit_price, vat_rate */
	public static function calculate(iterable $items, bool $vatPayer): InvoiceTotals
	{
		$itemBases = [];
		$recap = [];

		foreach ($items as $item) {
			$quantityMilli = (int) round(self::toFloat($item['quantity'] ?? 0) * 1000);
			$priceCents = (int) round(self::toFloat($item['unit_price'] ?? 0) * 100);
			$base = self::divRound($quantityMilli * $priceCents, 1000);
			$itemBases[] = $base;

			$rate = $vatPayer ? self::toFloat($item['vat_rate'] ?? 0) : 0.0;
			$key = number_format($rate, 2, '.', '');
			$recap[$key] ??= new VatRecapRow($rate);
			$recap[$key]->base += $base;
		}

		krsort($recap, SORT_NUMERIC);
		$totalBase = $totalVat = 0;
		foreach ($recap as $row) {
			$row->vat = self::divRound($row->base * (int) round($row->rate * 100), 10000);
			$row->total = $row->base + $row->vat;
			$totalBase += $row->base;
			$totalVat += $row->vat;
		}

		return new InvoiceTotals($itemBases, $recap, $totalBase, $totalVat, $totalBase + $totalVat);
	}


	/** Hundredths → decimal string, e.g. 12345 → "123.45" */
	public static function toDecimal(int $hundredths): string
	{
		$sign = $hundredths < 0 ? '-' : '';
		$abs = abs($hundredths);
		return $sign . intdiv($abs, 100) . '.' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
	}


	/** Integer division rounded half away from zero */
	private static function divRound(int $dividend, int $divisor): int
	{
		$quotient = intdiv($dividend, $divisor);
		if (abs($dividend % $divisor) * 2 >= $divisor) {
			$quotient += $dividend <=> 0;
		}
		return $quotient;
	}


	private static function toFloat(mixed $value): float
	{
		return is_numeric($value) ? (float) $value : 0.0;
	}
}
