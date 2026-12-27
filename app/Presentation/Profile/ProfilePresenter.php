<?php declare(strict_types=1);

namespace App\Presentation\Profile;

use App\Model\Api\ApiTokenFacade;
use App\Model\Company\CompanyFacade;
use App\Model\DuplicateEmailException;
use App\Model\UserFacade;
use App\Presentation\Accessory\SecuredPresenter;
use Nette\Application\UI\Form;
use Nette\Security\AuthenticationException;


/**
 * The signed-in user's own profile: name, e-mail and password.
 */
final class ProfilePresenter extends SecuredPresenter
{
	public function __construct(
		private readonly UserFacade $userFacade,
		private readonly ApiTokenFacade $apiTokens,
	) {
		parent::__construct();
	}


	public function actionDefault(): void
	{
		$user = $this->userFacade->get($this->getUserId()) ?? $this->error();
		$this->getComponent('profileForm')->setDefaults(['name' => $user['name'], 'email' => $user['email']]);
	}


	public function renderDefault(): void
	{
		$userId = $this->getUserId();
		$this->template->history = $this->auditLog->findForAccount($userId)->limit(100);
		$this->template->profile = $this->userFacade->get($userId);
		$companies = [];
		foreach ($this->companyFacade->findByUser($userId) as $company) {
			$companies[] = ['company' => $company, 'role' => $this->companyFacade->getRole((int) $company['id'], $userId)];
		}
		$this->template->companies = $companies;
		$this->template->roles = CompanyFacade::Roles;

		$this->template->apiToken = $this->apiTokens->getForUser($userId);
		$this->template->scopes = ApiTokenFacade::Scopes;
		$this->template->mcpUrl = $this->link('//:Mcp:');
		// The plain token is shown only once, right after it was generated
		$section = $this->getSession('apiToken');
		$this->template->newToken = $section->get('token');
		$section->remove('token');
	}


	public function handleRevokeToken(): void
	{
		$this->apiTokens->revoke($this->getUserId());
		$this->flashMessage('Token byl zrušen, MCP klienti s ním už nebudou fungovat.', 'success');
		$this->redirect('this');
	}


	protected function createComponentApiTokenForm(): Form
	{
		$form = new Form;
		$form->addSelect('scope', 'Oprávnění', ApiTokenFacade::Scopes)
			->setDefaultValue($this->apiTokens->getForUser($this->getUserId())['scope'] ?? ApiTokenFacade::ScopeRead);
		$form->addSubmit('send', $this->apiTokens->getForUser($this->getUserId()) ? 'Vygenerovat nový token' : 'Vytvořit token');

		$form->onSuccess[] = function (Form $form, \stdClass $data): void {
			$token = $this->apiTokens->generate($this->getUserId(), (string) $data->scope);
			$section = $this->getSession('apiToken');
			$section->set('token', $token);
			$section->setExpiration('5 minutes');
			$this->flashMessage('Token byl vytvořen. Zkopírujte si ho – znovu ho už neuvidíte.', 'success');
			$this->redirect('this#mcp');
		};
		return $form;
	}


	protected function createComponentProfileForm(): Form
	{
		$form = new Form;
		$form->addText('name', 'Jméno')
			->setRequired('Zadejte jméno.')
			->setHtmlAttribute('autocomplete', 'name')
			->addRule($form::MaxLength, null, 255);
		$form->addEmail('email', 'E-mail (přihlašovací)')
			->setRequired('Zadejte e-mail.')
			->setHtmlAttribute('autocomplete', 'username');
		$form->addPassword('password', 'Současné heslo')
			->setHtmlAttribute('autocomplete', 'current-password')
			->setOption('description', 'Vyplňte jen při změně e-mailu.');
		$form->addSubmit('send', 'Uložit profil');

		$form->onSuccess[] = function (Form $form, \stdClass $data): void {
			try {
				$this->userFacade->updateProfile($this->getUserId(), (string) $data->name, (string) $data->email, (string) $data->password);
			} catch (AuthenticationException) {
				$form['password']->addError('Pro změnu e-mailu zadejte správné současné heslo.');
				return;
			} catch (DuplicateEmailException) {
				$form['email']->addError('Tento e-mail už používá jiný účet.');
				return;
			}
			$this->refreshIdentity();
			$this->flashMessage('Profil byl uložen.', 'success');
			$this->redirect('this');
		};
		return $form;
	}


	protected function createComponentPasswordForm(): Form
	{
		$form = new Form;
		$form->addPassword('current', 'Současné heslo')
			->setRequired('Zadejte současné heslo.')
			->setHtmlAttribute('autocomplete', 'current-password');
		$password = $form->addPassword('password', 'Nové heslo')
			->setRequired('Zadejte nové heslo.')
			->setHtmlAttribute('autocomplete', 'new-password')
			->addRule($form::MinLength, 'Heslo musí mít alespoň %d znaků.', UserFacade::PasswordMinLength);
		$form->addPassword('passwordVerify', 'Nové heslo znovu')
			->setRequired('Zadejte nové heslo ještě jednou.')
			->setHtmlAttribute('autocomplete', 'new-password')
			->addRule($form::Equal, 'Hesla se neshodují.', $password)
			->setOmitted();
		$form->addSubmit('send', 'Změnit heslo');

		$form->onSuccess[] = function (Form $form, \stdClass $data): void {
			try {
				$this->userFacade->changePassword($this->getUserId(), (string) $data->current, (string) $data->password);
			} catch (AuthenticationException $e) {
				$form['current']->addError($e->getMessage());
				return;
			}
			$this->refreshIdentity();
			$this->getSession()->regenerateId();
			$this->flashMessage('Heslo bylo změněno. Ostatní přihlášená zařízení byla odhlášena.', 'success');
			$this->redirect('this');
		};
		return $form;
	}


	/** Keeps this session valid after the password (auth token) changed. */
	private function refreshIdentity(): void
	{
		$this->getUser()->login($this->userFacade->getIdentity($this->getUserId()));
	}
}
