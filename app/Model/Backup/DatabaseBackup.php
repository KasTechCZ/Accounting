<?php declare(strict_types=1);

namespace App\Model\Backup;

use Nette;
use Nette\Database\Connection;


/**
 * Gzipped SQL dump of the whole database (consistent snapshot); old dumps are pruned.
 */
final class DatabaseBackup
{
	private const Prefix = 'db-';
	private const Suffix = '.sql.gz';
	private const RowsPerInsert = 200;


	public function __construct(
		private readonly string $dir,
		private readonly int $keepDays,
		private readonly Connection $connection,
	) {
	}


	/** @return list<string> backup files, oldest first */
	public function findAll(): array
	{
		$files = glob($this->dir . '/' . self::Prefix . '*' . self::Suffix) ?: [];
		sort($files);
		return $files;
	}


	public function findToday(): ?string
	{
		$today = array_filter($this->findAll(), fn(string $f): bool => str_starts_with(basename($f), self::Prefix . date('Y-m-d_')));
		return $today ? end($today) : null;
	}


	/** @throws BackupException */
	public function create(): string
	{
		Nette\Utils\FileSystem::createDir($this->dir);
		$lock = fopen($this->dir . '/.lock', 'c') ?: throw new BackupException('Cannot open the lock file.');
		if (!flock($lock, LOCK_EX | LOCK_NB)) {
			fclose($lock);
			throw new BackupException('Another backup is running.');
		}

		try {
			$path = $this->dir . '/' . self::Prefix . date('Y-m-d_His') . self::Suffix;
			$part = $path . '.part';
			$gz = gzopen($part, 'wb6') ?: throw new BackupException("Cannot write $part.");
			try {
				$this->dump(function (string $sql) use ($gz): void {
					if (gzwrite($gz, $sql) === false) {
						throw new BackupException('Writing the backup failed.');
					}
				});
			} catch (\Throwable $e) {
				gzclose($gz);
				@unlink($part);
				throw $e instanceof BackupException ? $e : new BackupException($e->getMessage(), previous: $e);
			}
			gzclose($gz);
			Nette\Utils\FileSystem::rename($part, $path);
			return $path;
		} finally {
			flock($lock, LOCK_UN);
			fclose($lock);
		}
	}


	/** @return list<string> deleted files */
	public function prune(): array
	{
		$deleted = [];
		$limit = time() - $this->keepDays * 86400;
		$files = $this->findAll();
		array_pop($files); // never delete the newest one
		foreach ($files as $file) {
			if ((int) filemtime($file) < $limit) {
				Nette\Utils\FileSystem::delete($file);
				$deleted[] = $file;
			}
		}
		return $deleted;
	}


	/** @param \Closure(string): void $write */
	private function dump(\Closure $write): void
	{
		$pdo = $this->connection->getPdo();
		$pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
		$pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
		try {
			$write('-- Database backup ' . date('Y-m-d H:i:s') . "\n"
				. "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET UNIQUE_CHECKS = 0;\n\n");
			$tables = self::query($pdo, "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(\PDO::FETCH_COLUMN);
			foreach ($tables as $table) {
				$this->dumpTable($pdo, (string) $table, $write);
			}
			$write("SET UNIQUE_CHECKS = 1;\nSET FOREIGN_KEY_CHECKS = 1;\n");
		} finally {
			$pdo->exec('COMMIT');
		}
	}


	/** @param \Closure(string): void $write */
	private function dumpTable(\PDO $pdo, string $table, \Closure $write): void
	{
		$name = '`' . str_replace('`', '``', $table) . '`';
		$create = self::query($pdo, "SHOW CREATE TABLE $name")->fetch(\PDO::FETCH_NUM);
		$write("DROP TABLE IF EXISTS $name;\n" . (is_array($create) ? $create[1] : '') . ";\n\n");

		$pdo->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, false); // large tables stream row by row
		try {
			$rows = [];
			foreach (self::query($pdo, "SELECT * FROM $name")->getIterator() as $row) {
				$rows[] = '(' . implode(',', array_map(fn(mixed $v): string => $this->literal($pdo, $v), (array) $row)) . ')';
				if (count($rows) === self::RowsPerInsert) {
					$write("INSERT INTO $name VALUES\n" . implode(",\n", $rows) . ";\n");
					$rows = [];
				}
			}
			if ($rows) {
				$write("INSERT INTO $name VALUES\n" . implode(",\n", $rows) . ";\n");
			}
			$write("\n");
		} finally {
			$pdo->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, true);
		}
	}


	private static function query(\PDO $pdo, string $sql): \PDOStatement
	{
		$statement = $pdo->query($sql, \PDO::FETCH_NUM) ?: throw new BackupException("Query failed: $sql");
		return $statement;
	}


	private function literal(\PDO $pdo, mixed $value): string
	{
		return match (true) {
			$value === null => 'NULL',
			is_int($value), is_float($value) => (string) $value,
			is_string($value) && !mb_check_encoding($value, 'UTF-8') => '0x' . bin2hex($value),
			default => $pdo->quote((string) $value),
		};
	}
}
