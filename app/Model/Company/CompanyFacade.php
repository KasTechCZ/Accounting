<?php declare(strict_types=1);

namespace App\Model\Company;

use Nette;
use Nette\Database\Table\ActiveRow;
use Nette\Database\Table\Selection;


/**
 * Companies and their N:N membership of users (table company_users).
 */
final class CompanyFacade
{
	public const RoleOwner = 'owner';
	public const RoleMember = 'member';

	/** Editable columns of table companies */
	private const Columns = [
		'name', 'ico', 'dic', 'vat_payer', 'registry_record',
		'street', 'city', 'zip', 'country',
		'email', 'phone', 'web',
		'bank_account', 'iban', 'swift',
	];


	public function __construct(
		private readonly Nette\Database\Explorer $database,
	) {
	}


	/**
	 * Companies the user is a member of, ordered by name.
	 * @return Selection<ActiveRow>
	 */
	public function findByUser(int $userId): Selection
	{
		return $this->database->table('companies')
			->where(':company_users.user_id', $userId)
			->order('name');
	}


	/** Returns the company only if the user is its member. */
	public function getForUser(int $companyId, int $userId): ?ActiveRow
	{
		return $this->findByUser($userId)
			->where('companies.id', $companyId)
			->fetch();
	}


	/**
	 * Creates a company and makes the user its owner.
	 * @param array<string, mixed> $data
	 */
	public function create(int $userId, array $data): int
	{
		return $this->database->transaction(function () use ($userId, $data): int {
			$row = $this->database->table('companies')->insert($this->normalize($data));
			$companyId = $row instanceof ActiveRow ? (int) $row['id'] : (int) $row;

			$this->database->table('company_users')->insert([
				'company_id' => $companyId,
				'user_id' => $userId,
				'role' => self::RoleOwner,
			]);

			return $companyId;
		});
	}


	/**
	 * @param array<string, mixed> $data
	 */
	public function update(int $companyId, int $userId, array $data): void
	{
		$company = $this->getForUser($companyId, $userId)
			?? throw new Nette\InvalidStateException("User $userId is not a member of company $companyId.");
		$company->update($this->normalize($data));
	}


	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private function normalize(array $data): array
	{
		$data = array_intersect_key($data, array_flip(self::Columns));
		foreach ($data as $key => $value) {
			if (is_string($value)) {
				$value = trim($value);
				$data[$key] = $value === '' ? null : $value;
			}
		}

		if (isset($data['ico'])) {
			$data['ico'] = CzechIdentifiers::normalizeIco($data['ico']);
		}
		if (isset($data['dic'])) {
			$data['dic'] = CzechIdentifiers::normalizeDic($data['dic']);
		}
		if (isset($data['zip']) && ($data['country'] ?? 'CZ') === 'CZ') {
			$data['zip'] = CzechIdentifiers::normalizeZip($data['zip']);
		}
		if (isset($data['iban'])) {
			$data['iban'] = CzechIdentifiers::normalizeIban($data['iban']);
		}
		if (isset($data['swift'])) {
			$data['swift'] = strtoupper($data['swift']);
		}
		if (array_key_exists('vat_payer', $data)) {
			$data['vat_payer'] = (bool) $data['vat_payer'];
		}

		return $data;
	}
}
