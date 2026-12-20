<?php declare(strict_types=1);

namespace App\Presentation\Accessory;

use App\Model\Common\CzechIdentifiers;
use Nette;
use Nette\Application\UI\Form;
use Nette\Forms\Controls\BaseControl;


/**
 * Form fields shared by business subjects (company, customer, …).
 */
final class SubjectFormFields
{
	use Nette\StaticClass;

	public const Countries = [
		'CZ' => 'Česko',
		'SK' => 'Slovensko',
		'AT' => 'Rakousko',
		'DE' => 'Německo',
		'PL' => 'Polsko',
		'HU' => 'Maďarsko',
	];


	public static function addName(Form $form, string $label = 'Název / obchodní firma'): void
	{
		$form->addText('name', $label)
			->setRequired('Zadejte název.')
			->addRule($form::MaxLength, null, 255);
	}


	/** IČO, plátce DPH, DIČ */
	public static function addIdentification(Form $form): void
	{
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
	}


	/** Optional address ($required = false) still needs city and ZIP once the street is filled. */
	public static function addAddress(Form $form, string $prefix = '', bool $required = true): void
	{
		$street = $form->addText($prefix . 'street', 'Ulice a číslo')
			->addRule($form::MaxLength, null, 255);
		$city = $form->addText($prefix . 'city', 'Obec')
			->addRule($form::MaxLength, null, 255);
		$country = $form->addSelect($prefix . 'country', 'Stát', self::Countries)
			->setDefaultValue('CZ');
		$zip = $form->addText($prefix . 'zip', 'PSČ')
			->setMaxLength(10);

		if ($required) {
			$street->setRequired('Zadejte ulici a číslo.');
			$city->setRequired('Zadejte obec.');
			$zip->setRequired('Zadejte PSČ.');
		} else {
			$city->addConditionOn($street, $form::Filled)->setRequired('Zadejte obec.');
			$zip->addConditionOn($street, $form::Filled)->setRequired('Zadejte PSČ.');
		}

		$zip->addCondition($form::Filled)
			->addConditionOn($country, $form::Equal, 'CZ')
				->addRule(
					fn(BaseControl $c): bool => CzechIdentifiers::isValidCzechZip((string) $c->getValue()),
					'PSČ musí mít 5 číslic (např. 110 00).',
				);
	}


	public static function addEmailAndPhone(Form $form): void
	{
		$form->addEmail('email', 'E-mail')
			->addRule($form::MaxLength, null, 255);
		$form->addText('phone', 'Telefon')
			->setHtmlType('tel')
			->addRule($form::MaxLength, null, 50);
	}


	public static function addWeb(Form $form): void
	{
		$form->addText('web', 'Web')
			->setHtmlAttribute('placeholder', 'https://')
			->addCondition($form::Filled)
				->addRule($form::URL, 'Zadejte platnou adresu webu.');
	}


	/** Číslo účtu, IBAN, SWIFT */
	public static function addBankAccount(Form $form): void
	{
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
	}
}
