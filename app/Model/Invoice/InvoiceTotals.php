<?php declare(strict_types=1);

namespace App\Model\Invoice;


/**
 * Result of InvoiceCalculator, amounts in hundredths.
 */
final class InvoiceTotals
{
	/**
	 * @param list<int> $items base of each item
	 * @param array<VatRecapRow> $recap by rate
	 */
	public function __construct(
		public readonly array $items,
		public readonly array $recap,
		public readonly int $base,
		public readonly int $vat,
		public readonly int $total,
	) {
	}
}
