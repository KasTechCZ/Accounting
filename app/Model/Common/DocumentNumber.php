<?php declare(strict_types=1);

namespace App\Model\Common;

use Nette;


/** Document numbers per company and year: {prefix}YYYYNNNN, e.g. 20260001 or OBJ20260001. */
final class DocumentNumber
{
	use Nette\StaticClass;

	/** $lock = SELECT … FOR UPDATE (call inside a transaction). */
	public static function next(
		Nette\Database\Explorer $database,
		string $table,
		int $companyId,
		\DateTimeInterface $date,
		string $prefix = '',
		bool $lock = false,
	): string
	{
		$base = $prefix . $date->format('Y');
		$last = $database->query(
			'SELECT number FROM ?name WHERE company_id = ? AND number LIKE ? ORDER BY LENGTH(number) DESC, number DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : ''),
			$table,
			$companyId,
			addcslashes($base, '%_\\') . '%',
		)->fetchField();

		$sequence = is_string($last) ? (int) substr($last, strlen($base)) + 1 : 1;
		return $base . str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
	}
}
