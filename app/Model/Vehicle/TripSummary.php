<?php declare(strict_types=1);

namespace App\Model\Vehicle;


/**
 * Kilometres of one vehicle in a year and, for a private vehicle, the reimbursement for business trips.
 */
final class TripSummary
{
	public int $tripCount = 0;
	public int $businessKm = 0;
	public int $privateKm = 0;


	public function __construct(
		public readonly int $vehicleId,
		public readonly string $label,
		public readonly bool $privateVehicle,
		public readonly ?float $consumption,
		public readonly ?float $ratePerKm,
		public readonly ?float $fuelPrice,
	) {
	}


	public function totalKm(): int
	{
		return $this->businessKm + $this->privateKm;
	}


	/** Share of business km in percent (for proportional cost/VAT deduction of a business vehicle). */
	public function businessShare(): float
	{
		return $this->totalKm() ? round($this->businessKm / $this->totalKm() * 100, 2) : 0.0;
	}


	/** Základní náhrada: business km × rate. */
	public function basicCompensation(): ?float
	{
		return $this->ratePerKm === null ? null : round($this->businessKm * $this->ratePerKm, 2);
	}


	/** Náhrada za PHM: business km × consumption / 100 × price. */
	public function fuelCompensation(): ?float
	{
		return $this->consumption === null || $this->fuelPrice === null
			? null
			: round($this->businessKm * $this->consumption / 100 * $this->fuelPrice, 2);
	}


	/** Total reimbursement, null when a rate, consumption or fuel price is missing. */
	public function compensation(): ?float
	{
		$basic = $this->basicCompensation();
		$fuel = $this->fuelCompensation();
		return $basic === null || $fuel === null ? null : round($basic + $fuel, 2);
	}
}
