<?php declare(strict_types=1);

namespace App\Model\Vehicle;

use App\Model\Audit\AuditLog;
use Nette;
use Nette\Database\Table\ActiveRow;
use Nette\Database\Table\Selection;


/**
 * Trip log (kniha jízd); every method takes the company ID, so data never leak between companies.
 */
final class TripFacade
{
	public const TypeBusiness = 'business';
	public const TypePrivate = 'private';

	public const Types = [
		self::TypeBusiness => 'Služební',
		self::TypePrivate => 'Soukromá',
	];

	private const Columns = ['vehicle_id', 'trip_date', 'driver', 'origin', 'destination', 'purpose', 'type', 'odometer_start', 'odometer_end', 'note'];


	public function __construct(
		private readonly Nette\Database\Explorer $database,
		private readonly VehicleFacade $vehicleFacade,
		private readonly AuditLog $auditLog,
	) {
	}


	/** @return Selection<ActiveRow> newest first */
	public function find(int $companyId, ?int $vehicleId = null, ?int $year = null, bool $chronological = false): Selection
	{
		$selection = $this->database->table('trips')
			->where('company_id', $companyId)
			->order($chronological ? 'vehicle_id, trip_date, odometer_start' : 'trip_date DESC, odometer_start DESC');
		if ($vehicleId !== null) {
			$selection->where('vehicle_id', $vehicleId);
		}
		if ($year !== null) {
			$selection->where('trip_date >= ? AND trip_date < ?', "$year-01-01", ($year + 1) . '-01-01');
		}
		return $selection;
	}


	/** @return list<int> years with trips, newest first */
	public function getYears(int $companyId): array
	{
		$years = $this->database->query(
			'SELECT DISTINCT YEAR(trip_date) AS y FROM trips WHERE company_id = ? ORDER BY y DESC',
			$companyId,
		)->fetchPairs(null, 'y');
		return array_values(array_map('intval', $years));
	}


	public function get(int $companyId, int $tripId): ?ActiveRow
	{
		return $this->database->table('trips')
			->where('company_id', $companyId)
			->where('id', $tripId)
			->fetch();
	}


	/** Odometer where the next trip of the vehicle starts: end of the furthest trip, or the initial state. */
	public function nextOdometer(ActiveRow $vehicle): int
	{
		$max = $this->database->table('trips')->where('vehicle_id', $vehicle['id'])->max('odometer_end');
		return max((int) $vehicle['odometer_initial'], (int) $max);
	}


	/**
	 * @param array<string, mixed> $data
	 * @throws VehicleException
	 */
	public function save(int $companyId, ?int $tripId, array $data): int
	{
		$data = array_intersect_key($data, array_flip(self::Columns));
		foreach (['driver', 'origin', 'destination', 'purpose', 'note'] as $key) {
			$value = trim((string) ($data[$key] ?? ''));
			$data[$key] = $value === '' ? null : $value;
		}

		$vehicle = $this->vehicleFacade->get($companyId, (int) ($data['vehicle_id'] ?? 0))
			?? throw new VehicleException('Vozidlo nebylo nalezeno.');
		$data['vehicle_id'] = (int) $vehicle['id'];
		$data['type'] = isset(self::Types[(string) ($data['type'] ?? '')]) ? $data['type'] : self::TypeBusiness;
		$data['odometer_start'] = (int) ($data['odometer_start'] ?? 0);
		$data['odometer_end'] = (int) ($data['odometer_end'] ?? 0);

		if (!($data['trip_date'] ?? null) instanceof \DateTimeInterface) {
			throw new VehicleException('Vyplňte datum jízdy.');
		}
		if ($data['driver'] === null || $data['origin'] === null || $data['destination'] === null) {
			throw new VehicleException('Vyplňte řidiče, odkud a kam.');
		}
		if ($data['type'] === self::TypeBusiness && $data['purpose'] === null) {
			throw new VehicleException('U služební jízdy vyplňte účel.');
		}
		if ($data['odometer_end'] <= $data['odometer_start']) {
			throw new VehicleException('Stav tachometru na konci musí být vyšší než na začátku.');
		}
		$data['distance'] = $data['odometer_end'] - $data['odometer_start'];

		if ($tripId === null) {
			$row = $this->database->table('trips')->insert(['company_id' => $companyId] + $data);
			$tripId = $row instanceof ActiveRow ? (int) $row['id'] : (int) $row;
			$this->log(null, $this->get($companyId, $tripId));
			return $tripId;
		}

		$trip = $this->get($companyId, $tripId) ?? throw new VehicleException('Jízda nebyla nalezena.');
		$before = $trip->toArray();
		$trip->update($data);
		$this->log($before, $trip);
		return $tripId;
	}


	public function delete(int $companyId, int $tripId): void
	{
		$trip = $this->get($companyId, $tripId);
		if ($trip) {
			$before = $trip->toArray();
			$trip->delete();
			$this->log($before, null, $tripId, $companyId);
		}
	}


	/** @param array<string, mixed>|null $before */
	private function log(?array $before, ?ActiveRow $trip, ?int $id = null, ?int $companyId = null): void
	{
		$state = $trip?->toArray() ?? $before ?? [];
		$date = $state['trip_date'] ?? null;
		$label = ($date instanceof \DateTimeInterface ? $date->format('j. n. Y') . ' ' : '') . ($state['origin'] ?? '') . ' → ' . ($state['destination'] ?? '');
		$this->auditLog->record('trip', $id ?? (int) $state['id'], $companyId ?? (int) $state['company_id'], $before, $trip?->toArray(), $label);
	}


	/** @return array<int, int> trip id => km since the previous trip's end (+ unrecorded, − overlap) */
	public function findGaps(int $companyId, ?int $vehicleId = null): array
	{
		$rows = $this->database->table('trips')
			->select('id, vehicle_id, odometer_start, odometer_end')
			->where('company_id', $companyId)
			->order('vehicle_id, odometer_start, trip_date, id');
		if ($vehicleId !== null) {
			$rows->where('vehicle_id', $vehicleId);
		}

		$gaps = [];
		$lastVehicle = null;
		$lastEnd = 0;
		foreach ($rows as $row) {
			$start = (int) $row['odometer_start'];
			if ($row['vehicle_id'] !== $lastVehicle) {
				$lastVehicle = $row['vehicle_id'];
			} elseif ($start !== $lastEnd) {
				$gaps[(int) $row['id']] = $start - $lastEnd;
			}
			$lastEnd = (int) $row['odometer_end'];
		}
		return $gaps;
	}


	/** @return list<TripSummary> per vehicle with trips in the year */
	public function summary(int $companyId, int $year, ?int $vehicleId = null): array
	{
		$selection = $this->database->table('trips')
			->select('vehicle_id, type, COUNT(*) AS cnt, SUM(distance) AS km')
			->where('company_id', $companyId)
			->where('trip_date >= ? AND trip_date < ?', "$year-01-01", ($year + 1) . '-01-01')
			->group('vehicle_id, type');
		if ($vehicleId !== null) {
			$selection->where('vehicle_id', $vehicleId);
		}

		$summaries = [];
		foreach ($selection as $row) {
			$id = (int) $row['vehicle_id'];
			if (!isset($summaries[$id])) {
				$vehicle = $this->vehicleFacade->get($companyId, $id);
				if (!$vehicle) {
					continue;
				}
				$rates = $this->vehicleFacade->getRates($vehicle, $year);
				$summaries[$id] = new TripSummary(
					$id,
					VehicleFacade::label($vehicle),
					$vehicle['ownership'] === VehicleFacade::OwnershipPrivate,
					$vehicle['consumption'] === null ? null : (float) $vehicle['consumption'],
					$rates['rate_per_km'],
					$rates['fuel_price'],
				);
			}
			$summaries[$id]->tripCount += (int) $row['cnt'];
			if ($row['type'] === self::TypePrivate) {
				$summaries[$id]->privateKm += (int) $row['km'];
			} else {
				$summaries[$id]->businessKm += (int) $row['km'];
			}
		}
		usort($summaries, fn(TripSummary $a, TripSummary $b): int => strcmp($a->label, $b->label));
		return $summaries;
	}


	/** CSV for Czech Excel: UTF-8 BOM, ";" separator; chronological per vehicle. */
	public function csv(int $companyId, ?int $vehicleId, ?int $year): string
	{
		$handle = fopen('php://temp', 'w+') ?: throw new Nette\IOException('Cannot open temp stream.');
		fwrite($handle, "\u{FEFF}");
		fputcsv($handle, ['Datum', 'Vozidlo', 'SPZ', 'Řidič', 'Odkud', 'Kam', 'Účel', 'Druh', 'Tachometr začátek', 'Tachometr konec', 'Km', 'Poznámka'], ';', '"', '');
		foreach ($this->find($companyId, $vehicleId, $year, chronological: true) as $trip) {
			$vehicle = $trip->ref('vehicles', 'vehicle_id');
			fputcsv($handle, [
				$trip['trip_date'] instanceof \DateTimeInterface ? $trip['trip_date']->format('j.n.Y') : '',
				(string) ($vehicle['name'] ?? ''),
				(string) ($vehicle['registration'] ?? ''),
				(string) $trip['driver'],
				(string) $trip['origin'],
				(string) $trip['destination'],
				(string) $trip['purpose'],
				self::Types[$trip['type']] ?? (string) $trip['type'],
				(string) $trip['odometer_start'],
				(string) $trip['odometer_end'],
				(string) $trip['distance'],
				(string) $trip['note'],
			], ';', '"', '');
		}
		rewind($handle);
		$csv = (string) stream_get_contents($handle);
		fclose($handle);
		return $csv;
	}
}
