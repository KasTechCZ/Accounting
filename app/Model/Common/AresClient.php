<?php declare(strict_types=1);

namespace App\Model\Common;

use Nette\Utils\Json;


/** Public Czech business register ARES (ares.gov.cz), lookup by IČO. */
final class AresClient
{
	private const Url = 'https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/ekonomicke-subjekty/';


	public function __construct(
		private readonly float $timeout = 4.0,
	) {
	}


	/** @return array{name: string, dic: ?string, street: ?string, city: ?string, zip: ?string}|null */
	public function find(string $ico): ?array
	{
		if (!CzechIdentifiers::isValidIco($ico)) {
			return null;
		}

		$context = stream_context_create(['http' => [
			'timeout' => $this->timeout,
			'ignore_errors' => true,
			'header' => "Accept: application/json\r\n",
		]]);
		$body = @file_get_contents(self::Url . $ico, false, $context);
		if (!is_string($body) || $body === '') {
			return null;
		}

		try {
			$data = Json::decode($body, forceArrays: true);
		} catch (\Throwable) {
			return null;
		}
		if (!is_array($data) || !is_string($data['obchodniJmeno'] ?? null)) {
			return null;
		}

		$seat = is_array($data['sidlo'] ?? null) ? $data['sidlo'] : [];
		$number = implode('/', array_filter([$seat['cisloDomovni'] ?? null, $seat['cisloOrientacni'] ?? null]));
		$street = trim(($seat['nazevUlice'] ?? $seat['nazevCastiObce'] ?? '') . ' ' . $number);

		return [
			'name' => $data['obchodniJmeno'],
			'dic' => is_string($data['dic'] ?? null) ? $data['dic'] : null,
			'street' => $street !== '' ? $street : null,
			'city' => is_string($seat['nazevObce'] ?? null) ? $seat['nazevObce'] : null,
			'zip' => isset($seat['psc']) ? (string) $seat['psc'] : null,
		];
	}
}
