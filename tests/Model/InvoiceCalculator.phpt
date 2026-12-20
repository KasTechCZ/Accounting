<?php declare(strict_types=1);

use App\Model\Common\CzechIdentifiers;
use App\Model\Invoice\InvoiceCalculator;
use App\Model\Invoice\QrPayment;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


$items = [
	['quantity' => 1, 'unit_price' => 100, 'vat_rate' => 21],
	['quantity' => 2.5, 'unit_price' => 33.33, 'vat_rate' => 12],   // 83.325 → 83.33
	['quantity' => 1, 'unit_price' => -10, 'vat_rate' => 21],       // discount line
];

// VAT payer: VAT from the base sum per rate
$totals = InvoiceCalculator::calculate($items, vatPayer: true);
Assert::same([10000, 8333, -1000], $totals->items);
Assert::same(['21.00', '12.00'], array_keys($totals->recap));
Assert::same(9000, $totals->recap['21.00']->base);
Assert::same(1890, $totals->recap['21.00']->vat);
Assert::same(8333, $totals->recap['12.00']->base);
Assert::same(1000, $totals->recap['12.00']->vat);              // 999.96 → 1000
Assert::same(17333, $totals->base);
Assert::same(2890, $totals->vat);
Assert::same(20223, $totals->total);

// Non-payer: rates are ignored
$totals = InvoiceCalculator::calculate($items, vatPayer: false);
Assert::same(0, $totals->vat);
Assert::same(17333, $totals->total);
Assert::same(['0.00'], array_keys($totals->recap));

// Decimal conversion
Assert::same('202.23', InvoiceCalculator::toDecimal(20223));
Assert::same('0.05', InvoiceCalculator::toDecimal(5));
Assert::same('-10.00', InvoiceCalculator::toDecimal(-1000));

// Czech account → IBAN
Assert::same('CZ6508000000192000145399', CzechIdentifiers::bankAccountToIban('19-2000145399/0800'));
Assert::true(CzechIdentifiers::isValidIban((string) CzechIdentifiers::bankAccountToIban('2000145399/0800')));
Assert::null(CzechIdentifiers::bankAccountToIban('124/0800'));   // wrong checksum

// QR payment (SPAYD)
Assert::same(
	'SPD*1.0*ACC:CZ6508000000192000145399*AM:202.23*CC:CZK*DT:20260131*MSG:Faktura c. 20260001*X-VS:20260001',
	QrPayment::spayd(null, '19-2000145399/0800', 20223, 'CZK', '20260001', 'Faktura č. 20260001', new DateTimeImmutable('2026-01-31')),
);
Assert::contains(
	'ACC:CZ6508000000192000145399+GIBACZPX*',
	(string) QrPayment::spayd('CZ65 0800 0000 1920 0014 5399', null, 100, 'CZK', '1', 'x', swift: 'gibaczpx'),
);
Assert::null(QrPayment::spayd(null, null, 100, 'CZK', '1', 'x'));
Assert::null(QrPayment::spayd('CZ6508000000192000145399', null, 0, 'CZK', '1', 'x'));
Assert::match('data:image/svg+xml;base64,%a%', QrPayment::toDataUri('SPD*1.0*ACC:CZ6508000000192000145399*AM:1.00'));
