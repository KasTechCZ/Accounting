<?php declare(strict_types=1);

use App\Model\Vehicle\TripSummary;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


// Private car: 5.90 Kč/km, 6.5 l/100 km, 36.00 Kč/l
$summary = new TripSummary(1, 'Škoda Octavia (1AB2345)', true, 6.5, 5.90, 36.00);
$summary->businessKm = 1200;
$summary->privateKm = 300;
Assert::same(1500, $summary->totalKm());
Assert::same(80.0, $summary->businessShare());
Assert::same(7080.0, $summary->basicCompensation());
Assert::same(2808.0, $summary->fuelCompensation());
Assert::same(9888.0, $summary->compensation());

// Missing fuel price: no total
$summary = new TripSummary(2, 'Test (2AB0000)', true, 6.5, 5.90, null);
$summary->businessKm = 100;
Assert::same(590.0, $summary->basicCompensation());
Assert::null($summary->fuelCompensation());
Assert::null($summary->compensation());

// No trips
Assert::same(0.0, (new TripSummary(3, 'X', false, null, null, null))->businessShare());
