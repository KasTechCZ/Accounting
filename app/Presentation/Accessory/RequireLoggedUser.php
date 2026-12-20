<?php declare(strict_types=1);

namespace App\Presentation\Accessory;


/**
 * Redirects anonymous visitors to the sign-in page (and back after sign-in).
 * @mixin \Nette\Application\UI\Presenter
 */
trait RequireLoggedUser
{
	public function injectRequireLoggedUser(): void
	{
		$this->onStartup[] = function (): void {
			$user = $this->getUser();
			if (!$user->isLoggedIn()) {
				if ($user->getLogoutReason() === \Nette\Security\User::LogoutInactivity) {
					$this->flashMessage('Byli jste odhlášeni z důvodu neaktivity. Přihlaste se prosím znovu.', 'info');
				}
				$this->redirect(':Sign:in', ['backlink' => $this->storeRequest()]);
			}
		};
	}
}
