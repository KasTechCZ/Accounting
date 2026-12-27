<?php declare(strict_types=1);

namespace App\Presentation\Expense;

use App\Model\Common\CzechIdentifiers;
use App\Model\Expense\ExpenseAttachments;
use App\Model\Expense\ExpenseException;
use App\Model\Expense\ExpenseFacade;
use App\Model\Expense\Extraction\ExpenseExtractor;
use App\Model\Export\ExportFacade;
use App\Model\Invoice\InvoiceFacade;
use App\Presentation\Accessory\CompanyScopedPresenter;
use Nette\Application\Attributes\Persistent;
use Nette\Application\Responses\FileResponse;
use Nette\Application\UI\Form;
use Nette\Database\Table\ActiveRow;
use Nette\Forms\Controls\BaseControl;
use Nette\Http\FileUpload;


/**
 * Expenses (náklady) of the current company.
 */
final class ExpensePresenter extends CompanyScopedPresenter
{
	#[Persistent]
	public string $q = '';

	#[Persistent]
	public string $filter = '';

	#[Persistent]
	public string $category = '';

	private ?ActiveRow $expense = null;


	public function __construct(
		private readonly ExpenseFacade $expenseFacade,
		private readonly ExpenseExtractor $extractor,
		private readonly ExportFacade $exportFacade,
	) {
		parent::__construct();
	}


	public function renderDefault(): void
	{
		$filter = isset(ExpenseFacade::Filters[$this->filter]) ? $this->filter : '';
		$category = isset(ExpenseFacade::Categories[$this->category]) ? $this->category : '';
		$this->template->expenses = $this->expenseFacade->findByCompany($this->getCompanyId(), $this->q, $filter, $category);
		$this->template->stats = $this->expenseFacade->getStats($this->getCompanyId());
		$this->template->filters = ExpenseFacade::Filters;
		$this->template->categories = ExpenseFacade::Categories;
		$this->template->filter = $filter;
		$this->template->category = $category;
		$this->template->q = $this->q;
		$this->template->exportYears = $this->exportFacade->getYears($this->getCompanyId(), 'expenses');
	}


	public function actionAdd(?int $copyFrom = null, ?int $orderId = null): void
	{
		$defaults = ['issue_date' => new \DateTimeImmutable('today'), 'payment_method' => 'transfer', 'category' => 'other'];
		if ($orderId !== null && isset($this->expenseFacade->getOrderOptions($this->getCompanyId())[$orderId])) {
			$defaults['order_id'] = $orderId;
		}
		if ($copyFrom !== null) {
			$source = $this->loadExpense($copyFrom)->toArray();
			unset($source['id'], $source['number'], $source['document_number'], $source['variable_symbol'], $source['paid_at']);
			$defaults = ['issue_date' => new \DateTimeImmutable('today'), 'due_date' => null, 'taxable_date' => null] + $source;
			$defaults['total'] = $source['total'];
		}
		$this->getComponent('expenseForm')->setDefaults($defaults);
	}


	public function renderAdd(): void
	{
		$this->template->nextNumber = $this->expenseFacade->getNextNumber($this->getCompanyId(), new \DateTimeImmutable('today'));
		$this->template->suppliers = $this->expenseFacade->getSuppliers($this->getCompanyId());
	}


	public function actionEdit(int $id): void
	{
		$this->expense = $this->loadExpense($id);
		$this->getComponent('expenseForm')->setDefaults($this->expense->toArray());
	}


	public function renderEdit(): void
	{
		$this->template->expense = $this->expense;
		$this->showHistory('expense', (int) $this->expense?->offsetGet('id'), $this->getCompanyId());
		$this->template->suppliers = $this->expenseFacade->getSuppliers($this->getCompanyId());
		$this->template->isOverdue = $this->expense && ExpenseFacade::isOverdue($this->expense);
	}


	public function actionAttachment(int $id): void
	{
		$expense = $this->loadExpense($id);
		$path = $this->expenseFacade->getAttachmentPath($expense) ?? $this->error('Příloha nebyla nalezena.');
		$type = mime_content_type($path) ?: 'application/octet-stream';
		$inline = in_array($type, ExpenseAttachments::InlineTypes, true);
		$this->getHttpResponse()->setHeader('X-Content-Type-Options', 'nosniff');
		$this->sendResponse(new FileResponse($path, (string) ($expense['attachment_name'] ?? basename($path)), $inline ? $type : 'application/octet-stream', forceDownload: !$inline));
	}


	/** POST multipart "upload" → JSON with fields read from the document (nothing is stored). */
	public function actionExtract(): void
	{
		$request = $this->getHttpRequest();
		$upload = $request->isMethod('POST') ? $request->getFile('upload') : null;
		$type = $upload?->isOk() ? (string) $upload->getContentType() : '';
		if (!$upload || !isset(ExpenseAttachments::AllowedTypes[$type]) || $upload->getSize() > ExpenseAttachments::MaxSize) {
			$this->sendJson(['source' => null, 'fields' => [], 'warnings' => ['Soubor nelze přečíst (PDF, obrázek nebo ISDOC do 10 MB).']]);
		}

		$ownIds = array_values(array_filter([(string) $this->company['ico'], (string) $this->company['dic']]));
		$result = $this->extractor->extract($upload->getTemporaryFile(), $type, $ownIds);
		$this->sendJson(['source' => $result->source, 'fields' => $result->fields, 'warnings' => $result->warnings]);
	}


	public function handlePaid(int $id): void
	{
		$this->change($id, fn() => $this->expenseFacade->markPaid($this->getCompanyId(), $id, new \DateTimeImmutable('today')), 'Doklad byl označen jako uhrazený.');
	}


	public function handleUnpaid(int $id): void
	{
		$this->change($id, fn() => $this->expenseFacade->markUnpaid($this->getCompanyId(), $id), 'Doklad byl vrácen mezi neuhrazené.');
	}


	public function handleRemoveAttachment(int $id): void
	{
		$this->change($id, fn() => $this->expenseFacade->removeAttachment($this->getCompanyId(), $id), 'Příloha byla odebrána.');
	}


	public function handleDelete(int $id): void
	{
		try {
			$this->expenseFacade->delete($this->getCompanyId(), $id);
			$this->flashMessage('Doklad byl smazán.', 'success');
		} catch (ExpenseException $e) {
			$this->flashMessage($e->getMessage(), 'error');
		}
		$this->redirect('default');
	}


	protected function createComponentSearchForm(): Form
	{
		$form = new Form;
		$form->setMethod('GET');
		$form->addText('q', 'Hledat')
			->setHtmlAttribute('placeholder', 'Dodavatel, IČO, číslo dokladu, popis')
			->setHtmlType('search')
			->setDefaultValue($this->q);
		$form->addSelect('category', 'Kategorie', ExpenseFacade::Categories)
			->setPrompt('Všechny kategorie')
			->setDefaultValue(isset(ExpenseFacade::Categories[$this->category]) ? $this->category : null);
		$form->addSubmit('send', 'Hledat');
		$form->onSuccess[] = function (Form $form, \stdClass $data): void {
			$this->redirect('default', ['q' => trim((string) $data->q), 'category' => (string) $data->category]);
		};
		return $form;
	}


	protected function createComponentExpenseForm(): Form
	{
		$vatPayer = (bool) $this->company['vat_payer'];
		$form = new Form;

		$form->addText('supplier_name', 'Dodavatel')
			->setRequired('Zadejte dodavatele.')
			->setHtmlAttribute('list', 'suppliers')
			->setHtmlAttribute('autocomplete', 'off')
			->addRule($form::MaxLength, null, 255);
		$form->addText('supplier_ico', 'IČO')
			->setHtmlAttribute('inputmode', 'numeric')
			->setMaxLength(10)
			->addCondition($form::Filled)
				->addRule(fn(BaseControl $c): bool => CzechIdentifiers::isValidIco((string) $c->getValue()), 'IČO není platné.');
		$form->addText('supplier_dic', 'DIČ')
			->setMaxLength(15)
			->addCondition($form::Filled)
				->addRule(fn(BaseControl $c): bool => CzechIdentifiers::isValidDic((string) $c->getValue()), 'DIČ není platné (např. CZ12345678).');

		$form->addText('document_number', 'Číslo dokladu dodavatele')
			->addRule($form::MaxLength, null, 50);
		$form->addText('variable_symbol', 'Variabilní symbol')
			->setHtmlAttribute('inputmode', 'numeric')
			->addCondition($form::Filled)
				->addRule($form::Pattern, 'Variabilní symbol může mít nejvýše 10 číslic.', '\d{1,10}');
		$form->addSelect('category', 'Kategorie', ExpenseFacade::Categories)
			->setRequired();
		$currentOrder = $this->expense ? $this->expense['order_id'] : null;
		$form->addSelect('order_id', 'Objednávka', $this->expenseFacade->getOrderOptions($this->getCompanyId(), is_int($currentOrder) ? $currentOrder : null))
			->setPrompt('— bez objednávky —');
		$form->addText('description', 'Popis')
			->setHtmlAttribute('placeholder', 'Za co je doklad')
			->addRule($form::MaxLength, null, 255);

		$form->addDate('issue_date', 'Datum vystavení')
			->setRequired('Zadejte datum vystavení.');
		if ($vatPayer) {
			$form->addDate('taxable_date', 'DUZP');
		}
		$form->addDate('due_date', 'Datum splatnosti');
		$form->addSelect('payment_method', 'Způsob úhrady', InvoiceFacade::PaymentMethods);
		$form->addDate('paid_at', 'Uhrazeno dne');

		if ($vatPayer) {
			foreach (ExpenseFacade::Rates as $rate => [$baseColumn, $vatColumn]) {
				$form->addFloat($baseColumn, $rate ? "Základ $rate %" : 'Osvobozeno / bez DPH')
					->setHtmlAttribute('step', 'any')
					->setHtmlAttribute('data-rate', $rate);
				if ($vatColumn !== null) {
					$form->addFloat($vatColumn, "DPH $rate %")
						->setHtmlAttribute('step', 'any')
						->setHtmlAttribute('data-vat-for', $baseColumn);
				}
			}
		} else {
			$form->addFloat('total', 'Částka celkem')
				->setHtmlAttribute('step', 'any')
				->setRequired('Zadejte částku dokladu.');
		}

		$form->addUpload('upload', 'Doklad (PDF, sken nebo ISDOC)')
			->setHtmlAttribute('accept', implode(',', [...array_keys(ExpenseAttachments::AllowedTypes), '.isdoc']))
			->addRule($form::MaxFileSize, 'Soubor je větší než 10 MB.', ExpenseAttachments::MaxSize)
			->addRule($form::MimeType, 'Povolené jsou soubory PDF, obrázky (JPG, PNG, WebP, HEIC) a ISDOC.', array_keys(ExpenseAttachments::AllowedTypes));
		$form->addTextArea('note', 'Poznámka')
			->setHtmlAttribute('rows', 2)
			->addRule($form::MaxLength, null, 2000);

		$form->addSubmit('send', $this->expense ? 'Uložit doklad' : 'Přidat doklad');
		$form->onSuccess[] = $this->expenseFormSucceeded(...);
		return $form;
	}


	private function expenseFormSucceeded(Form $form): void
	{
		/** @var array<string, mixed> $values */
		$values = $form->getValues('array');
		$upload = $values['upload'] ?? null;
		unset($values['upload']);

		try {
			$this->expenseFacade->save(
				$this->getCompanyId(),
				$this->expense ? (int) $this->expense['id'] : null,
				$values,
				$upload instanceof FileUpload ? $upload : null,
			);
		} catch (ExpenseException $e) {
			$form->addError($e->getMessage());
			return;
		}

		$this->flashMessage($this->expense ? 'Doklad byl uložen.' : 'Doklad byl přidán.', 'success');
		$orderId = $values['order_id'] ?? null;
		if (!$this->expense && is_int($orderId) && $this->getParameter('orderId') !== null) {
			$this->redirect('Order:detail', $orderId);
		}
		$this->redirect('default', ['q' => null, 'filter' => null, 'category' => null]);
	}


	/** @param \Closure(): void $action */
	private function change(int $id, \Closure $action, string $message): void
	{
		try {
			$action();
			$this->flashMessage($message, 'success');
		} catch (ExpenseException $e) {
			$this->flashMessage($e->getMessage(), 'error');
		}
		$this->redirect('edit', $id);
	}


	private function loadExpense(int $id): ActiveRow
	{
		return $this->expenseFacade->get($this->getCompanyId(), $id)
			?? $this->error('Doklad nebyl nalezen.');
	}
}
