<?php declare(strict_types=1);

namespace App\Model\Api;

use App\Model\Audit\AuditLog;
use Nette;
use Nette\Database\Table\ActiveRow;


/** One personal API token per user (MCP); the plain token is shown only once. */
final class ApiTokenFacade
{
	public const ScopeRead = 'read';
	public const ScopeWrite = 'write';

	public const Scopes = [
		self::ScopeRead => 'Jen čtení',
		self::ScopeWrite => 'Čtení i zápis',
	];

	private const Prefix = 'acc_';


	public function __construct(
		private readonly Nette\Database\Explorer $database,
		private readonly AuditLog $auditLog,
	) {
	}


	public function getForUser(int $userId): ?ActiveRow
	{
		return $this->database->table('api_tokens')->where('user_id', $userId)->fetch();
	}


	/** Creates or replaces the user's token; returns the plain token. */
	public function generate(int $userId, string $scope): string
	{
		$scope = isset(self::Scopes[$scope]) ? $scope : self::ScopeRead;
		$token = self::Prefix . bin2hex(random_bytes(24));
		$values = [
			'token_hash' => self::hash($token),
			'token_hint' => substr($token, 0, 10),
			'scope' => $scope,
			'created_at' => new \DateTimeImmutable,
			'last_used_at' => null,
		];

		$before = $this->state($userId);
		$this->database->transaction(function () use ($userId, $values): void {
			$this->database->table('api_tokens')->where('user_id', $userId)->delete();
			$this->database->table('api_tokens')->insert($values + ['user_id' => $userId]);
		});
		$this->auditLog->record('api_token', $userId, null, $before, $this->state($userId), 'MCP token');
		return $token;
	}


	public function revoke(int $userId): void
	{
		$before = $this->state($userId);
		$this->database->table('api_tokens')->where('user_id', $userId)->delete();
		if ($before !== null) {
			$this->auditLog->record('api_token', $userId, null, $before, null, 'MCP token');
		}
	}


	/** @return array<string, mixed>|null logged token data (never the hash) */
	private function state(int $userId): ?array
	{
		$row = $this->getForUser($userId);
		return $row ? ['token_hint' => $row['token_hint'], 'scope' => $row['scope']] : null;
	}


	/** @return array{userId: int, scope: string}|null */
	public function authenticate(string $token): ?array
	{
		if (!str_starts_with($token, self::Prefix) || strlen($token) > 100) {
			return null;
		}
		$row = $this->database->table('api_tokens')->where('token_hash', self::hash($token))->fetch();
		if (!$row) {
			return null;
		}

		$lastUsed = $row['last_used_at'];
		if (!$lastUsed instanceof \DateTimeInterface || $lastUsed < new \DateTimeImmutable('-5 minutes')) {
			$row->update(['last_used_at' => new \DateTimeImmutable]);
		}
		return ['userId' => (int) $row['user_id'], 'scope' => (string) $row['scope']];
	}


	private static function hash(string $token): string
	{
		return hash('sha256', $token);
	}
}
