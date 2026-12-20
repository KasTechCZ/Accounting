<?php declare(strict_types=1);

namespace App\Model\Invoice;

use Nette\Database\Table\ActiveRow;


/** Data for rendering an invoice (detail page, PDF). */
final class InvoiceDocument
{
	/**
	 * @param list<ActiveRow> $items
	 * @param array<string, mixed> $supplier
	 * @param array<string, mixed> $customer
	 */
	public function __construct(
		public readonly ActiveRow $invoice,
		public readonly array $items,
		public readonly array $supplier,
		public readonly array $customer,
		public readonly InvoiceTotals $totals,
		public readonly ?string $qr,
	) {
	}
}
