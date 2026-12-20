<?php declare(strict_types=1);

use App\Model\Tax\ControlRow;
use App\Model\Tax\EpoXml;
use App\Model\Tax\TaxPeriod;
use App\Model\Tax\VatFacade;
use App\Model\Tax\VatSummary;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


// Periods
$q = TaxPeriod::fromKey('2026-Q2');
Assert::same('2026-Q2', $q?->key());
Assert::same('2. čtvrtletí 2026', $q?->label());
Assert::same('2026-04-01', $q?->from()->format('Y-m-d'));
Assert::same('2026-07-01', $q?->to()->format('Y-m-d'));
Assert::same(['2026-04', '2026-05', '2026-06'], array_map(fn(TaxPeriod $p) => $p->key(), $q->months()));
$m = TaxPeriod::fromKey('2026-12');
Assert::same('prosinec 2026', $m?->label());
Assert::same('2027-01-01', $m?->to()->format('Y-m-d'));
Assert::null(TaxPeriod::fromKey('2026-13'));
Assert::null(TaxPeriod::fromKey('2026-Q5'));
Assert::count(4, TaxPeriod::ofYear(2020, quarterly: true));

Assert::same('12345678', VatFacade::czechDic('CZ 12345678'));
Assert::null(VatFacade::czechDic('SK1234567890'));
Assert::null(VatFacade::czechDic(null));

// Summary rounding and result
$s = new VatSummary;
$s->outBase21 = 3000049;   // 30 000.49
$s->outVat21 = 630010;     // 6 300.10
$s->inVat21 = 420050;      // 4 200.50 → 4 201
$s->inVat12 = 6049;        // 60.49 → 60
Assert::same(6300, $s->outputVat());
Assert::same(4261, $s->inputVat());
Assert::same(2039, $s->result());

// XML for a person with quarterly VAT
$s->b2[] = new ControlRow('27082440', 'FV-1', new DateTimeImmutable('2026-05-05'), 2000000, 420000, 0, 0);
$s->a5 = ['base21' => 3000049, 'vat21' => 630010, 'base12' => 0, 'vat12' => 0];
$company = [
	'legal_form' => 'person', 'name' => 'Jan Novák', 'street' => 'Dlouhá 12/3a', 'city' => 'Brno', 'zip' => '602 00',
	'country' => 'CZ', 'dic' => 'CZ8001011234', 'tax_office' => 463, 'tax_workplace' => 3001, 'nace' => '620000',
	'email' => null, 'phone' => null,
];
$filed = new DateTimeImmutable('2026-07-20');

$dp3 = new SimpleXMLElement(EpoXml::vatReturn($company, $q, $s, $filed));
$d = $dp3->DPHDP3;
Assert::same(EpoXml::ReturnVersion, (string) $d['verzePis']);
Assert::same('2', (string) $d->VetaD['ctvrt']);
Assert::same('', (string) $d->VetaD['mesic']);
Assert::same('20.07.2026', (string) $d->VetaD['d_poddp']);
Assert::same('F', (string) $d->VetaP['typ_ds']);
Assert::same('Jan', (string) $d->VetaP['jmeno']);
Assert::same('Novák', (string) $d->VetaP['prijmeni']);
Assert::same('', (string) $d->VetaP['zkrobchjm']);
Assert::same('8001011234', (string) $d->VetaP['dic']);
Assert::same('Dlouhá', (string) $d->VetaP['ulice']);
Assert::same('12', (string) $d->VetaP['c_pop']);
Assert::same('3a', (string) $d->VetaP['c_orient']);
Assert::same('60200', (string) $d->VetaP['psc']);
Assert::same('30000', (string) $d->Veta1['obrat23']);
Assert::same('6300', (string) $d->Veta1['dan23']);
Assert::same('4261', (string) $d->Veta4['odp_sum_nar']);
Assert::same('2039', (string) $d->Veta6['dano_da']);
Assert::same('', (string) $d->Veta6['dano_no']);

$kh = (new SimpleXMLElement(EpoXml::controlStatement($company, $q, $s, $filed)))->DPHKH1;
Assert::same('KH1', (string) $kh->VetaD['dokument']);
Assert::same('27082440', (string) $kh->VetaB2['dic_dod']);
Assert::same('05.05.2026', (string) $kh->VetaB2['dppd']);
Assert::same('20000.00', (string) $kh->VetaB2['zakl_dane1']);
Assert::same('30000.49', (string) $kh->VetaA5['zakl_dane1']);
Assert::same('30000.49', (string) $kh->VetaC['obrat23']);
Assert::count(0, $kh->VetaA4);

// Excess deduction
$refund = new VatSummary;
$refund->inVat21 = 100000;
$x = (new SimpleXMLElement(EpoXml::vatReturn($company, $m, $refund, $filed)))->DPHDP3;
Assert::same('1000', (string) $x->Veta6['dano_no']);
Assert::same('', (string) $x->Veta6['dano_da']);
Assert::same('N', (string) $x->VetaD['trans']);
