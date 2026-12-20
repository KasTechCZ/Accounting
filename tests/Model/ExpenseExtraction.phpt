<?php declare(strict_types=1);

use App\Model\Expense\Extraction\IsdocReader;
use App\Model\Expense\Extraction\PdfTextReader;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


// ISDOC
$isdoc = (string) file_get_contents(__DIR__ . '/../fixtures/invoice.isdoc');
Assert::true(IsdocReader::isIsdoc($isdoc));
Assert::equal([
	'document_number' => 'FV2026-0142',
	'issue_date' => '2026-12-01',
	'taxable_date' => '2026-11-30',
	'due_date' => '2026-12-15',
	'variable_symbol' => '20260142',
	'supplier_name' => 'Dodavatel ISDOC s.r.o.',
	'supplier_ico' => '27082440',
	'supplier_dic' => 'CZ27082440',
	'description' => 'Hosting na rok 2027',
	'base_21' => 1000.0,
	'vat_21' => 210.0,
	'base_12' => 200.0,
	'vat_12' => 24.0,
	'total' => 1434.0,
], IsdocReader::read($isdoc));

// Credit note → negative amounts
$credit = str_replace('<DocumentType>1</DocumentType>', '<DocumentType>2</DocumentType>', $isdoc);
Assert::same(-1434.0, IsdocReader::read($credit)['total']);
Assert::same([], IsdocReader::read('not xml'));

// PDF text layer; own company (odběratel) is skipped
$text = (string) file_get_contents(__DIR__ . '/../fixtures/invoice-text.txt');
$fields = PdfTextReader::read($text, ['75560631', 'CZ8901300958']);
Assert::same('27082440', $fields['supplier_ico']);
Assert::same('CZ27082440', $fields['supplier_dic']);
Assert::same('Webhosting Testovací s.r.o.', $fields['supplier_name']);
Assert::same('2026-0815', $fields['document_number']);
Assert::same('20260815', $fields['variable_symbol']);
Assert::same('2026-12-03', $fields['issue_date']);
Assert::same('2026-12-17', $fields['due_date']);
Assert::same('2026-11-30', $fields['taxable_date']);
Assert::same(1188.0, $fields['base_21']);
Assert::same(249.48, $fields['vat_21']);
Assert::same(250.0, $fields['base_12']);
Assert::same(30.0, $fields['vat_12']);
Assert::same(1717.48, $fields['total']);
