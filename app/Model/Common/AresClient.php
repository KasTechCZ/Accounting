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


	/** @return array{name: string, dic: ?string, vatPayer: bool, street: ?string, city: ?string, zip: ?string}|null */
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
		$orientation = isset($seat['cisloOrientacni']) ? $seat['cisloOrientacni'] . ($seat['cisloOrientacniPismeno'] ?? '') : null;
		$number = implode('/', array_filter([$seat['cisloDomovni'] ?? null, $orientation]));
		$street = trim(($seat['nazevUlice'] ?? $seat['nazevCastiObce'] ?? $seat['nazevObce'] ?? '') . ' ' . $number);
		$city = $seat['nazevMestskehoObvodu'] ?? $seat['nazevObce'] ?? null;
		$zip = isset($seat['psc']) ? str_pad((string) $seat['psc'], 5, '0', STR_PAD_LEFT) : null;
		$registrations = is_array($data['seznamRegistraci'] ?? null) ? $data['seznamRegistraci'] : [];

		return [
			'name' => $data['obchodniJmeno'],
			'dic' => is_string($data['dic'] ?? null) ? $data['dic'] : null,
			'vatPayer' => ($registrations['stavZdrojeDph'] ?? null) === 'AKTIVNI',
			'street' => $street !== '' ? $street : null,
			'city' => is_string($city) ? $city : null,
			'zip' => $zip !== null ? substr($zip, 0, 3) . ' ' . substr($zip, 3) : null,
		];
	}
}
