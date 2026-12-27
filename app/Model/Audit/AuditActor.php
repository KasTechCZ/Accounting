<?php declare(strict_types=1);

namespace App\Model\Audit;

use Nette;


/**
 * Who makes changes in this request: the signed-in user (web), the token's user (MCP), or nobody (system).
 */
final class AuditActor
{
	public const SourceWeb = 'web';
	public const SourceMcp = 'mcp';
	public const SourceSystem = 'system';

	private ?int $userId = null;
	private ?string $source = null;


	public function __construct(
		private readonly Nette\Security\UserStorage $userStorage, // not User: it would depend on UserFacade (cycle)
	) {
	}


	/** Used by the MCP endpoint, where there is no session login. */
	public function set(int $userId, string $source): void
	{
		$this->userId = $userId;
		$this->source = $source;
	}


	public function getUserId(): ?int
	{
		if ($this->userId !== null) {
			return $this->userId;
		}
		[$loggedIn, $identity] = $this->userStorage->getState();
		$id = $loggedIn ? $identity?->getId() : null;
		return is_numeric($id) ? (int) $id : null;
	}


	public function getSource(): string
	{
		return $this->source ?? ($this->getUserId() !== null ? self::SourceWeb : self::SourceSystem);
	}
}
