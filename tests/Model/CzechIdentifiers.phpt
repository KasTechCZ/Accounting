<?php declare(strict_types=1);

use App\Model\Company\CzechIdentifiers;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


// IČO
Assert::true(CzechIdentifiers::isValidIco('27082440'));
Assert::true(CzechIdentifiers::isValidIco('00006947'));
Assert::true(CzechIdentifiers::isValidIco('6947'));       // leading zeros may be omitted
Assert::true(CzechIdentifiers::isValidIco('270 82 440'));
Assert::false(CzechIdentifiers::isValidIco('27082441'));  // wrong checksum
Assert::false(CzechIdentifiers::isValidIco('12345678'));
Assert::false(CzechIdentifiers::isValidIco('abc'));
Assert::same('00006947', CzechIdentifiers::normalizeIco('6947'));

// DIČ
Assert::true(CzechIdentifiers::isValidDic('CZ27082440'));
Assert::true(CzechIdentifiers::isValidDic('cz 27082440'));
Assert::true(CzechIdentifiers::isValidDic('CZ8001011234'));  // natural person (birth number)
Assert::true(CzechIdentifiers::isValidDic('SK2020273893'));
Assert::false(CzechIdentifiers::isValidDic('CZ123'));
Assert::false(CzechIdentifiers::isValidDic('27082440'));
Assert::same('CZ27082440', CzechIdentifiers::normalizeDic(' cz 270 82 440 '));

// PSČ
Assert::true(CzechIdentifiers::isValidCzechZip('11000'));
Assert::true(CzechIdentifiers::isValidCzechZip('110 00'));
Assert::false(CzechIdentifiers::isValidCzechZip('1100'));
Assert::same('110 00', CzechIdentifiers::normalizeZip('11000'));

// Bank account
Assert::true(CzechIdentifiers::isValidBankAccount('19-2000145399/0800'));
Assert::true(CzechIdentifiers::isValidBankAccount('2000145399/0800'));
Assert::false(CzechIdentifiers::isValidBankAccount('19-2000145398/0800')); // wrong checksum
Assert::false(CzechIdentifiers::isValidBankAccount('2000145399'));          // missing bank code

// IBAN
Assert::true(CzechIdentifiers::isValidIban('CZ65 0800 0000 1920 0014 5399'));
Assert::false(CzechIdentifiers::isValidIban('CZ66 0800 0000 1920 0014 5399'));
Assert::same('CZ6508000000192000145399', CzechIdentifiers::normalizeIban('cz65 0800 0000 1920 0014 5399'));

// SWIFT
Assert::true(CzechIdentifiers::isValidSwift('GIBACZPX'));
Assert::true(CzechIdentifiers::isValidSwift('KOMBCZPPXXX'));
Assert::false(CzechIdentifiers::isValidSwift('GIBA'));
