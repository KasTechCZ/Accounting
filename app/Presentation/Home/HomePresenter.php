<?php declare(strict_types=1);

namespace App\Presentation\Home;

use App\Presentation\Accessory\CompanyScopedPresenter;


/**
 * Dashboard of the current company.
 */
final class HomePresenter extends CompanyScopedPresenter
{
	public function renderDefault(): void
	{
		$this->template->company = $this->company;
	}
}
