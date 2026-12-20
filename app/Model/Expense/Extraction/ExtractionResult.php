<?php declare(strict_types=1);

namespace App\Model\Expense\Extraction;


/** Fields read from a tax document, keyed by expense form control names. */
final class ExtractionResult
{
	/**
	 * @param array<string, string|float> $fields
	 * @param list<string> $warnings
	 */
	public function __construct(
		public readonly ?string $source = null,
		public array $fields = [],
		public array $warnings = [],
	) {
	}
}
