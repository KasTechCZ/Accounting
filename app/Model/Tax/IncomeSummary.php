<?php declare(strict_types=1);

namespace App\Model\Tax;


/** Annual income tax basis (estimate) in CZK. */
final class IncomeSummary
{
	/** @param array<string, float> $expenses category label => amount */
	public function __construct(
		public readonly bool $person,
		public readonly ?int $flatPercent,
		public readonly float $revenue,
		public readonly int $revenueCount,
		public readonly float $unpaidRevenue,
		public readonly array $expenses,
		public readonly float $actualExpenses,
		public readonly float $claimedExpenses,
		public readonly float $base,
		public readonly int $roundedBase,
		public readonly int $rate,
		public readonly int $tax,
		public readonly int $credit,
	) {
	}


	public function taxAfterCredit(): int
	{
		return $this->tax - $this->credit;
	}
}
