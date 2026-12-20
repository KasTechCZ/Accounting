<?php declare(strict_types=1);

namespace App\Presentation\Accessory;

use Latte\Extension;


final class LatteExtension extends Extension
{
	/** @return array<string, callable(mixed): string> */
	public function getFilters(): array
	{
		return [
			'money' => self::money(...),
			'quantity' => self::quantity(...),
			'vatRate' => fn(mixed $rate): string => self::number(is_numeric($rate) ? (float) $rate : 0.0, 0) . ' %',
		];
	}


	/** @return array<string, callable(mixed...): mixed> */
	public function getFunctions(): array
	{
		return [];
	}


	/** 1234.5 → "1 234,50 Kč" */
	public static function money(mixed $amount, string $currency = 'CZK'): string
	{
		$symbol = $currency === 'CZK' ? 'Kč' : $currency;
		return self::number(is_numeric($amount) ? (float) $amount : 0.0, 2) . "\u{a0}" . $symbol;
	}


	/** 2.500 → "2,5" */
	public static function quantity(mixed $value): string
	{
		$formatted = self::number(is_numeric($value) ? (float) $value : 0.0, 3);
		return rtrim(rtrim($formatted, '0'), ',');
	}


	private static function number(float $value, int $decimals): string
	{
		return number_format($value, $decimals, ',', "\u{a0}");
	}
}
