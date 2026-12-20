<?php declare(strict_types=1);

namespace App\Model\Tax;


/** One document in the control statement (KH A4 / B2); amounts in hundredths of CZK. */
final class ControlRow
{
	public function __construct(
		public readonly string $dic,
		public readonly string $number,
		public readonly \DateTimeInterface $date,
		public readonly int $base21,
		public readonly int $vat21,
		public readonly int $base12,
		public readonly int $vat12,
	) {
	}
}
