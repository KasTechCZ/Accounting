<?php declare(strict_types=1);

namespace App\Model\Invoice;


/**
 * One VAT rate in the invoice recapitulation, amounts in hundredths.
 */
final class VatRecapRow
{
	public function __construct(
		public readonly float $rate,
		public int $base = 0,
		public int $vat = 0,
		public int $total = 0,
	) {
	}
}
