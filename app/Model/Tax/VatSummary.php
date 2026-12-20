<?php declare(strict_types=1);

namespace App\Model\Tax;


/** VAT of a period in hundredths of CZK; rows for the control statement (KH). */
final class VatSummary
{
	/** Output (invoices) and input (expenses) base/VAT per rate 21 and 12 */
	public int $outBase21 = 0;
	public int $outVat21 = 0;
	public int $outBase12 = 0;
	public int $outVat12 = 0;
	public int $inBase21 = 0;
	public int $inVat21 = 0;
	public int $inBase12 = 0;
	public int $inVat12 = 0;

	/** @var list<ControlRow> KH A4: issued > 10 000 Kč to VAT payers */
	public array $a4 = [];

	/** @var array{base21: int, vat21: int, base12: int, vat12: int} KH A5 */
	public array $a5 = ['base21' => 0, 'vat21' => 0, 'base12' => 0, 'vat12' => 0];

	/** @var list<ControlRow> KH B2: received > 10 000 Kč from VAT payers */
	public array $b2 = [];

	/** @var array{base21: int, vat21: int, base12: int, vat12: int} KH B3 */
	public array $b3 = ['base21' => 0, 'vat21' => 0, 'base12' => 0, 'vat12' => 0];

	public int $invoiceCount = 0;
	public int $expenseCount = 0;

	/** @var list<string> */
	public array $warnings = [];


	/** Whole CZK as in the tax return rows. */
	public static function czk(int $hundredths): int
	{
		return (int) round($hundredths / 100);
	}


	public function outputVat(): int
	{
		return self::czk($this->outVat21) + self::czk($this->outVat12);
	}


	public function inputVat(): int
	{
		return self::czk($this->inVat21) + self::czk($this->inVat12);
	}


	/** Positive = tax to pay (vlastní daňová povinnost), negative = excess deduction (nadměrný odpočet). */
	public function result(): int
	{
		return $this->outputVat() - $this->inputVat();
	}
}
