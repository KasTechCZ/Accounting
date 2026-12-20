<?php declare(strict_types=1);

namespace App\Presentation\Home;

use App\Model\Invoice\InvoiceFacade;
use App\Presentation\Accessory\CompanyScopedPresenter;


/**
 * Dashboard of the current company.
 */
final class HomePresenter extends CompanyScopedPresenter
{
	public function __construct(
		private readonly InvoiceFacade $invoiceFacade,
	) {
		parent::__construct();
	}


	public function renderDefault(): void
	{
		$this->template->stats = $this->invoiceFacade->getStats($this->getCompanyId());
		$this->template->latestInvoices = $this->invoiceFacade->findByCompany($this->getCompanyId())->limit(5);
	}
}
