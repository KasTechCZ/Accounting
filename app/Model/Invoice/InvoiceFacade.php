<?php declare(strict_types=1);

namespace App\Model\Invoice;

use Nette;
use Nette\Database\Table\ActiveRow;
use Nette\Database\Table\Selection;
use Nette\Utils\Json;


/**
 * Invoices of a company; supplier and customer data are snapshotted (JSON) on every save.
 */
final class InvoiceFacade
{
	public const StatusIssued = 'issued';
	public const StatusPaid = 'paid';
	public const StatusCancelled = 'cancelled';

	public const PaymentMethods = [
		'transfer' => 'Bankovním převodem',
		'cash' => 'Hotově',
		'card' => 'Kartou',
	];

	public const Filters = [
		'' => 'Vše',
		'unpaid' => 'Neuhrazené',
		'overdue' => 'Po splatnosti',
		'paid' => 'Uhrazené',
		'cancelled' => 'Stornované',
	];

	private const SupplierColumns = [
		'name', 'ico', 'dic', 'vat_payer', 'registry_record',
		'street', 'city', 'zip', 'country', 'email', 'phone', 'web',
		'bank_account', 'iban', 'swift',
	];

	private const CustomerColumns = [
		'name', 'ico', 'dic', 'vat_payer', 'street', 'city', 'zip', 'country',
		'delivery_name', 'delivery_street', 'delivery_city', 'delivery_zip', 'delivery_country',
		'contact_person', 'email', 'phone',
	];


	public function __construct(
		private readonly Nette\Database\Explorer $database,
	) {
	}


	/** @return Selection<ActiveRow> */
	public function findByCompany(int $companyId, ?string $search = null, string $filter = ''): Selection
	{
		$selection = $this->database->table('invoices')
			->where('company_id', $companyId)
			->order('issue_date DESC, number DESC');

		$today = new \DateTimeImmutable('today');
		match ($filter) {
			'unpaid' => $selection->where('status', self::StatusIssued),
			'overdue' => $selection->where('status', self::StatusIssued)->where('due_date < ?', $today),
			'paid' => $selection->where('status', self::StatusPaid),
			'cancelled' => $selection->where('status', self::StatusCancelled),
			default => null,
		};

		$search = trim((string) $search);
		if ($search !== '') {
			$like = '%' . addcslashes($search, '%_\\') . '%';
			$selection->where('number LIKE ? OR customer_name LIKE ?', $like, $like);
		}

		return $selection;
	}


	public function get(int $companyId, int $invoiceId): ?ActiveRow
	{
		return $this->database->table('invoices')
			->where('company_id', $companyId)
			->where('id', $invoiceId)
			->fetch();
	}


	/** @return Selection<ActiveRow> */
	public function getItems(int $invoiceId): Selection
	{
		return $this->database->table('invoice_items')
			->where('invoice_id', $invoiceId)
			->order('position');
	}


	/** @return array<string, mixed> */
	public static function getSnapshot(ActiveRow $invoice, string $column): array
	{
		$value = Json::decode((string) $invoice[$column], forceArrays: true);
		return is_array($value) ? $value : [];
	}


	public static function isEditable(ActiveRow $invoice): bool
	{
		return $invoice['status'] === self::StatusIssued;
	}


	public static function isOverdue(ActiveRow $invoice): bool
	{
		$dueDate = $invoice['due_date'];
		return $invoice['status'] === self::StatusIssued
			&& $dueDate instanceof \DateTimeInterface
			&& $dueDate < new \DateTimeImmutable('today');
	}


	/** Preview of the number the next invoice would get. */
	public function getNextNumber(int $companyId, \DateTimeInterface $issueDate): string
	{
		return $this->generateNumber($companyId, $issueDate, lock: false);
	}


	/**
	 * @param array<string, mixed> $data
	 * @param list<array<string, mixed>> $items
	 */
	public function save(int $companyId, ?int $invoiceId, array $data, array $items): int
	{
		if (!$items) {
			throw new InvoiceException('Faktura musí mít alespoň jednu položku.');
		}
		$paymentMethod = (string) ($data['payment_method'] ?? '');
		if (!isset(self::PaymentMethods[$paymentMethod])) {
			throw new InvoiceException('Neplatný způsob úhrady.');
		}
		$issueDate = $data['issue_date'] ?? null;
		if (!$issueDate instanceof \DateTimeInterface) {
			throw new InvoiceException('Chybí datum vystavení.');
		}
		$issueDate = \DateTimeImmutable::createFromInterface($issueDate);

		return $this->database->transaction(function () use ($companyId, $invoiceId, $data, $items, $paymentMethod, $issueDate): int {
			$company = $this->database->table('companies')->get($companyId)
				?? throw new InvoiceException('Společnost neexistuje.');
			$customer = $this->database->table('customers')
				->where('company_id', $companyId)
				->where('id', (int) $data['customer_id'])
				->fetch()
				?? throw new InvoiceException('Zákazník nebyl nalezen.');

			$invoice = null;
			if ($invoiceId !== null) {
				$invoice = $this->getOrFail($companyId, $invoiceId);
				if (!self::isEditable($invoice)) {
					throw new InvoiceException('Uhrazenou nebo stornovanou fakturu nelze upravit.');
				}
			}

			$vatPayer = (bool) $company['vat_payer'];
			$totals = InvoiceCalculator::calculate($items, $vatPayer);
			$dueDays = (int) ($customer['due_days'] ?? $company['invoice_due_days'] ?? 14);
			$taxableDate = $data['taxable_date'] ?? null;
			$dueDate = $data['due_date'] ?? null;

			$values = [
				'customer_id' => (int) $customer['id'],
				'vat_payer' => $vatPayer,
				'issue_date' => $issueDate,
				'taxable_date' => $vatPayer ? ($taxableDate instanceof \DateTimeInterface ? $taxableDate : $issueDate) : null,
				'due_date' => $dueDate instanceof \DateTimeInterface ? $dueDate : $issueDate->modify("+$dueDays days"),
				'payment_method' => $paymentMethod,
				'supplier' => Json::encode(self::pick($company, self::SupplierColumns)),
				'customer' => Json::encode(self::pick($customer, self::CustomerColumns)),
				'customer_name' => (string) $customer['name'],
				'total_base' => InvoiceCalculator::toDecimal($totals->base),
				'total_vat' => InvoiceCalculator::toDecimal($totals->vat),
				'total' => InvoiceCalculator::toDecimal($totals->total),
				'note' => trim((string) ($data['note'] ?? '')) ?: null,
			];

			if ($invoice) {
				$invoice->update($values);
				$this->database->table('invoice_items')->where('invoice_id', $invoice['id'])->delete();
				$invoiceId = (int) $invoice['id'];
			} else {
				$number = $this->generateNumber($companyId, $issueDate, lock: true);
				$row = $this->database->table('invoices')->insert($values + [
					'company_id' => $companyId,
					'number' => $number,
					'variable_symbol' => $number,
					'status' => self::StatusIssued,
				]);
				$invoiceId = $row instanceof ActiveRow ? (int) $row['id'] : (int) $row;
			}

			foreach (array_values($items) as $i => $item) {
				$this->database->table('invoice_items')->insert([
					'invoice_id' => $invoiceId,
					'position' => $i + 1,
					'description' => trim((string) $item['description']),
					'quantity' => (float) $item['quantity'],
					'unit' => trim((string) ($item['unit'] ?? '')) ?: null,
					'unit_price' => (float) $item['unit_price'],
					'vat_rate' => $vatPayer ? (float) ($item['vat_rate'] ?? 0) : 0,
					'total_base' => InvoiceCalculator::toDecimal($totals->items[$i]),
				]);
			}

			return $invoiceId;
		});
	}


	public function markPaid(int $companyId, int $invoiceId, \DateTimeInterface $paidAt): void
	{
		$invoice = $this->getOrFail($companyId, $invoiceId);
		if ($invoice['status'] !== self::StatusIssued) {
			throw new InvoiceException('Uhradit lze jen neuhrazenou fakturu.');
		}
		$invoice->update(['status' => self::StatusPaid, 'paid_at' => $paidAt]);
	}


	public function markUnpaid(int $companyId, int $invoiceId): void
	{
		$invoice = $this->getOrFail($companyId, $invoiceId);
		if ($invoice['status'] !== self::StatusPaid) {
			throw new InvoiceException('Faktura není uhrazená.');
		}
		$invoice->update(['status' => self::StatusIssued, 'paid_at' => null]);
	}


	public function cancel(int $companyId, int $invoiceId): void
	{
		$invoice = $this->getOrFail($companyId, $invoiceId);
		if ($invoice['status'] !== self::StatusIssued) {
			throw new InvoiceException('Stornovat lze jen neuhrazenou fakturu.');
		}
		$invoice->update(['status' => self::StatusCancelled]);
	}


	/** @return array{unpaidCount: int, unpaidTotal: float, overdueCount: int, overdueTotal: float} */
	public function getStats(int $companyId): array
	{
		$row = $this->database->query('
			SELECT
				COUNT(*) AS unpaid_count,
				COALESCE(SUM(total), 0) AS unpaid_total,
				COALESCE(SUM(due_date < CURDATE()), 0) AS overdue_count,
				COALESCE(SUM(IF(due_date < CURDATE(), total, 0)), 0) AS overdue_total
			FROM invoices
			WHERE company_id = ? AND status = ?
		', $companyId, self::StatusIssued)->fetch();

		return [
			'unpaidCount' => (int) ($row['unpaid_count'] ?? 0),
			'unpaidTotal' => (float) ($row['unpaid_total'] ?? 0),
			'overdueCount' => (int) ($row['overdue_count'] ?? 0),
			'overdueTotal' => (float) ($row['overdue_total'] ?? 0),
		];
	}


	/** Per company and year: YYYYNNNN; $lock = SELECT … FOR UPDATE. */
	private function generateNumber(int $companyId, \DateTimeInterface $issueDate, bool $lock): string
	{
		$year = $issueDate->format('Y');
		$last = $this->database->query(
			'SELECT number FROM invoices WHERE company_id = ? AND number LIKE ? ORDER BY number DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : ''),
			$companyId,
			$year . '%',
		)->fetchField();

		$sequence = is_string($last) ? (int) substr($last, 4) + 1 : 1;
		return $year . str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
	}


	private function getOrFail(int $companyId, int $invoiceId): ActiveRow
	{
		return $this->get($companyId, $invoiceId) ?? throw new InvoiceException('Faktura nebyla nalezena.');
	}


	/**
	 * @param list<string> $columns
	 * @return array<string, mixed>
	 */
	private static function pick(ActiveRow $row, array $columns): array
	{
		$result = [];
		foreach ($columns as $column) {
			$result[$column] = $row[$column] ?? null;
		}
		return $result;
	}
}
