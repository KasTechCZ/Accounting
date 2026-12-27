<?php declare(strict_types=1);

namespace App\Model\Vehicle;

use App\Model\Audit\AuditLog;
use Nette;
use Nette\Database\Table\ActiveRow;
use Nette\Database\Table\Selection;


/**
 * Vehicles of a company and their yearly reimbursement rates.
 */
final class VehicleFacade
{
	public const OwnershipBusiness = 'business';
	public const OwnershipPrivate = 'private';

	public const Ownerships = [
		self::OwnershipBusiness => 'Obchodní majetek (služební)',
		self::OwnershipPrivate => 'Soukromé, používané pro podnikání',
	];

	public const Fuels = [
		'petrol' => 'Benzin',
		'diesel' => 'Nafta',
		'lpg' => 'LPG',
		'cng' => 'CNG',
		'electric' => 'Elektřina',
	];

	/** Základní náhrada za 1 km, osobní auto (vyhlášky MPSV); other years are entered by hand */
	public const DefaultRatePerKm = [
		2024 => 5.60,
		2025 => 5.80,
		2026 => 5.90,
	];

	/** Průměrná cena elektřiny Kč/kWh dle vyhlášky; fuel prices change during the year, so they are entered */
	public const DefaultElectricityPrice = [
		2026 => 7.20,
	];

	private const Columns = [
		'name', 'registration', 'vin', 'ownership', 'fuel', 'consumption',
		'odometer_initial', 'in_use_from', 'default_driver', 'note',
	];


	public function __construct(
		private readonly Nette\Database\Explorer $database,
		private readonly AuditLog $auditLog,
	) {
	}


	/** @return Selection<ActiveRow> */
	public function findByCompany(int $companyId, bool $archived = false): Selection
	{
		return $this->database->table('vehicles')
			->where('company_id', $companyId)
			->where($archived ? 'archived_at IS NOT NULL' : 'archived_at IS NULL')
			->order('name, registration');
	}


	/** @return array<int, string> id => "name (SPZ)"; archived only when it is $currentId */
	public function getOptions(int $companyId, ?int $currentId = null): array
	{
		$options = [];
		$rows = $this->database->table('vehicles')
			->where('company_id', $companyId)
			->where('archived_at IS NULL OR id = ?', $currentId ?? 0)
			->order('name, registration');
		foreach ($rows as $row) {
			$options[(int) $row['id']] = self::label($row);
		}
		return $options;
	}


	public function get(int $companyId, int $vehicleId): ?ActiveRow
	{
		return $this->database->table('vehicles')
			->where('company_id', $companyId)
			->where('id', $vehicleId)
			->fetch();
	}


	/** @param array<string, mixed> $data */
	public function create(int $companyId, array $data): int
	{
		try {
			$row = $this->database->table('vehicles')->insert(['company_id' => $companyId] + $this->normalize($data));
		} catch (Nette\Database\UniqueConstraintViolationException $e) {
			throw new VehicleException('Vozidlo s touto SPZ už existuje.', previous: $e);
		}
		$id = $row instanceof ActiveRow ? (int) $row['id'] : (int) $row;
		$this->log(null, $this->getOrFail($companyId, $id));
		return $id;
	}


	/** @param array<string, mixed> $data */
	public function update(int $companyId, int $vehicleId, array $data): void
	{
		$vehicle = $this->getOrFail($companyId, $vehicleId);
		$before = $vehicle->toArray();
		try {
			$vehicle->update($this->normalize($data));
		} catch (Nette\Database\UniqueConstraintViolationException $e) {
			throw new VehicleException('Vozidlo s touto SPZ už existuje.', previous: $e);
		}
		$this->log($before, $vehicle);
	}


	public function setArchived(int $companyId, int $vehicleId, bool $archived): void
	{
		$vehicle = $this->getOrFail($companyId, $vehicleId);
		$before = $vehicle->toArray();
		$vehicle->update(['archived_at' => $archived ? new \DateTimeImmutable : null]);
		$this->log($before, $vehicle);
	}


	/** @return array{rate_per_km: ?float, fuel_price: ?float, saved: bool} saved rates, else defaults */
	public function getRates(ActiveRow $vehicle, int $year): array
	{
		$row = $this->database->table('vehicle_rates')
			->where('vehicle_id', $vehicle['id'])
			->where('year', $year)
			->fetch();
		if ($row) {
			return [
				'rate_per_km' => (float) $row['rate_per_km'],
				'fuel_price' => $row['fuel_price'] === null ? null : (float) $row['fuel_price'],
				'saved' => true,
			];
		}
		return [
			'rate_per_km' => self::DefaultRatePerKm[$year] ?? null,
			'fuel_price' => $vehicle['fuel'] === 'electric' ? (self::DefaultElectricityPrice[$year] ?? null) : null,
			'saved' => false,
		];
	}


	/** @return Selection<ActiveRow> */
	public function findRates(int $vehicleId): Selection
	{
		return $this->database->table('vehicle_rates')->where('vehicle_id', $vehicleId)->order('year DESC');
	}


	public function saveRates(int $companyId, int $vehicleId, int $year, float $ratePerKm, ?float $fuelPrice): void
	{
		$vehicle = $this->getOrFail($companyId, $vehicleId);
		$current = $this->database->table('vehicle_rates')->where('vehicle_id', $vehicleId)->where('year', $year)->fetch();
		$this->database->query(
			'INSERT INTO vehicle_rates ? ON DUPLICATE KEY UPDATE rate_per_km = VALUES(rate_per_km), fuel_price = VALUES(fuel_price)',
			['vehicle_id' => $vehicleId, 'year' => $year, 'rate_per_km' => $ratePerKm, 'fuel_price' => $fuelPrice],
		);
		$this->auditLog->record(
			'vehicle_rates',
			$vehicleId,
			$companyId,
			$current ? array_diff_key($current->toArray(), ['vehicle_id' => 0]) : null,
			['year' => $year, 'rate_per_km' => $ratePerKm, 'fuel_price' => $fuelPrice],
			self::label($vehicle) . ", $year",
		);
	}


	public static function label(ActiveRow $vehicle): string
	{
		return $vehicle['name'] . ' (' . $vehicle['registration'] . ')';
	}


	/** @param array<string, mixed>|null $before */
	private function log(?array $before, ActiveRow $vehicle): void
	{
		$this->auditLog->record('vehicle', (int) $vehicle['id'], (int) $vehicle['company_id'], $before, $vehicle->toArray(), self::label($vehicle));
	}


	private function getOrFail(int $companyId, int $vehicleId): ActiveRow
	{
		return $this->get($companyId, $vehicleId)
			?? throw new Nette\InvalidStateException("Vehicle $vehicleId not found in company $companyId.");
	}


	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private function normalize(array $data): array
	{
		$data = array_intersect_key($data, array_flip(self::Columns));
		foreach ($data as $key => $value) {
			if (is_string($value)) {
				$value = trim($value);
				$data[$key] = $value === '' ? null : $value;
			}
		}
		if (isset($data['registration'])) {
			$data['registration'] = strtoupper(str_replace(' ', '', (string) $data['registration']));
		}
		if (isset($data['vin'])) {
			$data['vin'] = strtoupper((string) $data['vin']);
		}
		if (array_key_exists('ownership', $data) && !isset(self::Ownerships[(string) $data['ownership']])) {
			$data['ownership'] = self::OwnershipBusiness;
		}
		if (array_key_exists('fuel', $data) && !isset(self::Fuels[(string) $data['fuel']])) {
			$data['fuel'] = 'petrol';
		}
		if (array_key_exists('odometer_initial', $data)) {
			$data['odometer_initial'] = (int) $data['odometer_initial'];
		}
		return $data;
	}
}
