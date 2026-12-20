<?php declare(strict_types=1);

namespace App\Presentation\Ares;

use App\Model\Common\AresClient;
use App\Model\Common\CzechIdentifiers;
use App\Presentation\Accessory\SecuredPresenter;


/**
 * GET ?ico=12345678 → JSON with company data from ARES (for customer / company forms).
 */
final class AresPresenter extends SecuredPresenter
{
	public function __construct(
		private readonly AresClient $ares,
	) {
		parent::__construct();
	}


	public function actionDefault(string $ico = ''): void
	{
		$ico = CzechIdentifiers::normalizeIco($ico);
		if (!CzechIdentifiers::isValidIco($ico)) {
			$this->sendJson(['error' => 'IČO není platné.']);
		}
		$company = $this->ares->find($ico);
		$this->sendJson($company ?? ['error' => 'Subjekt s tímto IČO jsem v ARES nenašel (nebo ARES neodpovídá).']);
	}
}
