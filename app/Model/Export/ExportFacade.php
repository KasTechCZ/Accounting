<?php declare(strict_types=1);

namespace App\Model\Export;

use App\Model\Expense\ExpenseFacade;
use App\Model\Invoice\InvoiceCalculator;
use App\Model\Invoice\InvoiceFacade;
use Nette;
use Nette\Database\Table\ActiveRow;
use Nette\Database\Table\Selection;


/**
 * Invoices and expenses for accounting export; period = year of DUZP (or issue date when there is none).
 */
final class ExportFacade
{
	private const PeriodDate = 'COALESCE(taxable_date, issue_date)';

	private const InvoiceStatuses = [
		InvoiceFacade::StatusIssued => 'neuhrazena',
		InvoiceFacade::StatusPaid => 'uhrazena',
		InvoiceFacade::StatusCancelled => 'stornována',
	];


	public function __construct(
		private readonly Nette\Database\Explorer $database,
	) {
	}


	/** @return array<int, int> year => number of documents, newest first; $table = invoices | expenses */
	public function getYears(int $companyId, string $table): array
	{
		$rows = $this->database->query(
			'SELECT YEAR(' . self::PeriodDate . ') AS year, COUNT(*) AS cnt FROM ?name WHERE company_id = ? GROUP BY year ORDER BY year DESC',
			$table === 'expenses' ? 'expenses' : 'invoices',
			$companyId,
		);
		$years = [];
		foreach ($rows as $row) {
			$years[(int) $row['year']] = (int) $row['cnt'];
		}
		return $years;
	}


	/** @return Selection<ActiveRow> */
	public function findInvoices(int $companyId, ?int $year): Selection
	{
		return $this->period($this->database->table('invoices')->where('company_id', $companyId), $year)
			->order('number');
	}


	/** @return Selection<ActiveRow> */
	public function findExpenses(int $companyId, ?int $year): Selection
	{
		return $this->period($this->database->table('expenses')->where('company_id', $companyId), $year)
			->order('number');
	}


	/** CSV for Czech Excel: UTF-8 BOM, ";" separator, decimal comma. */
	public function invoicesCsv(int $companyId, ?int $year): string
	{
		$rows = [];
		foreach ($this->findInvoices($companyId, $year) as $invoice) {
			$totals = InvoiceCalculator::calculate(
				array_map(fn(ActiveRow $item): array => $item->toArray(), $invoice->related('invoice_items')->fetchAll()),
				(bool) $invoice['vat_payer'],
			);
			$rate = fn(string $key, string $part): string => isset($totals->recap[$key]) ? self::money($totals->recap[$key]->$part / 100) : '';
			$customer = InvoiceFacade::getSnapshot($invoice, 'customer');
			$rows[] = [
				$invoice['number'], $invoice['variable_symbol'], self::InvoiceStatuses[$invoice['status']] ?? $invoice['status'],
				self::date($invoice['issue_date']), self::date($invoice['taxable_date']), self::date($invoice['due_date']), self::date($invoice['paid_at']),
				$invoice['customer_name'], $customer['ico'] ?? '', $customer['dic'] ?? '',
				$rate('21.00', 'base'), $rate('21.00', 'vat'), $rate('12.00', 'base'), $rate('12.00', 'vat'), $rate('0.00', 'base'),
				self::money($invoice['total_base']), self::money($invoice['total_vat']), self::money($invoice['total']), $invoice['currency'],
				InvoiceFacade::PaymentMethods[$invoice['payment_method']] ?? $invoice['payment_method'],
				implode(', ', array_map(
					fn(ActiveRow $link): string => (string) $link->ref('orders', 'order_id')?->offsetGet('number'),
					array_values($invoice->related('invoice_orders')->fetchAll()),
				)),
				self::invoiceFile($invoice),
			];
		}

		return self::csv([
			'Číslo', 'VS', 'Stav', 'Vystaveno', 'DUZP', 'Splatnost', 'Uhrazeno', 'Odběratel', 'IČO', 'DIČ',
			'Základ 21 %', 'DPH 21 %', 'Základ 12 %', 'DPH 12 %', 'Základ 0 % / osvobozeno',
			'Základ celkem', 'DPH celkem', 'Celkem', 'Měna', 'Úhrada', 'Objednávky', 'Soubor',
		], $rows);
	}


	public function expensesCsv(int $companyId, ?int $year): string
	{
		$rows = [];
		foreach ($this->findExpenses($companyId, $year) as $expense) {
			$rows[] = [
				$expense['number'], $expense['document_number'], $expense['variable_symbol'],
				$expense['supplier_name'], $expense['supplier_ico'], $expense['supplier_dic'],
				ExpenseFacade::Categories[$expense['category']] ?? $expense['category'], $expense['description'],
				self::date($expense['issue_date']), self::date($expense['taxable_date']), self::date($expense['due_date']), self::date($expense['paid_at']),
				self::money($expense['base_21']), self::money($expense['vat_21']), self::money($expense['base_12']), self::money($expense['vat_12']),
				self::money($expense['base_0']), self::money($expense['total_base']), self::money($expense['total_vat']), self::money($expense['total']),
				$expense['currency'], InvoiceFacade::PaymentMethods[$expense['payment_method']] ?? $expense['payment_method'],
				$expense->ref('orders', 'order_id')?->offsetGet('number'),
				self::expenseFile($expense),
			];
		}

		return self::csv([
			'Číslo', 'Číslo dokladu dodavatele', 'VS', 'Dodavatel', 'IČO', 'DIČ', 'Kategorie', 'Popis',
			'Vystaveno', 'DUZP', 'Splatnost', 'Uhrazeno',
			'Základ 21 %', 'DPH 21 %', 'Základ 12 %', 'DPH 12 %', 'Osvobozeno / bez DPH',
			'Základ celkem', 'DPH celkem', 'Celkem', 'Měna', 'Úhrada', 'Objednávka', 'Příloha',
		], $rows);
	}


	/** Path of the invoice PDF inside the ZIP. */
	public static function invoiceFile(ActiveRow $invoice): string
	{
		return 'faktury/' . self::safe((string) $invoice['number']) . '.pdf';
	}


	/** Path of the expense attachment inside the ZIP, '' without attachment. */
	public static function expenseFile(ActiveRow $expense): string
	{
		$name = (string) ($expense['attachment'] ?? '');
		if ($name === '') {
			return '';
		}
		$supplier = Nette\Utils\Strings::webalize((string) $expense['supplier_name']);
		return 'naklady/' . self::safe((string) $expense['number']) . ($supplier !== '' ? '-' . substr($supplier, 0, 40) : '')
			. '.' . pathinfo($name, PATHINFO_EXTENSION);
	}


	/**
	 * @param Selection<ActiveRow> $selection
	 * @return Selection<ActiveRow>
	 */
	private function period(Selection $selection, ?int $year): Selection
	{
		return $year === null ? $selection : $selection->where('YEAR(' . self::PeriodDate . ') = ?', $year);
	}


	/**
	 * @param list<string> $header
	 * @param list<list<mixed>> $rows
	 */
	private static function csv(array $header, array $rows): string
	{
		$handle = fopen('php://temp', 'w+') ?: throw new Nette\IOException('Cannot open temp stream.');
		fwrite($handle, "\u{FEFF}");
		fputcsv($handle, $header, ';', '"', '');
		foreach ($rows as $row) {
			fputcsv($handle, array_map(fn(mixed $value): string => is_scalar($value) ? (string) $value : '', $row), ';', '"', '');
		}
		rewind($handle);
		$csv = (string) stream_get_contents($handle);
		fclose($handle);
		return $csv;
	}


	private static function money(mixed $value): string
	{
		return is_numeric($value) ? number_format((float) $value, 2, ',', '') : '';
	}


	private static function date(mixed $value): string
	{
		return $value instanceof \DateTimeInterface ? $value->format('j.n.Y') : '';
	}


	private static function safe(string $name): string
	{
		return (string) preg_replace('~[^\w-]~', '_', $name);
	}
}
