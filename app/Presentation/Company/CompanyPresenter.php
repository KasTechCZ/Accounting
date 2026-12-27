<?php declare(strict_types=1);

namespace App\Presentation\Company;

use App\Model\Company\CompanyFacade;
use App\Model\Company\CompanyMemberException;
use App\Presentation\Accessory\SecuredPresenter;
use App\Presentation\Accessory\SubjectFormFields;
use Nette\Application\UI\Form;
use Nette\Database\Table\ActiveRow;


/**
 * Management of the user's companies. Not company-scoped: it works across all of them.
 */
final class CompanyPresenter extends SecuredPresenter
{
	private ?ActiveRow $company = null;


	public function renderDefault(): void
	{
		$this->template->companies = $this->companyFacade->findByUser($this->getUserId());
		$this->template->countries = SubjectFormFields::Countries;
	}


	public function actionEdit(int $id): void
	{
		$this->company = $this->companyFacade->getForUser($id, $this->getUserId())
			?? $this->error('Společnost nebyla nalezena.');

		$this->getComponent('companyForm')->setDefaults($this->company->toArray());
	}


	public function renderEdit(): void
	{
		$companyId = $this->getCompanyId();
		$this->template->company = $this->company;
		$this->template->history = $this->auditLog->findByCompany((int) $this->company?->offsetGet('id'))
			->where('entity', ['company', 'member'])
			->limit(100);
		$this->template->members = $this->companyFacade->findMembers($companyId);
		$this->template->roles = CompanyFacade::Roles;
		$this->template->isOwner = $this->companyFacade->getRole($companyId, $this->getUserId()) === CompanyFacade::RoleOwner;
		$this->template->userId = $this->getUserId();
	}


	public function handleSetRole(int $userId, string $role): void
	{
		$this->changeMembers(
			fn() => $this->companyFacade->setMemberRole($this->getCompanyId(), $this->getUserId(), $userId, $role),
			'Role uživatele byla změněna.',
		);
	}


	public function handleRemoveMember(int $userId): void
	{
		$leaving = $userId === $this->getUserId();
		$this->changeMembers(
			fn() => $this->companyFacade->removeMember($this->getCompanyId(), $this->getUserId(), $userId),
			$leaving ? 'Odešli jste ze společnosti.' : 'Uživatel byl ze společnosti odebrán.',
			$leaving,
		);
	}


	protected function createComponentMemberForm(): Form
	{
		$form = new Form;
		$form->addEmail('email', 'E-mail uživatele')
			->setRequired('Zadejte e-mail uživatele.')
			->setHtmlAttribute('placeholder', 'kolega@firma.cz');
		$form->addSelect('role', 'Role', CompanyFacade::Roles)
			->setDefaultValue(CompanyFacade::RoleMember);
		$form->addSubmit('send', 'Přidat uživatele');

		$form->onSuccess[] = function (Form $form, \stdClass $data): void {
			try {
				$this->companyFacade->addMember($this->getCompanyId(), $this->getUserId(), (string) $data->email, (string) $data->role);
			} catch (CompanyMemberException $e) {
				$form['email']->addError($e->getMessage());
				return;
			}
			$this->flashMessage('Uživatel byl přidán ke společnosti.', 'success');
			$this->redirect('this');
		};
		return $form;
	}


	protected function createComponentCompanyForm(): Form
	{
		$form = new Form;
		$form->setHtmlAttribute('data-ares-url', $this->link(':Ares:'));

		$form->addGroup('Základní údaje');
		SubjectFormFields::addName($form);
		SubjectFormFields::addIdentification($form);
		$form->addText('registry_record', 'Spisová značka')
			->setHtmlAttribute('placeholder', 'C 12345 vedená u Městského soudu v Praze')
			->addRule($form::MaxLength, null, 255);

		$form->addGroup('Sídlo');
		SubjectFormFields::addAddress($form);

		$form->addGroup('Kontakt');
		SubjectFormFields::addEmailAndPhone($form);
		SubjectFormFields::addWeb($form);

		$form->addGroup('Bankovní spojení');
		SubjectFormFields::addBankAccount($form);

		$form->addGroup('Fakturace');
		$form->addInteger('invoice_due_days', 'Výchozí splatnost faktur (dní)')
			->setDefaultValue(14)
			->setRequired('Zadejte výchozí splatnost.')
			->addRule($form::Range, 'Splatnost musí být 0–365 dní.', [0, 365]);

		$form->addGroup('Daně');
		$form->addSelect('legal_form', 'Typ subjektu', CompanyFacade::LegalForms)
			->setDefaultValue('company');
		$form->addSelect('flat_expenses', 'Výdaje (OSVČ)', CompanyFacade::FlatExpenses)
			->setPrompt('Skutečné výdaje (daňová evidence)')
			->setOption('description', 'Jen u fyzické osoby.');
		$form->addSelect('vat_period', 'Zdaňovací období DPH', CompanyFacade::VatPeriods)
			->setDefaultValue('month')
			->setOption('description', 'Jen u plátce DPH. Právnické osoby podávají kontrolní hlášení vždy měsíčně.');
		$form->addInteger('tax_office', 'Kód finančního úřadu')
			->setOption('description', 'c_ufo – číselník je v EPO (Daňová přiznání → Finanční úřad)')
			->addCondition($form::Filled)
				->addRule($form::Range, 'Neplatný kód.', [1, 999]);
		$form->addInteger('tax_workplace', 'Kód územního pracoviště')
			->setOption('description', 'c_pracufo – číselník je v EPO u zvoleného FÚ')
			->addCondition($form::Filled)
				->addRule($form::Range, 'Neplatný kód.', [1, 9999]);
		$form->addText('nace', 'Hlavní činnost CZ-NACE')
			->setHtmlAttribute('placeholder', 'např. 620000')
			->addCondition($form::Filled)
				->addRule($form::Pattern, 'Zadejte kód CZ-NACE (2–6 číslic).', '\d{2,6}');

		$form->setCurrentGroup(null);
		$form->addSubmit('send', 'Uložit');

		$form->onSuccess[] = $this->companyFormSucceeded(...);
		return $form;
	}


	/** @param \Closure(): void $action */
	private function changeMembers(\Closure $action, string $message, bool $leaving = false): void
	{
		try {
			$action();
			$this->flashMessage($message, 'success');
		} catch (CompanyMemberException $e) {
			$this->flashMessage($e->getMessage(), 'error');
			$leaving = false;
		}
		$leaving ? $this->redirect('default') : $this->redirect('this');
	}


	private function getCompanyId(): int
	{
		return $this->company ? (int) $this->company['id'] : $this->error();
	}


	/**
	 * @param array<string, mixed> $data
	 */
	private function companyFormSucceeded(Form $form, array $data): void
	{
		if ($this->company) {
			$this->companyFacade->update((int) $this->company['id'], $this->getUserId(), $data);
			$this->flashMessage('Společnost byla uložena.', 'success');
		} else {
			$companyId = $this->companyFacade->create($this->getUserId(), $data);
			$this->currentCompany->switch($companyId);
			$this->flashMessage('Společnost byla vytvořena a nastavena jako aktuální.', 'success');
		}

		$this->redirect('default');
	}
}
