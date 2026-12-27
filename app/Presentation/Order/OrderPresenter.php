<?php declare(strict_types=1);

namespace App\Presentation\Order;

use App\Model\Customer\CustomerFacade;
use App\Model\Expense\ExpenseFacade;
use App\Model\Invoice\InvoiceCalculator;
use App\Model\Order\OrderException;
use App\Model\Order\OrderFacade;
use App\Presentation\Accessory\CompanyScopedPresenter;
use App\Presentation\Accessory\ItemRows;
use App\Presentation\Accessory\SubjectFormFields;
use Nette\Application\Attributes\Persistent;
use Nette\Application\UI\Form;
use Nette\Database\Table\ActiveRow;


/**
 * Orders received from customers of the current company.
 */
final class OrderPresenter extends CompanyScopedPresenter
{
	#[Persistent]
	public string $q = '';

	#[Persistent]
	public string $filter = '';

	private ?ActiveRow $order = null;

	/** Item rows rendered when the form is not submitted */
	private int $itemRows = 1;


	public function __construct(
		private readonly OrderFacade $orderFacade,
		private readonly CustomerFacade $customerFacade,
		private readonly ExpenseFacade $expenseFacade,
	) {
		parent::__construct();
	}


	public function renderDefault(): void
	{
		$filter = isset(OrderFacade::Filters[$this->filter]) ? $this->filter : '';
		$this->template->orders = $this->orderFacade->findByCompany($this->getCompanyId(), $this->q, $filter);
		$this->template->filters = OrderFacade::Filters;
		$this->template->filter = $filter;
		$this->template->q = $this->q;
	}


	public function actionAdd(?int $customerId = null, ?int $copyFrom = null): void
	{
		$defaults = ['order_date' => new \DateTimeImmutable('today')];
		$items = [];

		if ($copyFrom !== null) {
			$source = $this->loadOrder($copyFrom);
			$defaults += ['customer_id' => $source['customer_id'], 'note' => $source['note']];
			$items = ItemRows::toDefaults($this->orderFacade->getItems($copyFrom));
		}
		if ($customerId !== null && $this->customerFacade->get($this->getCompanyId(), $customerId)) {
			$defaults['customer_id'] = $customerId;
		}

		$this->setFormDefaults($defaults, $items);
	}


	public function renderAdd(): void
	{
		$this->template->nextNumber = $this->orderFacade->getNextNumber($this->getCompanyId(), new \DateTimeImmutable('today'));
		$this->template->hasCustomers = $this->customerFacade->findByCompany($this->getCompanyId())->count('*') > 0;
	}


	public function actionEdit(int $id): void
	{
		$this->order = $this->loadOrder($id);
		if (!OrderFacade::isOpen($this->order)) {
			$this->flashMessage('Vyfakturovanou nebo zrušenou objednávku nelze upravit.', 'info');
			$this->redirect('detail', $id);
		}

		$this->setFormDefaults($this->order->toArray(), ItemRows::toDefaults($this->orderFacade->getItems($id)));
	}


	public function renderEdit(): void
	{
		$this->template->order = $this->order;
		$this->template->hasCustomers = true;
	}


	public function renderDetail(int $id): void
	{
		$order = $this->loadOrder($id);
		$this->showHistory('order', $id, $this->getCompanyId());
		$items = $this->orderFacade->getItems($id)->fetchAll();
		$customer = $order['customer_id'] ? $this->customerFacade->get($this->getCompanyId(), (int) $order['customer_id']) : null;

		$this->template->order = $order;
		$this->template->items = $items;
		$this->template->supplier = $this->company->toArray();
		$this->template->customer = $customer?->toArray() ?? ['name' => $order['customer_name'], 'street' => '', 'zip' => '', 'city' => ''];
		$this->template->totals = InvoiceCalculator::calculate(
			array_map(fn(ActiveRow $item): array => $item->toArray(), $items),
			(bool) $order['vat_payer'],
		);
		$this->template->statuses = OrderFacade::Statuses;
		$this->template->countries = SubjectFormFields::Countries;
		$this->template->isOpen = OrderFacade::isOpen($order);
		$this->template->invoices = $this->orderFacade->getInvoices($id)->fetchAll();
		$this->template->invoicedTotal = $this->orderFacade->getInvoicedTotal($id);
		$this->template->expenses = $expenses = $this->expenseFacade->findByOrder($this->getCompanyId(), $id)->fetchAll();

		// Profit without VAT: non-cancelled invoices minus expenses
		$revenue = 0.0;
		foreach ($this->template->invoices as $invoice) {
			$revenue += $invoice['status'] === 'cancelled' ? 0 : (float) $invoice['total_base'];
		}
		$costs = array_sum(array_map(fn(ActiveRow $e): float => (float) $e['total_base'], $expenses));
		$this->template->revenue = $revenue;
		$this->template->costs = $costs;
	}


	public function handleConfirm(int $id): void
	{
		$this->changeStatus($id, fn() => $this->orderFacade->confirm($this->getCompanyId(), $id), 'Objednávka byla potvrzena.');
	}


	public function handleCancel(int $id): void
	{
		$this->changeStatus($id, fn() => $this->orderFacade->cancel($this->getCompanyId(), $id), 'Objednávka byla zrušena.');
	}


	public function handleReopen(int $id): void
	{
		$this->changeStatus($id, fn() => $this->orderFacade->reopen($this->getCompanyId(), $id), 'Objednávka byla obnovena.');
	}


	public function handleMarkInvoiced(int $id): void
	{
		$this->changeStatus($id, fn() => $this->orderFacade->markInvoiced($this->getCompanyId(), $id), 'Objednávka byla označena jako vyfakturovaná.');
	}


	public function handleInvoice(int $id): void
	{
		$this->createInvoice([$id], fn() => $this->redirect('detail', $id));
	}


	protected function createComponentSearchForm(): Form
	{
		$form = new Form;
		$form->setMethod('GET');
		$form->addText('q', 'Hledat')
			->setHtmlAttribute('placeholder', 'Číslo, zákazník, číslo obj. zákazníka')
			->setHtmlType('search')
			->setDefaultValue($this->q);
		$form->addSubmit('send', 'Hledat');
		$form->onSuccess[] = function (Form $form, \stdClass $data): void {
			$this->redirect('default', ['q' => trim((string) $data->q)]);
		};
		return $form;
	}


	/** Bulk invoicing: checkboxes in the order list. */
	protected function createComponentInvoiceOrdersForm(): Form
	{
		$form = new Form;
		$form->addCheckboxList('orders', null, $this->orderFacade->getUninvoicedOptions($this->getCompanyId()));
		$form->addSubmit('send', 'Vyfakturovat vybrané');
		$form->onSuccess[] = function (Form $form, \stdClass $data): void {
			$ids = array_values(array_map('intval', (array) $data->orders));
			$this->createInvoice($ids, fn() => $this->redirect('this'));
		};
		return $form;
	}


	protected function createComponentOrderForm(): Form
	{
		$vatPayer = (bool) $this->company['vat_payer'];
		$form = new Form;

		$form->addSelect('customer_id', 'Zákazník', $this->getCustomerOptions())
			->setPrompt('— vyberte zákazníka —')
			->setRequired('Vyberte zákazníka.');
		$form->addText('customer_reference', 'Číslo objednávky zákazníka')
			->addRule($form::MaxLength, null, 50);
		$form->addDate('order_date', 'Datum objednávky')
			->setRequired('Zadejte datum objednávky.');
		$form->addDate('delivery_date', 'Termín dodání');
		$form->addTextArea('note', 'Poznámka')
			->setHtmlAttribute('rows', 2)
			->setOption('description', 'Přenese se na fakturu.')
			->addRule($form::MaxLength, null, 2000);

		ItemRows::add($form, ItemRows::keys($this->getHttpRequest(), $this->itemRows), $vatPayer);

		$form->addSubmit('send', $this->order ? 'Uložit objednávku' : 'Založit objednávku');
		$form->onSuccess[] = $this->orderFormSucceeded(...);
		return $form;
	}


	private function orderFormSucceeded(Form $form): void
	{
		/** @var array<string, mixed> $values */
		$values = $form->getValues('array');
		unset($values['items']);

		try {
			$id = $this->orderFacade->save(
				$this->getCompanyId(),
				$this->order ? (int) $this->order['id'] : null,
				$values,
				ItemRows::filled($form),
			);
		} catch (OrderException $e) {
			$form->addError($e->getMessage());
			return;
		}

		$this->flashMessage($this->order ? 'Objednávka byla uložena.' : 'Objednávka byla založena.', 'success');
		$this->redirect('detail', ['id' => $id, 'q' => null, 'filter' => null]);
	}


	/**
	 * @param array<string, mixed> $defaults
	 * @param list<array<string, mixed>> $items
	 */
	private function setFormDefaults(array $defaults, array $items): void
	{
		$this->itemRows = max(count($items), 1);
		$defaults['items'] = $items;
		$this->getComponent('orderForm')->setDefaults($defaults);
	}


	/** @return array<int, string> */
	private function getCustomerOptions(): array
	{
		$options = [];
		foreach ($this->customerFacade->findByCompany($this->getCompanyId()) as $customer) {
			$options[(int) $customer['id']] = $customer['name'] . ($customer['ico'] ? ' (IČO ' . $customer['ico'] . ')' : '');
		}

		$currentId = $this->order?->offsetGet('customer_id');
		if (is_int($currentId) && !isset($options[$currentId])) {
			$archived = $this->customerFacade->get($this->getCompanyId(), $currentId);
			if ($archived) {
				$options[$currentId] = $archived['name'] . ' (archivovaný)';
			}
		}

		return $options;
	}


	/**
	 * @param list<int> $orderIds
	 * @param \Closure(): never $onError
	 */
	private function createInvoice(array $orderIds, \Closure $onError): void
	{
		try {
			$invoiceId = $this->orderFacade->createInvoice($this->getCompanyId(), $orderIds);
		} catch (OrderException $e) {
			$this->flashMessage($e->getMessage(), 'error');
			$onError();
		}
		$this->flashMessage('Faktura byla vystavena z objednávky. Datum, splatnost i text můžete ještě upravit.', 'success');
		$this->redirect('Invoice:detail', ['id' => $invoiceId, 'q' => null, 'filter' => null]);
	}


	/** @param \Closure(): void $action */
	private function changeStatus(int $id, \Closure $action, string $message): void
	{
		try {
			$action();
			$this->flashMessage($message, 'success');
		} catch (OrderException $e) {
			$this->flashMessage($e->getMessage(), 'error');
		}
		$this->redirect('detail', $id);
	}


	private function loadOrder(int $id): ActiveRow
	{
		return $this->orderFacade->get($this->getCompanyId(), $id)
			?? $this->error('Objednávka nebyla nalezena.');
	}
}
