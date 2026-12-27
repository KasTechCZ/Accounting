<?php declare(strict_types=1);

use App\Model\Audit\AuditFormatter;
use App\Model\Audit\AuditLog;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


// Only changed fields; technical columns ignored; '' equals null; dates without time
Assert::same(
	['name' => ['Old', 'New'], 'due_date' => ['2026-01-01', '2026-02-01']],
	AuditLog::diff(
		['id' => 1, 'name' => 'Old', 'note' => null, 'updated_at' => new DateTimeImmutable('2026-01-01 10:00'), 'due_date' => new DateTimeImmutable('2026-01-01')],
		['id' => 1, 'name' => 'New', 'note' => '', 'updated_at' => new DateTimeImmutable('2026-01-02 10:00'), 'due_date' => new DateTimeImmutable('2026-02-01')],
	),
);

// Secrets are never logged
Assert::same(['password' => ['••••', '••••']], AuditLog::diff(['password' => 'hash1'], ['password' => 'hash2']));

// Created record: all filled fields as [null, value]; booleans as 0/1
Assert::same(['name' => [null, 'X'], 'vat_payer' => [null, 1]], AuditLog::diff([], ['name' => 'X', 'vat_payer' => true, 'note' => null]));

// Equal floats and lists produce no change
Assert::same([], AuditLog::diff(['total' => 10.0, 'items' => ['a', 'b']], ['total' => 10.00001, 'items' => ['a', 'b']]));

// Formatting
Assert::same('uhrazena', AuditFormatter::value('invoice', 'status', 'paid'));
Assert::same('5. 2. 2026', AuditFormatter::value('invoice', 'due_date', '2026-02-05'));
Assert::same('ano', AuditFormatter::value('customer', 'vat_payer', 1));
Assert::same('IČO', AuditFormatter::field('ico'));
Assert::same([['b'], ['c']], AuditFormatter::listDiff(['a', 'b'], ['a', 'c']));
