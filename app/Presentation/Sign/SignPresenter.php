<?php declare(strict_types=1);

namespace App\Presentation\Sign;

use App\Model\DuplicateEmailException;
use App\Model\UserFacade;
use Nette;
use Nette\Application\Attributes\Persistent;
use Nette\Application\UI\Form;


final class SignPresenter extends Nette\Application\UI\Presenter
{
	#[Persistent]
	public string $backlink = '';


	public function __construct(
		private readonly bool $registrationEnabled,
		private readonly UserFacade $userFacade,
	) {
		parent::__construct();
	}


	public function actionIn(): void
	{
		if ($this->getUser()->isLoggedIn()) {
			$this->redirect('Home:');
		}
	}


	public function actionUp(): void
	{
		if (!$this->registrationEnabled) {
			$this->flashMessage('Registrace je momentálně vypnutá.', 'info');
			$this->redirect('in');
		}
		if ($this->getUser()->isLoggedIn()) {
			$this->redirect('Home:');
		}
	}


	public function actionOut(): void
	{
		$this->getUser()->logout(true);
		$this->flashMessage('Byli jste odhlášeni.', 'success');
		$this->redirect('in');
	}


	public function beforeRender(): void
	{
		$this->template->registrationEnabled = $this->registrationEnabled;
	}


	protected function createComponentSignInForm(): Form
	{
		$form = new Form;
		$form->addEmail('email', 'E-mail')
			->setRequired('Zadejte e-mail.')
			->setHtmlAttribute('autocomplete', 'username');

		$form->addPassword('password', 'Heslo')
			->setRequired('Zadejte heslo.')
			->setHtmlAttribute('autocomplete', 'current-password');

		$form->addCheckbox('remember', 'Zůstat přihlášen');

		$form->addSubmit('send', 'Přihlásit se');

		$form->onSuccess[] = function (Form $form, \stdClass $data): void {
			try {
				$this->getUser()->setExpiration($data->remember ? '14 days' : '30 minutes');
				$this->getUser()->login($data->email, $data->password);
			} catch (Nette\Security\AuthenticationException $e) {
				$form->addError($e->getMessage());
				return;
			}

			$this->restoreRequest($this->backlink);
			$this->redirect('Home:');
		};

		return $form;
	}


	protected function createComponentSignUpForm(): Form
	{
		$form = new Form;
		$form->addText('name', 'Jméno a příjmení')
			->setRequired('Zadejte jméno.')
			->addRule($form::MaxLength, null, 255)
			->setHtmlAttribute('autocomplete', 'name');

		$form->addEmail('email', 'E-mail')
			->setRequired('Zadejte e-mail.')
			->addRule($form::MaxLength, null, 255)
			->setHtmlAttribute('autocomplete', 'email');

		$form->addPassword('password', 'Heslo')
			->setRequired('Zadejte heslo.')
			->addRule($form::MinLength, 'Heslo musí mít alespoň %d znaků.', UserFacade::PasswordMinLength)
			->setOption('description', sprintf('Alespoň %d znaků.', UserFacade::PasswordMinLength))
			->setHtmlAttribute('autocomplete', 'new-password');

		$form->addPassword('passwordVerify', 'Heslo znovu')
			->setRequired('Zadejte heslo znovu.')
			->addRule($form::Equal, 'Hesla se neshodují.', $form['password'])
			->setOmitted()
			->setHtmlAttribute('autocomplete', 'new-password');

		$form->addSubmit('send', 'Zaregistrovat se');

		$form->onSuccess[] = function (Form $form, \stdClass $data): void {
			if (!$this->registrationEnabled) {
				$this->error('Registration is disabled.', 403);
			}

			try {
				$this->userFacade->add($data->email, $data->name, $data->password);
			} catch (DuplicateEmailException) {
				$form['email']->addError('Účet s tímto e-mailem už existuje.');
				return;
			}

			$this->getUser()->login($data->email, $data->password);
			$this->flashMessage('Registrace proběhla úspěšně. Vítejte!', 'success');
			$this->redirect('Home:');
		};

		return $form;
	}
}
