<?php declare(strict_types=1);

namespace App\Model\Expense;

use App\Model\Audit\AuditLog;
use App\Model\Common\CzechIdentifiers;
use App\Model\Common\DocumentNumber;
use App\Model\Invoice\InvoiceCalculator;
use Nette;
use Nette\Database\Table\ActiveRow;
use Nette\Database\Table\Selection;
use Nette\Http\FileUpload;


/**
 * Expenses (received invoices, receipts) of a company; amounts are kept per VAT rate.
 */
final class ExpenseFacade
{
	public const NumberPrefix = 'N';

	public const Categories = [
		'material' => 'Materiál a zboží',
		'services' => 'Služby',
		'rent' => 'Nájem',
		'energy' => 'Energie',
		'telecom' => 'Telefon a internet',
		'software' => 'Software a licence',
		'travel' => 'Doprava a cestovné',
		'car' => 'Auto a pohonné hmoty',
		'office' => 'Kancelář',
		'marketing' => 'Reklama a marketing',
		'fees' => 'Poplatky a pojištění',
		'other' => 'Ostatní',
	];

	public const Filters = [
		'' => 'Vše',
		'unpaid' => 'Neuhrazené',
		'overdue' => 'Po splatnosti',
		'paid' => 'Uhrazené',
	];

	/** Amount columns per VAT rate: rate => [base column, VAT column] */
	public const Rates = [
		21 => ['base_21', 'vat_21'],
		12 => ['base_12', 'vat_12'],
		0 => ['base_0', null],
	];

	private const Columns = [
		'order_id', 'supplier_name', 'supplier_ico', 'supplier_dic', 'document_number', 'variable_symbol',
		'category', 'description', 'issue_date', 'taxable_date', 'due_date', 'payment_method', 'paid_at', 'note',
	];


	public function __construct(
		private readonly Nette\Database\Explorer $database,
		private readonly ExpenseAttachments $attachments,
		private readonly AuditLog $auditLog,
	) {
	}


	/** @return Selection<ActiveRow> */
	public function findByCompany(int $companyId, ?string $search = null, string $filter = '', string $category = ''): Selection
	{
		$selection = $this->database->table('expenses')
			->where('company_id', $companyId)
			->order('issue_date DESC, number DESC');

		match ($filter) {
			'unpaid' => $selection->where('paid_at', null),
			'overdue' => $selection->where('paid_at', null)->where('due_date < ?', new \DateTimeImmutable('today')),
			'paid' => $selection->where('paid_at NOT', null),
			default => null,
		};
		if (isset(self::Categories[$category])) {
			$selection->where('category', $category);
		}

		$search = trim((string) $search);
		if ($search !== '') {
			$like = '%' . addcslashes($search, '%_\\') . '%';
			$selection->where(
				'number LIKE ? OR supplier_name LIKE ? OR supplier_ico LIKE ? OR document_number LIKE ? OR description LIKE ?',
				$like, $like, $like, $like, $like,
			);
		}

		return $selection;
	}


	public function get(int $companyId, int $expenseId): ?ActiveRow
	{
		return $this->database->table('expenses')
			->where('company_id', $companyId)
			->where('id', $expenseId)
			->fetch();
	}


	/** @return Selection<ActiveRow> */
	public function findByOrder(int $companyId, int $orderId): Selection
	{
		return $this->database->table('expenses')
			->where('company_id', $companyId)
			->where('order_id', $orderId)
			->order('issue_date, number');
	}


	/**
	 * Orders an expense can belong to: not cancelled, plus the current one.
	 * @return array<int, string>
	 */
	public function getOrderOptions(int $companyId, ?int $currentOrderId = null): array
	{
		$selection = $this->database->table('orders')
			->where('company_id', $companyId)
			->order('number DESC');
		$currentOrderId
			? $selection->where('status != ? OR id = ?', 'cancelled', $currentOrderId)
			: $selection->where('status != ?', 'cancelled');

		$options = [];
		foreach ($selection as $order) {
			$options[(int) $order['id']] = $order['number'] . ' – ' . $order['customer_name']
				. ($order['customer_reference'] ? ' (' . $order['customer_reference'] . ')' : '');
		}
		return $options;
	}


	public static function isOverdue(ActiveRow $expense): bool
	{
		$dueDate = $expense['due_date'];
		return $expense['paid_at'] === null
			&& $dueDate instanceof \DateTimeInterface
			&& $dueDate < new \DateTimeImmutable('today');
	}


	public function getNextNumber(int $companyId, \DateTimeInterface $date): string
	{
		return DocumentNumber::next($this->database, 'expenses', $companyId, $date, self::NumberPrefix);
	}


	/** @return array<string, array{ico: ?string, dic: ?string}> recent suppliers, newest first */
	public function getSuppliers(int $companyId): array
	{
		$rows = $this->database->query('
			SELECT supplier_name, supplier_ico, supplier_dic
			FROM expenses
			WHERE company_id = ?
			ORDER BY issue_date DESC, id DESC
			LIMIT 500
		', $companyId);

		$suppliers = [];
		foreach ($rows as $row) {
			$name = (string) $row['supplier_name'];
			$suppliers[$name] ??= [
				'ico' => is_string($row['supplier_ico']) ? $row['supplier_ico'] : null,
				'dic' => is_string($row['supplier_dic']) ? $row['supplier_dic'] : null,
			];
		}
		return $suppliers;
	}


	/** @return array{unpaidCount: int, unpaidTotal: float, overdueCount: int, overdueTotal: float, yearTotal: float} */
	public function getStats(int $companyId): array
	{
		$row = $this->database->query('
			SELECT
				COALESCE(SUM(paid_at IS NULL), 0) AS unpaid_count,
				COALESCE(SUM(IF(paid_at IS NULL, total, 0)), 0) AS unpaid_total,
				COALESCE(SUM(paid_at IS NULL AND due_date < CURDATE()), 0) AS overdue_count,
				COALESCE(SUM(IF(paid_at IS NULL AND due_date < CURDATE(), total, 0)), 0) AS overdue_total,
				COALESCE(SUM(IF(YEAR(issue_date) = YEAR(CURDATE()), total, 0)), 0) AS year_total
			FROM expenses
			WHERE company_id = ?
		', $companyId)->fetch();

		return [
			'unpaidCount' => (int) ($row['unpaid_count'] ?? 0),
			'unpaidTotal' => (float) ($row['unpaid_total'] ?? 0),
			'overdueCount' => (int) ($row['overdue_count'] ?? 0),
			'overdueTotal' => (float) ($row['overdue_total'] ?? 0),
			'yearTotal' => (float) ($row['year_total'] ?? 0),
		];
	}


	/** @param array<string, mixed> $data payers: base/VAT per rate, non-payers: total */
	public function save(int $companyId, ?int $expenseId, array $data, ?FileUpload $upload = null): int
	{
		$values = $this->normalize($data);
		$issueDate = $values['issue_date'];
		if (!$issueDate instanceof \DateTimeInterface) {
			throw new ExpenseException('Chybí datum vystavení.');
		}

		$company = $this->database->table('companies')->get($companyId)
			?? throw new ExpenseException('Společnost neexistuje.');
		$vatPayer = (bool) $company['vat_payer'];
		$values += self::amounts($data, $vatPayer);
		$values['vat_payer'] = $vatPayer;
		if (!$vatPayer) {
			$values['taxable_date'] = null;
		}

		$expense = $expenseId !== null ? $this->getOrFail($companyId, $expenseId) : null;
		$values['order_id'] = $this->checkOrder($companyId, $values['order_id'], $expense);
		$oldAttachment = $expense['attachment'] ?? null;
		$before = $expense ? self::state($expense) : null;
		$attachment = $upload && $upload->hasFile() ? $this->attachments->store($companyId, $upload) : null;
		if ($attachment !== null) {
			$values['attachment'] = $attachment;
			$values['attachment_name'] = mb_substr($upload->getUntrustedName(), 0, 255);
		}

		try {
			$id = $this->database->transaction(function () use ($companyId, $expense, $values, $issueDate): int {
				if ($expense) {
					$expense->update($values);
					return (int) $expense['id'];
				}
				$number = DocumentNumber::next($this->database, 'expenses', $companyId, $issueDate, self::NumberPrefix, lock: true);
				$row = $this->database->table('expenses')->insert($values + ['company_id' => $companyId, 'number' => $number]);
				return $row instanceof ActiveRow ? (int) $row['id'] : (int) $row;
			});
		} catch (\Throwable $e) {
			if ($attachment !== null) {
				$this->attachments->delete($companyId, $attachment);
			}
			throw $e;
		}

		// Replaced attachment: drop the old file only after the new one is saved
		if ($attachment !== null && is_string($oldAttachment)) {
			$this->attachments->delete($companyId, $oldAttachment);
		}
		$this->log($before, $this->getOrFail($companyId, $id));
		return $id;
	}


	public function markPaid(int $companyId, int $expenseId, \DateTimeInterface $paidAt): void
	{
		$this->change($companyId, $expenseId, ['paid_at' => $paidAt]);
	}


	public function markUnpaid(int $companyId, int $expenseId): void
	{
		$this->change($companyId, $expenseId, ['paid_at' => null]);
	}


	public function removeAttachment(int $companyId, int $expenseId): void
	{
		$expense = $this->getOrFail($companyId, $expenseId);
		$file = $expense['attachment'];
		$before = self::state($expense);
		$expense->update(['attachment' => null, 'attachment_name' => null]);
		$this->log($before, $expense);
		if (is_string($file)) {
			$this->attachments->delete($companyId, $file);
		}
	}


	public function delete(int $companyId, int $expenseId): void
	{
		$expense = $this->getOrFail($companyId, $expenseId);
		$file = $expense['attachment'];
		$before = self::state($expense);
		$label = self::label($expense);
		$expense->delete();
		$this->auditLog->record('expense', $expenseId, $companyId, $before, null, $label);
		if (is_string($file)) {
			$this->attachments->delete($companyId, $file);
		}
	}


	/** @param array<string, mixed> $values */
	private function change(int $companyId, int $expenseId, array $values): void
	{
		$expense = $this->getOrFail($companyId, $expenseId);
		$before = self::state($expense);
		$expense->update($values);
		$this->log($before, $expense);
	}


	/** @param array<string, mixed>|null $before */
	private function log(?array $before, ActiveRow $expense): void
	{
		$this->auditLog->record('expense', (int) $expense['id'], (int) $expense['company_id'], $before, self::state($expense), self::label($expense));
	}


	/** @return array<string, mixed> row without the internal file name */
	private static function state(ActiveRow $expense): array
	{
		return array_diff_key($expense->toArray(), ['attachment' => true]);
	}


	private static function label(ActiveRow $expense): string
	{
		return $expense['number'] . ' ' . $expense['supplier_name'];
	}


	public function getAttachmentPath(ActiveRow $expense): ?string
	{
		$file = $expense['attachment'];
		$path = is_string($file) ? $this->attachments->path((int) $expense['company_id'], $file) : null;
		return $path !== null && is_file($path) ? $path : null;
	}


	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private function normalize(array $data): array
	{
		$values = [];
		foreach (self::Columns as $column) {
			$value = $data[$column] ?? null;
			$values[$column] = is_string($value) ? (trim($value) !== '' ? trim($value) : null) : $value;
		}

		if ($values['supplier_name'] === null) {
			throw new ExpenseException('Zadejte dodavatele.');
		}
		$values['supplier_ico'] = is_string($values['supplier_ico']) ? CzechIdentifiers::normalizeIco($values['supplier_ico']) : null;
		$values['supplier_dic'] = is_string($values['supplier_dic']) ? CzechIdentifiers::normalizeDic($values['supplier_dic']) : null;
		$values['category'] = isset(self::Categories[(string) $values['category']]) ? $values['category'] : 'other';
		$values['payment_method'] = in_array($values['payment_method'], ['transfer', 'cash', 'card'], true) ? $values['payment_method'] : 'transfer';
		return $values;
	}


	/**
	 * @param array<string, mixed> $data
	 * @return array<string, string>
	 */
	private static function amounts(array $data, bool $vatPayer): array
	{
		$cents = fn(mixed $value): int => is_numeric($value) ? (int) round((float) $value * 100) : 0;
		$parts = ['base_21' => 0, 'vat_21' => 0, 'base_12' => 0, 'vat_12' => 0, 'base_0' => 0];
		if ($vatPayer) {
			foreach (array_keys($parts) as $column) {
				$parts[$column] = $cents($data[$column] ?? 0);
			}
		} else {
			$parts = ['base_21' => 0, 'vat_21' => 0, 'base_12' => 0, 'vat_12' => 0, 'base_0' => $cents($data['total'] ?? 0)];
		}

		$base = $parts['base_21'] + $parts['base_12'] + $parts['base_0'];
		$vat = $parts['vat_21'] + $parts['vat_12'];
		if ($base + $vat === 0) {
			throw new ExpenseException('Zadejte částku dokladu.');
		}

		$result = array_map(fn(int $amount): string => InvoiceCalculator::toDecimal($amount), $parts);
		$result['total_base'] = InvoiceCalculator::toDecimal($base);
		$result['total_vat'] = InvoiceCalculator::toDecimal($vat);
		$result['total'] = InvoiceCalculator::toDecimal($base + $vat);
		return $result;
	}


	/** Order must be the company's and not cancelled (unless already assigned). */
	private function checkOrder(int $companyId, mixed $orderId, ?ActiveRow $expense): ?int
	{
		if (!is_numeric($orderId) || (int) $orderId <= 0) {
			return null;
		}
		$orderId = (int) $orderId;
		if ($expense && (int) $expense['order_id'] === $orderId) {
			return $orderId;
		}
		$order = $this->database->table('orders')->where('company_id', $companyId)->where('id', $orderId)->fetch();
		if (!$order || $order['status'] === 'cancelled') {
			throw new ExpenseException('Náklad lze přiřadit jen k nezrušené objednávce této společnosti.');
		}
		return $orderId;
	}


	private function getOrFail(int $companyId, int $expenseId): ActiveRow
	{
		return $this->get($companyId, $expenseId) ?? throw new ExpenseException('Doklad nebyl nalezen.');
	}
}
