<?php declare(strict_types=1);

namespace App\Model\Tax;


/** VAT period: a month or a quarter of a year; key "2026-11" or "2026-Q4". */
final class TaxPeriod
{
	private const Months = [
		1 => 'leden', 'únor', 'březen', 'duben', 'květen', 'červen',
		'červenec', 'srpen', 'září', 'říjen', 'listopad', 'prosinec',
	];


	public function __construct(
		public readonly int $year,
		public readonly ?int $month = null,
		public readonly ?int $quarter = null,
	) {
		if (($month === null) === ($quarter === null)) {
			throw new \InvalidArgumentException('Exactly one of month / quarter must be set.');
		}
	}


	public static function fromKey(string $key): ?self
	{
		if (preg_match('~^(\d{4})-Q([1-4])$~', $key, $m)) {
			return new self((int) $m[1], quarter: (int) $m[2]);
		}
		if (preg_match('~^(\d{4})-(0[1-9]|1[0-2])$~', $key, $m)) {
			return new self((int) $m[1], month: (int) $m[2]);
		}
		return null;
	}


	/** @return list<self> periods of the year up to today */
	public static function ofYear(int $year, bool $quarterly): array
	{
		$today = new \DateTimeImmutable('today');
		$periods = [];
		foreach (range(1, $quarterly ? 4 : 12) as $i) {
			$period = $quarterly ? new self($year, quarter: $i) : new self($year, month: $i);
			if ($period->from() <= $today) {
				$periods[] = $period;
			}
		}
		return $periods;
	}


	public function key(): string
	{
		return $this->quarter ? "$this->year-Q$this->quarter" : sprintf('%d-%02d', $this->year, $this->month);
	}


	public function label(): string
	{
		return $this->quarter ? "$this->quarter. čtvrtletí $this->year" : self::Months[(int) $this->month] . " $this->year";
	}


	public function from(): \DateTimeImmutable
	{
		$month = $this->month ?? ((int) $this->quarter - 1) * 3 + 1;
		return new \DateTimeImmutable(sprintf('%d-%02d-01', $this->year, $month));
	}


	/** Exclusive end. */
	public function to(): \DateTimeImmutable
	{
		return $this->from()->modify($this->quarter ? '+3 months' : '+1 month');
	}


	/** @return list<self> months of a quarter (control statement of legal entities is monthly) */
	public function months(): array
	{
		if ($this->month) {
			return [$this];
		}
		$first = ((int) $this->quarter - 1) * 3 + 1;
		return array_map(fn(int $m): self => new self($this->year, month: $m), range($first, $first + 2));
	}
}
