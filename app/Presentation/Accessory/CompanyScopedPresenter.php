<?php declare(strict_types=1);

namespace App\Presentation\Accessory;

use Nette\Database\Table\ActiveRow;


/**
 * Base for company-bound modules; filter all queries by getCompanyId().
 */
abstract class CompanyScopedPresenter extends SecuredPresenter
{
	protected ActiveRow $company;


	protected function startup(): void
	{
		parent::startup();

		$company = $this->currentCompany->get();
		if (!$company) {
			$this->flashMessage('Nejdříve vytvořte společnost.', 'info');
			$this->redirect(':Company:add');
		}

		$this->company = $company;
	}


	protected function beforeRender(): void
	{
		parent::beforeRender();
		$this->template->company = $this->company;
	}


	protected function getCompanyId(): int
	{
		return (int) $this->company['id'];
	}
}
