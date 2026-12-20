<?php declare(strict_types=1);

namespace App\Presentation\Company;

use App\Model\Company\CzechIdentifiers;
use App\Presentation\Accessory\SecuredPresenter;
use Nette\Application\UI\Form;
use Nette\Database\Table\ActiveRow;
use Nette\Forms\Controls\BaseControl;


/**
 * Management of the user's companies. Not company-scoped: it works across all of them.
 */
final class CompanyPresenter extends SecuredPresenter
{
	public const Countries = [
		'CZ' => 'Česko',
		'SK' => 'Slovensko',
		'AT' => 'Rakousko',
		'DE' => 'Německo',
		'PL' => 'Polsko',
	];

	private ?ActiveRow $company = null;


	public function renderDefault(): void
	{
		$this->template->companies = $this->companyFacade->findByUser($this->getUserId());
		$this->template->countries = self::Countries;
	}


	public function actionEdit(int $id): void
	{
		$this->company = $this->companyFacade->getForUser($id, $this->getUserId())
			?? $this->error('Společnost nebyla nalezena.');

		$this->getComponent('companyForm')->setDefaults($this->company->toArray());
	}


	public function renderEdit(): void
	{
		$this->template->company = $this->company;
	}


	protected function createComponentCompanyForm(): Form
	{
		$form = new Form;

		$form->addGroup('Základní údaje');
		$form->addText('name', 'Název / obchodní firma')
			->setRequired('Zadejte název společnosti.')
			->addRule($form::MaxLength, null, 255);

		$form->addText('ico', 'IČO')
			->setHtmlAttribute('inputmode', 'numeric')
			->setMaxLength(10)
			->addCondition($form::Filled)
				->addRule(
					fn(BaseControl $c): bool => CzechIdentifiers::isValidIco((string) $c->getValue()),
					'IČO není platné (8 číslic se správným kontrolním součtem).',
				);

		$vatPayer = $form->addCheckbox('vat_payer', 'Plátce DPH');

		$form->addText('dic', 'DIČ')
			->setHtmlAttribute('placeholder', 'CZ12345678')
			->setMaxLength(15)
			->addCondition($form::Filled)
				->addRule(
					fn(BaseControl $c): bool => CzechIdentifiers::isValidDic((string) $c->getValue()),
					'DIČ není platné (např. CZ12345678).',
				)
			->endCondition()
			->addConditionOn($vatPayer, $form::Equal, true)
				->setRequired('Plátce DPH musí mít vyplněné DIČ.');

		$form->addText('registry_record', 'Spisová značka')
			->setHtmlAttribute('placeholder', 'C 12345 vedená u Městského soudu v Praze')
			->addRule($form::MaxLength, null, 255);

		$form->addGroup('Sídlo');
		$form->addText('street', 'Ulice a číslo')
			->setRequired('Zadejte ulici a číslo.')
			->addRule($form::MaxLength, null, 255);

		$form->addText('city', 'Obec')
			->setRequired('Zadejte obec.')
			->addRule($form::MaxLength, null, 255);

		$country = $form->addSelect('country', 'Stát', self::Countries)
			->setDefaultValue('CZ');

		$form->addText('zip', 'PSČ')
			->setRequired('Zadejte PSČ.')
			->setMaxLength(10)
			->addConditionOn($country, $form::Equal, 'CZ')
				->addRule(
					fn(BaseControl $c): bool => CzechIdentifiers::isValidCzechZip((string) $c->getValue()),
					'PSČ musí mít 5 číslic (např. 110 00).',
				);

		$form->addGroup('Kontakt');
		$form->addEmail('email', 'E-mail')
			->addRule($form::MaxLength, null, 255);
		$form->addText('phone', 'Telefon')
			->setHtmlType('tel')
			->addRule($form::MaxLength, null, 50);
		$form->addText('web', 'Web')
			->setHtmlAttribute('placeholder', 'https://')
			->addCondition($form::Filled)
				->addRule($form::URL, 'Zadejte platnou adresu webu.');

		$form->addGroup('Bankovní spojení');
		$form->addText('bank_account', 'Číslo účtu')
			->setHtmlAttribute('placeholder', '123456-1234567890/0100')
			->addCondition($form::Filled)
				->addRule(
					fn(BaseControl $c): bool => CzechIdentifiers::isValidBankAccount((string) $c->getValue()),
					'Číslo účtu není platné (formát [předčíslí-]číslo/kód banky).',
				);
		$form->addText('iban', 'IBAN')
			->setMaxLength(42)
			->addCondition($form::Filled)
				->addRule(
					fn(BaseControl $c): bool => CzechIdentifiers::isValidIban((string) $c->getValue()),
					'IBAN není platný.',
				);
		$form->addText('swift', 'SWIFT / BIC')
			->setMaxLength(11)
			->addCondition($form::Filled)
				->addRule(
					fn(BaseControl $c): bool => CzechIdentifiers::isValidSwift((string) $c->getValue()),
					'SWIFT/BIC není platný.',
				);

		$form->setCurrentGroup(null);
		$form->addSubmit('send', 'Uložit');

		$form->onSuccess[] = $this->companyFormSucceeded(...);
		return $form;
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
