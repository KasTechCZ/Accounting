<?php declare(strict_types=1);

namespace App\Model\Order;

use App\Model\Audit\AuditLog;
use App\Model\Common\DocumentNumber;
use App\Model\Invoice\InvoiceCalculator;
use App\Model\Invoice\InvoiceException;
use App\Model\Invoice\InvoiceFacade;
use Nette;
use Nette\Database\Table\ActiveRow;
use Nette\Database\Table\Selection;


/**
 * Orders received from customers; an open order can be turned into an invoice.
 */
final class OrderFacade
{
	public const NumberPrefix = 'OBJ';

	public const StatusNew = 'new';
	public const StatusConfirmed = 'confirmed';
	public const StatusInvoiced = 'invoiced';
	public const StatusCancelled = 'cancelled';

	public const Statuses = [
		self::StatusNew => 'Nová',
		self::StatusConfirmed => 'Potvrzená',
		self::StatusInvoiced => 'Vyfakturovaná',
		self::StatusCancelled => 'Zrušená',
	];

	public const Filters = [
		'' => 'Vše',
		'open' => 'Otevřené',
		'invoiced' => 'Vyfakturované',
		'cancelled' => 'Zrušené',
	];

	private const OpenStatuses = [self::StatusNew, self::StatusConfirmed];


	public function __construct(
		private readonly Nette\Database\Explorer $database,
		private readonly InvoiceFacade $invoiceFacade,
		private readonly AuditLog $auditLog,
	) {
	}


	/** @return Selection<ActiveRow> */
	public function findByCompany(int $companyId, ?string $search = null, string $filter = ''): Selection
	{
		$selection = $this->database->table('orders')
			->where('company_id', $companyId)
			->order('order_date DESC, number DESC');

		match ($filter) {
			'open' => $selection->where('status', self::OpenStatuses),
			'invoiced' => $selection->where('status', self::StatusInvoiced),
			'cancelled' => $selection->where('status', self::StatusCancelled),
			default => null,
		};

		$search = trim((string) $search);
		if ($search !== '') {
			$like = '%' . addcslashes($search, '%_\\') . '%';
			$selection->where('number LIKE ? OR customer_name LIKE ? OR customer_reference LIKE ?', $like, $like, $like);
		}

		return $selection;
	}


	public function get(int $companyId, int $orderId): ?ActiveRow
	{
		return $this->database->table('orders')
			->where('company_id', $companyId)
			->where('id', $orderId)
			->fetch();
	}


	/**
	 * Invoices issued for the order (N:N).
	 * @return Selection<ActiveRow>
	 */
	public function getInvoices(int $orderId): Selection
	{
		return $this->database->table('invoices')
			->where(':invoice_orders.order_id', $orderId)
			->order('number');
	}


	/** Sum of non-cancelled linked invoices. */
	public function getInvoicedTotal(int $orderId): float
	{
		$total = $this->database->query('
			SELECT COALESCE(SUM(i.total), 0)
			FROM invoices i
			JOIN invoice_orders io ON io.invoice_id = i.id
			WHERE io.order_id = ? AND i.status != ?
		', $orderId, InvoiceFacade::StatusCancelled)->fetchField();
		return is_numeric($total) ? (float) $total : 0.0;
	}


	/**
	 * Open orders without any invoice (whole-order invoicing).
	 * @return array<int, string>
	 */
	public function getUninvoicedOptions(int $companyId): array
	{
		$invoiced = $this->database->table('invoice_orders')->select('DISTINCT order_id')->fetchPairs(null, 'order_id');
		return array_diff_key($this->getLinkableOptions($companyId), array_flip(array_map('intval', $invoiced)));
	}


	/**
	 * Orders an invoice may link: open ones plus those already linked to it.
	 * @return array<int, string>
	 */
	public function getLinkableOptions(int $companyId, ?int $invoiceId = null): array
	{
		$linked = $invoiceId
			? $this->database->table('invoice_orders')->where('invoice_id', $invoiceId)->fetchPairs(null, 'order_id')
			: [];
		$selection = $this->database->table('orders')
			->where('company_id', $companyId)
			->order('number DESC');
		$linked
			? $selection->where('status IN ? OR id IN ?', self::OpenStatuses, $linked)
			: $selection->where('status', self::OpenStatuses);

		$options = [];
		foreach ($selection as $order) {
			$options[(int) $order['id']] = $order['number'] . ' – ' . $order['customer_name']
				. ($order['customer_reference'] ? ' (' . $order['customer_reference'] . ')' : '');
		}
		return $options;
	}


	/** @return Selection<ActiveRow> */
	public function getItems(int $orderId): Selection
	{
		return $this->database->table('order_items')
			->where('order_id', $orderId)
			->order('position');
	}


	public static function isOpen(ActiveRow $order): bool
	{
		return in_array($order['status'], self::OpenStatuses, true);
	}


	public function getNextNumber(int $companyId, \DateTimeInterface $date): string
	{
		return DocumentNumber::next($this->database, 'orders', $companyId, $date, self::NumberPrefix);
	}


	public function countOpen(int $companyId): int
	{
		return $this->database->table('orders')
			->where('company_id', $companyId)
			->where('status', self::OpenStatuses)
			->count('*');
	}


	/**
	 * @param array<string, mixed> $data
	 * @param list<array<string, mixed>> $items
	 */
	public function save(int $companyId, ?int $orderId, array $data, array $items): int
	{
		if (!$items) {
			throw new OrderException('Objednávka musí mít alespoň jednu položku.');
		}
		$orderDate = $data['order_date'] ?? null;
		if (!$orderDate instanceof \DateTimeInterface) {
			throw new OrderException('Chybí datum objednávky.');
		}

		return $this->database->transaction(function () use ($companyId, $orderId, $data, $items, $orderDate): int {
			$company = $this->database->table('companies')->get($companyId)
				?? throw new OrderException('Společnost neexistuje.');
			$customer = $this->database->table('customers')
				->where('company_id', $companyId)
				->where('id', (int) ($data['customer_id'] ?? 0))
				->fetch()
				?? throw new OrderException('Zákazník nebyl nalezen.');

			$order = null;
			if ($orderId !== null) {
				$order = $this->getOrFail($companyId, $orderId);
				if (!self::isOpen($order)) {
					throw new OrderException('Vyfakturovanou nebo zrušenou objednávku nelze upravit.');
				}
			}
			$before = $order ? $this->state($order) : null;

			$vatPayer = (bool) $company['vat_payer'];
			$totals = InvoiceCalculator::calculate($items, $vatPayer);
			$deliveryDate = $data['delivery_date'] ?? null;

			$values = [
				'customer_id' => (int) $customer['id'],
				'customer_name' => (string) $customer['name'],
				'customer_reference' => trim((string) ($data['customer_reference'] ?? '')) ?: null,
				'vat_payer' => $vatPayer,
				'order_date' => $orderDate,
				'delivery_date' => $deliveryDate instanceof \DateTimeInterface ? $deliveryDate : null,
				'total_base' => InvoiceCalculator::toDecimal($totals->base),
				'total_vat' => InvoiceCalculator::toDecimal($totals->vat),
				'total' => InvoiceCalculator::toDecimal($totals->total),
				'note' => trim((string) ($data['note'] ?? '')) ?: null,
			];

			if ($order) {
				$order->update($values);
				$this->database->table('order_items')->where('order_id', $order['id'])->delete();
				$orderId = (int) $order['id'];
			} else {
				$number = DocumentNumber::next($this->database, 'orders', $companyId, $orderDate, self::NumberPrefix, lock: true);
				$row = $this->database->table('orders')->insert($values + [
					'company_id' => $companyId,
					'number' => $number,
					'status' => self::StatusNew,
				]);
				$orderId = $row instanceof ActiveRow ? (int) $row['id'] : (int) $row;
			}

			foreach ($items as $i => $item) {
				$this->database->table('order_items')->insert([
					'order_id' => $orderId,
					'position' => $i + 1,
					'description' => trim((string) $item['description']),
					'quantity' => (float) $item['quantity'],
					'unit' => trim((string) ($item['unit'] ?? '')) ?: null,
					'unit_price' => (float) $item['unit_price'],
					'vat_rate' => $vatPayer ? (float) ($item['vat_rate'] ?? 0) : 0,
					'total_base' => InvoiceCalculator::toDecimal($totals->items[$i]),
				]);
			}

			$this->log($before, $this->getOrFail($companyId, $orderId));
			return $orderId;
		});
	}


	public function confirm(int $companyId, int $orderId): void
	{
		$this->changeStatus($companyId, $orderId, [self::StatusNew], self::StatusConfirmed, 'Potvrdit lze jen novou objednávku.');
	}


	public function cancel(int $companyId, int $orderId): void
	{
		$this->changeStatus($companyId, $orderId, self::OpenStatuses, self::StatusCancelled, 'Zrušit lze jen otevřenou objednávku.');
	}


	public function markInvoiced(int $companyId, int $orderId): void
	{
		$this->changeStatus($companyId, $orderId, self::OpenStatuses, self::StatusInvoiced, 'Jako vyfakturovanou lze označit jen otevřenou objednávku.');
	}


	/** Cancelled → new, invoiced → confirmed (another partial invoice). */
	public function reopen(int $companyId, int $orderId): void
	{
		$this->database->transaction(function () use ($companyId, $orderId): void {
			$order = $this->lockOrFail($companyId, $orderId);
			$status = match ($order['status']) {
				self::StatusCancelled => self::StatusNew,
				self::StatusInvoiced => self::StatusConfirmed,
				default => throw new OrderException('Objednávka je už otevřená.'),
			};
			$this->setStatus($order, $status);
		});
	}


	/**
	 * One invoice (dated today) from open orders of one customer.
	 * @param list<int> $orderIds
	 */
	public function createInvoice(int $companyId, array $orderIds): int
	{
		$orderIds = array_values(array_unique($orderIds));
		if (!$orderIds) {
			throw new OrderException('Vyberte alespoň jednu objednávku.');
		}

		return $this->database->transaction(function () use ($companyId, $orderIds): int {
			$orders = [];
			foreach ($orderIds as $orderId) {
				$orders[] = $order = $this->lockOrFail($companyId, $orderId);
				if (!self::isOpen($order)) {
					throw new OrderException("Objednávka {$order['number']} není otevřená.");
				}
				if ($this->getInvoices($orderId)->count('*')) {
					throw new OrderException("Objednávka {$order['number']} už má fakturu, další vystavte jako dílčí.");
				}
			}
			usort($orders, fn(ActiveRow $a, ActiveRow $b): int => strcmp((string) $a['number'], (string) $b['number']));

			$customerIds = array_unique(array_map(fn(ActiveRow $order) => $order['customer_id'], $orders));
			$customerId = count($customerIds) === 1 ? reset($customerIds) : null;
			if (!is_int($customerId)) {
				throw new OrderException('Společně lze vyfakturovat jen objednávky jednoho zákazníka.');
			}

			$items = $references = $notes = [];
			foreach ($orders as $order) {
				foreach ($this->getItems((int) $order['id']) as $item) {
					$items[] = $item->toArray();
				}
				$references[] = $order['customer_reference'] ?? $order['number'];
				if ($order['note']) {
					$notes[] = $order['note'];
				}
			}

			$note = (count($references) > 1 ? 'Fakturujeme Vám dle objednávek č. ' : 'Fakturujeme Vám dle objednávky č. ')
				. implode(', ', $references) . '.'
				. ($notes ? "\n" . implode("\n", $notes) : '');

			try {
				$invoiceId = $this->invoiceFacade->save($companyId, null, [
					'customer_id' => $customerId,
					'issue_date' => new \DateTimeImmutable('today'),
					'payment_method' => 'transfer',
					'note' => $note,
					'order_ids' => array_map(fn(ActiveRow $order): int => (int) $order['id'], $orders),
				], $items);
			} catch (InvoiceException $e) {
				throw new OrderException($e->getMessage(), previous: $e);
			}

			foreach ($orders as $order) {
				$this->setStatus($order, self::StatusInvoiced);
			}
			return $invoiceId;
		});
	}


	/** @param list<string> $from */
	private function changeStatus(int $companyId, int $orderId, array $from, string $to, string $error): void
	{
		$this->database->transaction(function () use ($companyId, $orderId, $from, $to, $error): void {
			$order = $this->lockOrFail($companyId, $orderId);
			if (!in_array($order['status'], $from, true)) {
				throw new OrderException($error);
			}
			$this->setStatus($order, $to);
		});
	}


	private function setStatus(ActiveRow $order, string $status): void
	{
		$before = $order->toArray();
		$order->update(['status' => $status]);
		$this->log($before, $order, withItems: false);
	}


	/** @param array<string, mixed>|null $before */
	private function log(?array $before, ActiveRow $order, bool $withItems = true): void
	{
		$after = $withItems ? $this->state($order) : $order->toArray();
		$this->auditLog->record('order', (int) $order['id'], (int) $order['company_id'], $before, $after, (string) $order['number']);
	}


	/** @return array<string, mixed> row with items as readable lines */
	private function state(ActiveRow $order): array
	{
		$items = array_map(AuditLog::itemLine(...), array_values($this->getItems((int) $order['id'])->fetchAll()));
		return $order->toArray() + ['items' => $items];
	}


	private function lockOrFail(int $companyId, int $orderId): ActiveRow
	{
		$this->database->query('SELECT id FROM orders WHERE company_id = ? AND id = ? FOR UPDATE', $companyId, $orderId);
		return $this->getOrFail($companyId, $orderId);
	}


	private function getOrFail(int $companyId, int $orderId): ActiveRow
	{
		return $this->get($companyId, $orderId) ?? throw new OrderException('Objednávka nebyla nalezena.');
	}
}
