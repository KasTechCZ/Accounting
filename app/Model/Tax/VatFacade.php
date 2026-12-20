<?php declare(strict_types=1);

namespace App\Model\Tax;

use App\Model\Invoice\InvoiceCalculator;
use App\Model\Invoice\InvoiceFacade;
use Nette;
use Nette\Database\Table\ActiveRow;


/**
 * VAT of a company per period: output from invoices, deduction from expenses, both by DUZP.
 */
final class VatFacade
{
	/** KH: documents above this value incl. VAT (hundredths) are listed one by one */
	public const ControlLimit = 1_000_000;

	private const PeriodDate = 'COALESCE(taxable_date, issue_date)';


	public function __construct(
		private readonly Nette\Database\Explorer $database,
	) {
	}


	/** @return list<int> years with VAT documents, newest first */
	public function getYears(int $companyId): array
	{
		$years = $this->database->query('
			SELECT DISTINCT YEAR(' . self::PeriodDate . ') AS y FROM invoices WHERE company_id = ? AND vat_payer = 1
			UNION
			SELECT DISTINCT YEAR(' . self::PeriodDate . ') FROM expenses WHERE company_id = ? AND vat_payer = 1
			ORDER BY 1 DESC
		', $companyId, $companyId)->fetchPairs(null, 'y');
		return array_values(array_map('intval', $years));
	}


	public function summary(int $companyId, TaxPeriod $period): VatSummary
	{
		$summary = new VatSummary;
		$range = [$period->from(), $period->to()];

		$invoices = $this->database->table('invoices')
			->where('company_id', $companyId)
			->where('vat_payer', 1)
			->where('status != ?', InvoiceFacade::StatusCancelled)
			->where(self::PeriodDate . ' >= ? AND ' . self::PeriodDate . ' < ?', ...$range)
			->order('number');

		foreach ($invoices as $invoice) {
			$summary->invoiceCount++;
			$totals = InvoiceCalculator::calculate(
				array_map(fn(ActiveRow $item): array => $item->toArray(), $invoice->related('invoice_items')->fetchAll()),
				true,
			);
			$parts = [
				'base21' => $totals->recap['21.00']->base ?? 0,
				'vat21' => $totals->recap['21.00']->vat ?? 0,
				'base12' => $totals->recap['12.00']->base ?? 0,
				'vat12' => $totals->recap['12.00']->vat ?? 0,
			];
			$summary->outBase21 += $parts['base21'];
			$summary->outVat21 += $parts['vat21'];
			$summary->outBase12 += $parts['base12'];
			$summary->outVat12 += $parts['vat12'];

			$dic = self::czechDic(InvoiceFacade::getSnapshot($invoice, 'customer')['dic'] ?? null);
			if ($dic !== null && $totals->total > self::ControlLimit) {
				$summary->a4[] = self::row($dic, (string) $invoice['number'], $invoice['taxable_date'] ?? $invoice['issue_date'], $parts);
			} else {
				foreach (array_keys($summary->a5) as $key) {
					$summary->a5[$key] += $parts[$key];
				}
			}
		}

		$expenses = $this->database->table('expenses')
			->where('company_id', $companyId)
			->where('vat_payer', 1)
			->where(self::PeriodDate . ' >= ? AND ' . self::PeriodDate . ' < ?', ...$range)
			->order('number');

		foreach ($expenses as $expense) {
			$parts = [
				'base21' => self::cents($expense['base_21']),
				'vat21' => self::cents($expense['vat_21']),
				'base12' => self::cents($expense['base_12']),
				'vat12' => self::cents($expense['vat_12']),
			];
			if ($parts['vat21'] === 0 && $parts['vat12'] === 0) {
				continue; // no VAT to deduct (non-payer supplier, exempt)
			}
			$summary->expenseCount++;
			$summary->inBase21 += $parts['base21'];
			$summary->inVat21 += $parts['vat21'];
			$summary->inBase12 += $parts['base12'];
			$summary->inVat12 += $parts['vat12'];

			$dic = self::czechDic($expense['supplier_dic']);
			if ($dic === null) {
				$summary->warnings[] = "Náklad {$expense['number']} ({$expense['supplier_name']}) má DPH, ale dodavatel nemá české DIČ – odpočet ověřte.";
			}
			$label = (string) ($expense['document_number'] ?? $expense['number']);
			if ($dic !== null && self::cents($expense['total']) > self::ControlLimit) {
				$summary->b2[] = self::row($dic, $label, $expense['taxable_date'] ?? $expense['issue_date'], $parts);
			} else {
				foreach (array_keys($summary->b3) as $key) {
					$summary->b3[$key] += $parts[$key];
				}
			}
		}

		return $summary;
	}


	/** DIČ digits without "CZ", only Czech VAT IDs. */
	public static function czechDic(mixed $dic): ?string
	{
		$dic = strtoupper(str_replace(' ', '', (string) $dic));
		return preg_match('~^CZ(\d{8,10})$~', $dic, $m) ? $m[1] : null;
	}


	/** @param array{base21: int, vat21: int, base12: int, vat12: int} $parts */
	private static function row(string $dic, string $number, mixed $date, array $parts): ControlRow
	{
		return new ControlRow(
			$dic,
			$number,
			$date instanceof \DateTimeInterface ? $date : new \DateTimeImmutable,
			$parts['base21'],
			$parts['vat21'],
			$parts['base12'],
			$parts['vat12'],
		);
	}


	private static function cents(mixed $value): int
	{
		return (int) round((float) $value * 100);
	}
}
