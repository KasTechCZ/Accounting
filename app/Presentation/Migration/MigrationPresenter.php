<?php declare(strict_types=1);

namespace App\Presentation\Migration;

use App\Model\Database\Migrator;
use Nette;
use Nette\Application\Attributes\Requires;


/**
 * Runs migrations over HTTP (production has FTP only). Called by GitHub Actions after deploy:
 *
 *   curl --data '' -H "X-Migration-Token: <token>" https://example.com/migrate
 *
 * Disabled (404) unless parameter migration.token is set in config/local.neon.
 */
#[Requires(methods: 'POST')]
final class MigrationPresenter extends Nette\Application\UI\Presenter
{
	private const MinTokenLength = 32;


	public function __construct(
		private readonly string $token,
		private readonly Migrator $migrator,
	) {
		parent::__construct();
	}


	public function actionDefault(): void
	{
		if (strlen($this->token) < self::MinTokenLength) {
			$this->error();
		}

		$given = (string) $this->getHttpRequest()->getHeader('X-Migration-Token');
		if (!hash_equals($this->token, $given)) {
			$this->getHttpResponse()->setCode(Nette\Http\IResponse::S403_Forbidden);
			$this->sendJson(['ok' => false, 'error' => 'Invalid token.']);
		}

		try {
			$executed = $this->migrator->migrate();
		} catch (\Throwable $e) {
			\Tracy\Debugger::log($e, \Tracy\ILogger::EXCEPTION);
			$this->getHttpResponse()->setCode(Nette\Http\IResponse::S500_InternalServerError);
			$this->sendJson(['ok' => false, 'error' => $e->getMessage()]);
		}

		$this->sendJson(['ok' => true, 'executed' => $executed]);
	}
}
