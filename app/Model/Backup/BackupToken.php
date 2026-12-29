<?php declare(strict_types=1);

namespace App\Model\Backup;


/**
 * Secret for calling /backup.php over HTTP; shorter than 32 chars = disabled.
 */
final class BackupToken
{
	private const MinLength = 32;


	public function __construct(
		private readonly string $token,
	) {
	}


	public function isEnabled(): bool
	{
		return strlen($this->token) >= self::MinLength;
	}


	public function verify(string $given): bool
	{
		return $this->isEnabled() && hash_equals($this->token, $given);
	}
}
