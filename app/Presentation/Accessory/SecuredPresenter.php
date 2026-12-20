<?php declare(strict_types=1);

namespace App\Presentation\Accessory;

use App\Model\Company\CompanyFacade;
use App\Model\Company\CurrentCompany;
use Nette;


/**
 * Base for all presenters of the logged-in area.
 * Provides the company switcher in the header (signal "switchCompany").
 */
abstract class SecuredPresenter extends Nette\Application\UI\Presenter
{
	use RequireLoggedUser;

	protected CurrentCompany $currentCompany;
	protected CompanyFacade $companyFacade;


	public function injectCompanyContext(CurrentCompany $currentCompany, CompanyFacade $companyFacade): void
	{
		$this->currentCompany = $currentCompany;
		$this->companyFacade = $companyFacade;
	}


	public function handleSwitchCompany(int $companyId): void
	{
		if ($this->currentCompany->switch($companyId)) {
			$company = $this->currentCompany->get();
			$this->flashMessage(sprintf('Přepnuto na společnost „%s“', $company['name'] ?? ''), 'info');
		} else {
			$this->flashMessage('Ke zvolené společnosti nemáte přístup.', 'error');
		}

		// Company-scoped pages show records of the previous company, so go to the module's start page
		$this->redirect($this instanceof CompanyScopedPresenter ? 'default' : 'this');
	}


	protected function beforeRender(): void
	{
		parent::beforeRender();
		$this->template->currentCompany = $this->currentCompany->get();
		$this->template->userCompanies = $this->companyFacade->findByUser($this->getUserId());
	}


	protected function getUserId(): int
	{
		$id = $this->getUser()->getId();
		return is_numeric($id) ? (int) $id : $this->error('Not logged in', 403);
	}
}
