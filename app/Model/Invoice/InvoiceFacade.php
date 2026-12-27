<?php declare(strict_types=1);

namespace App\Model\Invoice;

use App\Model\Audit\AuditLog;
use App\Model\Common\DocumentNumber;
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
		private readonly AuditLog $auditLog,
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


	public function getDocument(ActiveRow $invoice): InvoiceDocument
	{
		$items = array_values($this->getItems((int) $invoice['id'])->fetchAll());
		$supplier = self::getSnapshot($invoice, 'supplier');
		$totals = InvoiceCalculator::calculate(
			array_map(fn(ActiveRow $item): array => $item->toArray(), $items),
			(bool) $invoice['vat_payer'],
		);

		$qr = null;
		if ($invoice['payment_method'] === 'transfer' && $invoice['status'] === self::StatusIssued) {
			$string = fn(string $key): ?string => is_string($supplier[$key] ?? null) ? $supplier[$key] : null;
			$spayd = QrPayment::spayd(
				$string('iban'),
				$string('bank_account'),
				$totals->total,
				(string) $invoice['currency'],
				(string) $invoice['variable_symbol'],
				'Faktura ' . $invoice['number'],
				$invoice['due_date'] instanceof \DateTimeInterface ? $invoice['due_date'] : null,
				$string('swift'),
			);
			$qr = $spayd ? QrPayment::toDataUri($spayd) : null;
		}

		return new InvoiceDocument($invoice, $items, $supplier, self::getSnapshot($invoice, 'customer'), $totals, $qr);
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
		return DocumentNumber::next($this->database, 'invoices', $companyId, $issueDate);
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
			$before = $invoice ? $this->state($invoice) : null;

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
				$number = DocumentNumber::next($this->database, 'invoices', $companyId, $issueDate, lock: true);
				$row = $this->database->table('invoices')->insert($values + [
					'company_id' => $companyId,
					'number' => $number,
					'variable_symbol' => $number,
					'status' => self::StatusIssued,
				]);
				$invoiceId = $row instanceof ActiveRow ? (int) $row['id'] : (int) $row;
			}

			foreach ($items as $i => $item) {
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

			if (array_key_exists('order_ids', $data)) {
				$orderIds = is_array($data['order_ids']) ? $data['order_ids'] : [];
				$this->linkOrders($companyId, $invoiceId, (int) $customer['id'], $orderIds);
			}

			$this->log($before, $this->getOrFail($companyId, $invoiceId));
			return $invoiceId;
		});
	}


	/**
	 * Orders linked to the invoice (N:N).
	 * @return Selection<ActiveRow>
	 */
	public function getOrders(int $invoiceId): Selection
	{
		return $this->database->table('orders')
			->where(':invoice_orders.invoice_id', $invoiceId)
			->order('number');
	}


	/**
	 * New links: same customer, not cancelled.
	 * @param array<mixed> $orderIds
	 */
	private function linkOrders(int $companyId, int $invoiceId, int $customerId, array $orderIds): void
	{
		$orderIds = array_values(array_unique(array_map('intval', $orderIds)));
		$current = $this->database->table('invoice_orders')->where('invoice_id', $invoiceId)->fetchPairs(null, 'order_id');
		$added = array_diff($orderIds, array_map('intval', $current));

		if ($added) {
			$valid = $this->database->table('orders')
				->where('company_id', $companyId)
				->where('id', $added)
				->where('customer_id', $customerId)
				->where('status != ?', 'cancelled')
				->count('*');
			if ($valid !== count($added)) {
				throw new InvoiceException('Připojit lze jen nezrušené objednávky stejného zákazníka.');
			}
		}

		$this->database->table('invoice_orders')->where('invoice_id', $invoiceId)->delete();
		foreach ($orderIds as $orderId) {
			$this->database->table('invoice_orders')->insert(['invoice_id' => $invoiceId, 'order_id' => $orderId]);
		}
	}


	public function markPaid(int $companyId, int $invoiceId, \DateTimeInterface $paidAt): void
	{
		$invoice = $this->getOrFail($companyId, $invoiceId);
		if ($invoice['status'] !== self::StatusIssued) {
			throw new InvoiceException('Uhradit lze jen neuhrazenou fakturu.');
		}
		$this->change($invoice, ['status' => self::StatusPaid, 'paid_at' => $paidAt]);
	}


	public function markUnpaid(int $companyId, int $invoiceId): void
	{
		$invoice = $this->getOrFail($companyId, $invoiceId);
		if ($invoice['status'] !== self::StatusPaid) {
			throw new InvoiceException('Faktura není uhrazená.');
		}
		$this->change($invoice, ['status' => self::StatusIssued, 'paid_at' => null]);
	}


	public function cancel(int $companyId, int $invoiceId): void
	{
		$invoice = $this->getOrFail($companyId, $invoiceId);
		if ($invoice['status'] !== self::StatusIssued) {
			throw new InvoiceException('Stornovat lze jen neuhrazenou fakturu.');
		}
		$this->change($invoice, ['status' => self::StatusCancelled]);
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


	/** @param array<string, mixed> $values */
	private function change(ActiveRow $invoice, array $values): void
	{
		$before = $invoice->toArray();
		$invoice->update($values);
		$this->log($before, $invoice, full: false);
	}


	/** @param array<string, mixed>|null $before */
	private function log(?array $before, ActiveRow $invoice, bool $full = true): void
	{
		$after = $full ? $this->state($invoice) : $invoice->toArray();
		$this->auditLog->record('invoice', (int) $invoice['id'], (int) $invoice['company_id'], $before, $after, (string) $invoice['number']);
	}


	/** @return array<string, mixed> row (without JSON snapshots) + items and linked orders */
	private function state(ActiveRow $invoice): array
	{
		$id = (int) $invoice['id'];
		return array_diff_key($invoice->toArray(), ['supplier' => true, 'customer' => true]) + [
			'items' => array_map(AuditLog::itemLine(...), array_values($this->getItems($id)->fetchAll())),
			'orders' => array_values(array_map('strval', $this->getOrders($id)->fetchPairs(null, 'number'))),
		];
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
