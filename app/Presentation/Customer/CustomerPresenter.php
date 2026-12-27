<?php declare(strict_types=1);

namespace App\Presentation\Customer;

use App\Model\Customer\CustomerFacade;
use App\Model\Customer\DuplicateCustomerException;
use App\Presentation\Accessory\CompanyScopedPresenter;
use App\Presentation\Accessory\SubjectFormFields;
use Nette\Application\Attributes\Persistent;
use Nette\Application\UI\Form;
use Nette\Database\Table\ActiveRow;


/**
 * Customers of the current company.
 */
final class CustomerPresenter extends CompanyScopedPresenter
{
	#[Persistent]
	public string $q = '';

	#[Persistent]
	public bool $archived = false;

	private ?ActiveRow $customer = null;


	public function __construct(
		private readonly CustomerFacade $customerFacade,
	) {
		parent::__construct();
	}


	public function renderDefault(): void
	{
		$this->template->customers = $this->customerFacade->findByCompany($this->getCompanyId(), $this->q, $this->archived);
		$this->template->countries = SubjectFormFields::Countries;
		$this->template->q = $this->q;
		$this->template->archived = $this->archived;
	}


	public function actionEdit(int $id): void
	{
		$this->customer = $this->loadCustomer($id);
		$this->getComponent('customerForm')->setDefaults($this->customer->toArray());
	}


	public function renderEdit(): void
	{
		$this->template->customer = $this->customer;
		$this->showHistory('customer', (int) $this->customer?->offsetGet('id'), $this->getCompanyId());
	}


	public function handleArchive(int $id, bool $archive = true): void
	{
		$customer = $this->loadCustomer($id);
		$this->customerFacade->setArchived($this->getCompanyId(), (int) $customer['id'], $archive);
		$this->flashMessage(
			sprintf($archive ? 'Zákazník „%s“ byl archivován.' : 'Zákazník „%s“ byl obnoven.', $customer['name']),
			'success',
		);
		$this->redirect('default', ['archived' => false]);
	}


	protected function createComponentSearchForm(): Form
	{
		$form = new Form;
		$form->setMethod('GET');
		$form->addText('q', 'Hledat')
			->setHtmlAttribute('placeholder', 'Název, IČO, DIČ, e-mail, obec')
			->setHtmlType('search')
			->setDefaultValue($this->q);
		$form->addSubmit('send', 'Hledat');
		$form->onSuccess[] = function (Form $form, \stdClass $data): void {
			$this->redirect('default', ['q' => trim((string) $data->q)]);
		};
		return $form;
	}


	protected function createComponentCustomerForm(): Form
	{
		$form = new Form;
		$form->setHtmlAttribute('data-ares-url', $this->link(':Ares:'));

		$form->addGroup('Fakturační údaje');
		SubjectFormFields::addName($form, 'Název / jméno');
		SubjectFormFields::addIdentification($form);
		SubjectFormFields::addAddress($form);

		$form->addGroup('Kontakt');
		$form->addText('contact_person', 'Kontaktní osoba')
			->addRule($form::MaxLength, null, 255);
		SubjectFormFields::addEmailAndPhone($form);
		$form['email']->setOption('description', 'Na tento e-mail se budou posílat faktury.');

		$form->addGroup('Fakturace');
		$form->addInteger('due_days', 'Výchozí splatnost (dní)')
			->setHtmlAttribute('placeholder', 'dle nastavení společnosti')
			->addCondition($form::Filled)
				->addRule($form::Range, 'Splatnost musí být 0–365 dní.', [0, 365]);
		$form->addTextArea('note', 'Poznámka')
			->setHtmlAttribute('rows', 3)
			->addRule($form::MaxLength, null, 5000);

		$form->addGroup('Dodací adresa (pokud se liší od fakturační)');
		$form->addText('delivery_name', 'Příjemce')
			->addRule($form::MaxLength, null, 255);
		SubjectFormFields::addAddress($form, 'delivery_', required: false);

		$form->setCurrentGroup(null);
		$form->addSubmit('send', 'Uložit');

		$form->onSuccess[] = $this->customerFormSucceeded(...);
		return $form;
	}


	/**
	 * @param array<string, mixed> $data
	 */
	private function customerFormSucceeded(Form $form, array $data): void
	{
		try {
			if ($this->customer) {
				$this->customerFacade->update($this->getCompanyId(), (int) $this->customer['id'], $data);
				$this->flashMessage('Zákazník byl uložen.', 'success');
			} else {
				$this->customerFacade->create($this->getCompanyId(), $data);
				$this->flashMessage('Zákazník byl vytvořen.', 'success');
			}
		} catch (DuplicateCustomerException) {
			$form['ico']->addError('Zákazník s tímto IČO už existuje.');
			return;
		}

		$this->redirect('default');
	}


	private function loadCustomer(int $id): ActiveRow
	{
		return $this->customerFacade->get($this->getCompanyId(), $id)
			?? $this->error('Zákazník nebyl nalezen.');
	}
}
