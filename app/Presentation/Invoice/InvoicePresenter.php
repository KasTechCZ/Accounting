<?php declare(strict_types=1);

namespace App\Presentation\Invoice;

use App\Model\Customer\CustomerFacade;
use App\Model\Invoice\InvoiceCalculator;
use App\Model\Invoice\InvoiceException;
use App\Model\Invoice\InvoiceFacade;
use App\Model\Invoice\QrPayment;
use App\Presentation\Accessory\CompanyScopedPresenter;
use App\Presentation\Accessory\SubjectFormFields;
use Nette\Application\Attributes\Persistent;
use Nette\Application\UI\Form;
use Nette\Database\Table\ActiveRow;
use Nette\Forms\Container;


/**
 * Invoices of the current company.
 */
final class InvoicePresenter extends CompanyScopedPresenter
{
	#[Persistent]
	public string $q = '';

	#[Persistent]
	public string $filter = '';

	private ?ActiveRow $invoice = null;

	/** Item rows rendered when the form is not submitted */
	private int $itemRows = 1;


	public function __construct(
		private readonly InvoiceFacade $invoiceFacade,
		private readonly CustomerFacade $customerFacade,
	) {
		parent::__construct();
	}


	public function renderDefault(): void
	{
		$filter = isset(InvoiceFacade::Filters[$this->filter]) ? $this->filter : '';
		$this->template->invoices = $this->invoiceFacade->findByCompany($this->getCompanyId(), $this->q, $filter);
		$this->template->stats = $this->invoiceFacade->getStats($this->getCompanyId());
		$this->template->filters = InvoiceFacade::Filters;
		$this->template->filter = $filter;
		$this->template->q = $this->q;
	}


	public function actionAdd(?int $customerId = null, ?int $copyFrom = null): void
	{
		$defaults = ['issue_date' => new \DateTimeImmutable('today'), 'payment_method' => 'transfer'];
		$items = [];

		if ($copyFrom !== null) {
			$source = $this->loadInvoice($copyFrom);
			$defaults += [
				'customer_id' => $source['customer_id'],
				'payment_method' => $source['payment_method'],
				'note' => $source['note'],
			];
			$items = $this->itemsToDefaults($source);
		}
		if ($customerId !== null && $this->customerFacade->get($this->getCompanyId(), $customerId)) {
			$defaults['customer_id'] = $customerId;
		}

		$this->setFormDefaults($defaults, $items);
	}


	public function renderAdd(): void
	{
		$this->template->nextNumber = $this->invoiceFacade->getNextNumber($this->getCompanyId(), new \DateTimeImmutable('today'));
		$this->template->hasCustomers = $this->customerFacade->findByCompany($this->getCompanyId())->count('*') > 0;
	}


	public function actionEdit(int $id): void
	{
		$this->invoice = $this->loadInvoice($id);
		if (!InvoiceFacade::isEditable($this->invoice)) {
			$this->flashMessage('Uhrazenou nebo stornovanou fakturu nelze upravit.', 'info');
			$this->redirect('detail', $id);
		}

		$this->setFormDefaults($this->invoice->toArray(), $this->itemsToDefaults($this->invoice));
	}


	public function renderEdit(): void
	{
		$this->template->invoice = $this->invoice;
		$this->template->hasCustomers = true;
	}


	public function renderDetail(int $id): void
	{
		$invoice = $this->loadInvoice($id);
		$items = $this->invoiceFacade->getItems($id)->fetchAll();
		$supplier = InvoiceFacade::getSnapshot($invoice, 'supplier');
		$totals = InvoiceCalculator::calculate(
			array_map(fn(ActiveRow $item): array => $item->toArray(), $items),
			(bool) $invoice['vat_payer'],
		);

		$qr = null;
		if ($invoice['payment_method'] === 'transfer' && $invoice['status'] === InvoiceFacade::StatusIssued) {
			$spayd = QrPayment::spayd(
				is_string($supplier['iban'] ?? null) ? $supplier['iban'] : null,
				is_string($supplier['bank_account'] ?? null) ? $supplier['bank_account'] : null,
				$totals->total,
				(string) $invoice['currency'],
				(string) $invoice['variable_symbol'],
				'Faktura ' . $invoice['number'],
				$invoice['due_date'] instanceof \DateTimeInterface ? $invoice['due_date'] : null,
				is_string($supplier['swift'] ?? null) ? $supplier['swift'] : null,
			);
			$qr = $spayd ? QrPayment::toDataUri($spayd) : null;
		}

		$this->template->invoice = $invoice;
		$this->template->items = $items;
		$this->template->supplier = $supplier;
		$this->template->customer = InvoiceFacade::getSnapshot($invoice, 'customer');
		$this->template->totals = $totals;
		$this->template->qr = $qr;
		$this->template->paymentMethods = InvoiceFacade::PaymentMethods;
		$this->template->countries = SubjectFormFields::Countries;
		$this->template->isEditable = InvoiceFacade::isEditable($invoice);
		$this->template->isOverdue = InvoiceFacade::isOverdue($invoice);
	}


	public function handlePaid(int $id): void
	{
		$this->changeStatus($id, fn() => $this->invoiceFacade->markPaid($this->getCompanyId(), $id, new \DateTimeImmutable('today')), 'Faktura byla označena jako uhrazená.');
	}


	public function handleUnpaid(int $id): void
	{
		$this->changeStatus($id, fn() => $this->invoiceFacade->markUnpaid($this->getCompanyId(), $id), 'Faktura byla vrácena mezi neuhrazené.');
	}


	public function handleCancel(int $id): void
	{
		$this->changeStatus($id, fn() => $this->invoiceFacade->cancel($this->getCompanyId(), $id), 'Faktura byla stornována.');
	}


	protected function createComponentSearchForm(): Form
	{
		$form = new Form;
		$form->setMethod('GET');
		$form->addText('q', 'Hledat')
			->setHtmlAttribute('placeholder', 'Číslo faktury, odběratel')
			->setHtmlType('search')
			->setDefaultValue($this->q);
		$form->addSubmit('send', 'Hledat');
		$form->onSuccess[] = function (Form $form, \stdClass $data): void {
			$this->redirect('default', ['q' => trim((string) $data->q)]);
		};
		return $form;
	}


	protected function createComponentInvoiceForm(): Form
	{
		$vatPayer = (bool) $this->company['vat_payer'];
		$form = new Form;

		$form->addSelect('customer_id', 'Odběratel', $this->getCustomerOptions())
			->setPrompt('— vyberte zákazníka —')
			->setRequired('Vyberte odběratele.');

		$form->addDate('issue_date', 'Datum vystavení')
			->setRequired('Zadejte datum vystavení.');
		if ($vatPayer) {
			$form->addDate('taxable_date', 'DUZP')
				->setOption('description', 'Prázdné = datum vystavení');
		}
		$form->addDate('due_date', 'Datum splatnosti')
			->setOption('description', 'Prázdné = podle splatnosti zákazníka / společnosti');
		$form->addSelect('payment_method', 'Způsob úhrady', InvoiceFacade::PaymentMethods)
			->setRequired();
		$form->addTextArea('note', 'Text na faktuře')
			->setHtmlAttribute('rows', 2)
			->addRule($form::MaxLength, null, 2000);

		$items = $form->addContainer('items');
		foreach ($this->getItemKeys() as $key) {
			$this->addItemRow($items->addContainer($key), $vatPayer);
		}

		$form->addSubmit('send', $this->invoice ? 'Uložit fakturu' : 'Vystavit fakturu');

		$form->onValidate[] = function (Form $form): void {
			if (!$this->getFilledItems($form)) {
				$form->addError('Přidejte alespoň jednu položku.');
			}
		};
		$form->onSuccess[] = $this->invoiceFormSucceeded(...);
		return $form;
	}


	private function invoiceFormSucceeded(Form $form): void
	{
		/** @var array<string, mixed> $values */
		$values = $form->getValues('array');
		unset($values['items']);

		try {
			$id = $this->invoiceFacade->save(
				$this->getCompanyId(),
				$this->invoice ? (int) $this->invoice['id'] : null,
				$values,
				$this->getFilledItems($form),
			);
		} catch (InvoiceException $e) {
			$form->addError($e->getMessage());
			return;
		}

		$this->flashMessage($this->invoice ? 'Faktura byla uložena.' : 'Faktura byla vystavena.', 'success');
		$this->redirect('detail', ['id' => $id, 'q' => null, 'filter' => null]);
	}


	private function addItemRow(Container $row, bool $vatPayer): void
	{
		$description = $row->addText('description')
			->setHtmlAttribute('placeholder', 'Popis položky')
			->addRule(Form::MaxLength, null, 500);
		$row->addFloat('quantity')
			->setDefaultValue(1)
			->setHtmlAttribute('step', 'any')
			->addConditionOn($description, Form::Filled)
				->setRequired('Zadejte množství.');
		$row->addText('unit')
			->setHtmlAttribute('placeholder', 'ks')
			->addRule(Form::MaxLength, null, 20);
		$row->addFloat('unit_price')
			->setHtmlAttribute('step', 'any')
			->addConditionOn($description, Form::Filled)
				->setRequired('Zadejte cenu.');
		if ($vatPayer) {
			$row->addSelect('vat_rate', null, array_combine(InvoiceCalculator::VatRates, array_map(
				fn(int $rate): string => $rate . ' %',
				InvoiceCalculator::VatRates,
			)))->setDefaultValue(InvoiceCalculator::VatRates[0]);
		}
	}


	/** @return list<array<string, mixed>> */
	private function getFilledItems(Form $form): array
	{
		$result = [];
		$rows = $form->getUntrustedValues('array')['items'] ?? [];
		foreach (is_array($rows) ? $rows : [] as $row) {
			if (is_array($row) && trim((string) ($row['description'] ?? '')) !== '') {
				$result[] = $row;
			}
		}
		return $result;
	}


	/** @return list<int|string> */
	private function getItemKeys(): array
	{
		$posted = $this->getHttpRequest()->getPost('items');
		if (is_array($posted) && $posted) {
			return array_values(array_filter(array_keys($posted), fn($key): bool => (bool) preg_match('~^\d{1,3}$~', (string) $key)));
		}
		return range(0, max($this->itemRows, 1) - 1);
	}


	/**
	 * @param array<string, mixed> $defaults
	 * @param list<array<string, mixed>> $items
	 */
	private function setFormDefaults(array $defaults, array $items): void
	{
		$this->itemRows = max(count($items), 1);
		$defaults['items'] = $items;
		$this->getComponent('invoiceForm')->setDefaults($defaults);
	}


	/** @return list<array<string, mixed>> */
	private function itemsToDefaults(ActiveRow $invoice): array
	{
		$items = [];
		foreach ($this->invoiceFacade->getItems((int) $invoice['id']) as $item) {
			$items[] = [
				'description' => $item['description'],
				'quantity' => (float) $item['quantity'],
				'unit' => $item['unit'],
				'unit_price' => (float) $item['unit_price'],
				'vat_rate' => (int) round((float) $item['vat_rate']),
			];
		}
		return $items;
	}


	/** @return array<int, string> */
	private function getCustomerOptions(): array
	{
		$options = [];
		foreach ($this->customerFacade->findByCompany($this->getCompanyId()) as $customer) {
			$options[(int) $customer['id']] = $customer['name'] . ($customer['ico'] ? ' (IČO ' . $customer['ico'] . ')' : '');
		}

		$currentId = $this->invoice?->offsetGet('customer_id');
		if (is_int($currentId) && !isset($options[$currentId])) {
			$archived = $this->customerFacade->get($this->getCompanyId(), $currentId);
			if ($archived) {
				$options[$currentId] = $archived['name'] . ' (archivovaný)';
			}
		}

		return $options;
	}


	/** @param \Closure(): void $action */
	private function changeStatus(int $id, \Closure $action, string $message): void
	{
		try {
			$action();
			$this->flashMessage($message, 'success');
		} catch (InvoiceException $e) {
			$this->flashMessage($e->getMessage(), 'error');
		}
		$this->redirect('detail', $id);
	}


	private function loadInvoice(int $id): ActiveRow
	{
		return $this->invoiceFacade->get($this->getCompanyId(), $id)
			?? $this->error('Faktura nebyla nalezena.');
	}
}
