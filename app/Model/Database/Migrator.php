<?php declare(strict_types=1);

namespace App\Model\Database;

use Nette;
use Nette\Database\Connection;


/**
 * Runs SQL migrations from database/migrations/*.sql in filename order.
 * Executed files are recorded in table `migrations` (with checksum). A database lock prevents parallel runs.
 *
 * Rules: never edit a migration that has already run anywhere; add a new file instead.
 */
final class Migrator
{
	private const Table = 'migrations';
	private const LockName = 'app_migrations';


	public function __construct(
		private readonly string $migrationsDir,
		private readonly Nette\Database\Explorer $database,
	) {
	}


	/**
	 * @return list<array{file: string, status: 'executed'|'pending'|'changed', executedAt: ?string}>
	 */
	public function getStatus(): array
	{
		$this->ensureTable();
		$executed = $this->getExecuted();
		$result = [];

		foreach ($this->getFiles() as $file => $path) {
			$row = $executed[$file] ?? null;
			$result[] = [
				'file' => $file,
				'status' => $row === null
					? 'pending'
					: ($row['checksum'] === self::checksum($path) ? 'executed' : 'changed'),
				'executedAt' => $row['executed_at'] ?? null,
			];
		}

		return $result;
	}


	/**
	 * Executes all pending migrations.
	 * @param ?callable(string): void $onExecute called with the file name before it runs
	 * @return list<string> executed files
	 * @throws MigrationException
	 */
	public function migrate(?callable $onExecute = null): array
	{
		$this->ensureTable();
		$connection = $this->getConnection();

		if ((int) $connection->fetchField('SELECT GET_LOCK(?, 30)', self::LockName) !== 1) {
			throw new MigrationException('Could not acquire migration lock (another migration is running?).');
		}

		try {
			$executed = $this->getExecuted();
			$done = [];

			foreach ($this->getFiles() as $file => $path) {
				if (isset($executed[$file])) {
					continue;
				}

				$onExecute && $onExecute($file);
				try {
					Nette\Database\Helpers::loadFromFile($connection, $path);
				} catch (\Throwable $e) {
					throw new MigrationException("Migration $file failed: {$e->getMessage()}", previous: $e);
				}

				$connection->query('INSERT INTO ?name', self::Table, [
					'file' => $file,
					'checksum' => self::checksum($path),
				]);
				$done[] = $file;
			}

			return $done;
		} finally {
			$connection->query('SELECT RELEASE_LOCK(?)', self::LockName);
		}
	}


	private function ensureTable(): void
	{
		$this->getConnection()->query('
			CREATE TABLE IF NOT EXISTS ?name (
				`file` VARCHAR(255) NOT NULL,
				`checksum` CHAR(64) NOT NULL,
				`executed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY (`file`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci
		', self::Table);
	}


	/** @return array<string, array{checksum: string, executed_at: string}> */
	private function getExecuted(): array
	{
		$result = [];
		foreach ($this->getConnection()->query('SELECT * FROM ?name', self::Table) as $row) {
			$executedAt = $row['executed_at'];
			$result[(string) $row['file']] = [
				'checksum' => (string) $row['checksum'],
				'executed_at' => $executedAt instanceof \DateTimeInterface ? $executedAt->format('Y-m-d H:i:s') : (string) $executedAt,
			];
		}
		return $result;
	}


	/** @return array<string, string> file name => path, sorted */
	private function getFiles(): array
	{
		$files = [];
		foreach (glob($this->migrationsDir . '/*.sql') ?: [] as $path) {
			$files[basename($path)] = $path;
		}
		ksort($files, SORT_NATURAL);
		return $files;
	}


	private function getConnection(): Connection
	{
		return $this->database->getConnection();
	}


	private static function checksum(string $path): string
	{
		// Normalize line endings so a checkout on Windows does not look like a change
		return hash('sha256', str_replace("\r\n", "\n", Nette\Utils\FileSystem::read($path)));
	}
}
