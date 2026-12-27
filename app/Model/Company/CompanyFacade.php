<?php declare(strict_types=1);

namespace App\Model\Company;

use App\Model\Audit\AuditLog;
use App\Model\Common\SubjectNormalizer;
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

	public const Roles = [
		self::RoleOwner => 'Vlastník',
		self::RoleMember => 'Člen',
	];

	/** Editable columns of table companies */
	private const Columns = [
		'name', 'ico', 'dic', 'vat_payer', 'registry_record',
		'street', 'city', 'zip', 'country',
		'email', 'phone', 'web',
		'bank_account', 'iban', 'swift',
		'invoice_due_days',
		'legal_form', 'vat_period', 'tax_office', 'tax_workplace', 'nace', 'flat_expenses',
	];

	public const LegalForms = [
		'company' => 'Právnická osoba (s.r.o., a.s., …)',
		'person' => 'Fyzická osoba podnikající (OSVČ)',
	];

	public const VatPeriods = [
		'month' => 'Měsíčně',
		'quarter' => 'Čtvrtletně',
	];

	/** OSVČ flat-rate expenses (paušální výdaje): percent => label */
	public const FlatExpenses = [
		60 => '60 % – živnosti ostatní',
		80 => '80 % – řemeslné živnosti, zemědělství',
		40 => '40 % – svobodná povolání, ostatní §7',
		30 => '30 % – pronájem obchodního majetku',
	];


	public function __construct(
		private readonly Nette\Database\Explorer $database,
		private readonly AuditLog $auditLog,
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

			$company = $this->database->table('companies')->get($companyId);
			$this->auditLog->record('company', $companyId, $companyId, null, $company?->toArray(), (string) ($company['name'] ?? ''));
			$this->logMember($companyId, $userId, null, self::RoleOwner);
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
		$before = $company->toArray();
		$company->update($this->normalize($data));
		$this->auditLog->record('company', $companyId, $companyId, $before, $company->toArray(), (string) $company['name']);
	}


	public function getRole(int $companyId, int $userId): ?string
	{
		$role = $this->database->table('company_users')
			->where('company_id', $companyId)
			->where('user_id', $userId)
			->fetchField('role');
		return is_string($role) ? $role : null;
	}


	/** @return list<array{id: int, name: string, email: string, role: string}> */
	public function findMembers(int $companyId): array
	{
		$members = [];
		$rows = $this->database->query('
			SELECT u.id, u.name, u.email, cu.role
			FROM company_users cu
			JOIN users u ON u.id = cu.user_id
			WHERE cu.company_id = ?
			ORDER BY cu.role = ? DESC, u.name
		', $companyId, self::RoleOwner);
		foreach ($rows as $row) {
			$members[] = [
				'id' => (int) $row['id'],
				'name' => (string) $row['name'],
				'email' => (string) $row['email'],
				'role' => (string) $row['role'],
			];
		}
		return $members;
	}


	/** Adds an already registered user (by e-mail); only owners may do it. */
	public function addMember(int $companyId, int $actingUserId, string $email, string $role): void
	{
		$this->assertOwner($companyId, $actingUserId);
		self::assertRole($role);

		$user = $this->database->table('users')
			->where('email', mb_strtolower(trim($email)))
			->fetch()
			?? throw new CompanyMemberException('Uživatel s tímto e-mailem není registrovaný.');

		if ($this->getRole($companyId, (int) $user['id']) !== null) {
			throw new CompanyMemberException('Uživatel už ke společnosti přiřazený je.');
		}

		$this->database->table('company_users')->insert([
			'company_id' => $companyId,
			'user_id' => (int) $user['id'],
			'role' => $role,
		]);
		$this->logMember($companyId, (int) $user['id'], null, $role);
	}


	public function setMemberRole(int $companyId, int $actingUserId, int $userId, string $role): void
	{
		$this->assertOwner($companyId, $actingUserId);
		self::assertRole($role);
		$this->database->transaction(function () use ($companyId, $userId, $role): void {
			$current = $this->lockMembership($companyId, $userId);
			if ($current === self::RoleOwner && $role !== self::RoleOwner) {
				$this->assertNotLastOwner($companyId);
			}
			$this->membership($companyId, $userId)->update(['role' => $role]);
			$this->logMember($companyId, $userId, $current, $role);
		});
	}


	/** Owners remove anyone; any member may remove themselves (leave). */
	public function removeMember(int $companyId, int $actingUserId, int $userId): void
	{
		if ($actingUserId !== $userId) {
			$this->assertOwner($companyId, $actingUserId);
		}
		$this->database->transaction(function () use ($companyId, $userId): void {
			$role = $this->lockMembership($companyId, $userId);
			if ($role === self::RoleOwner) {
				$this->assertNotLastOwner($companyId);
			}
			$this->membership($companyId, $userId)->delete();
			$this->logMember($companyId, $userId, $role, null);
		});
	}


	/** Membership change; null role = not a member. */
	private function logMember(int $companyId, int $userId, ?string $oldRole, ?string $newRole): void
	{
		$name = (string) $this->database->table('users')->where('id', $userId)->fetchField('name');
		$this->auditLog->record(
			'member',
			$userId,
			$companyId,
			$oldRole === null ? null : ['user' => $name, 'role' => $oldRole],
			$newRole === null ? null : ['user' => $name, 'role' => $newRole],
			$name,
		);
	}


	private function assertOwner(int $companyId, int $userId): void
	{
		if ($this->getRole($companyId, $userId) !== self::RoleOwner) {
			throw new CompanyMemberException('Uživatele mohou spravovat jen vlastníci společnosti.');
		}
	}


	private static function assertRole(string $role): void
	{
		if (!isset(self::Roles[$role])) {
			throw new CompanyMemberException('Neplatná role.');
		}
	}


	/** Locks all owner rows so two owners cannot demote each other at once. */
	private function lockMembership(int $companyId, int $userId): string
	{
		$this->database->query('SELECT user_id FROM company_users WHERE company_id = ? AND role = ? FOR UPDATE', $companyId, self::RoleOwner);
		return $this->getRole($companyId, $userId)
			?? throw new CompanyMemberException('Uživatel ke společnosti není přiřazený.');
	}


	private function assertNotLastOwner(int $companyId): void
	{
		$owners = $this->database->table('company_users')
			->where('company_id', $companyId)
			->where('role', self::RoleOwner)
			->count('*');
		if ($owners <= 1) {
			throw new CompanyMemberException('Společnost musí mít alespoň jednoho vlastníka.');
		}
	}


	/** @return Selection<ActiveRow> */
	private function membership(int $companyId, int $userId): Selection
	{
		return $this->database->table('company_users')
			->where('company_id', $companyId)
			->where('user_id', $userId);
	}


	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private function normalize(array $data): array
	{
		$data = SubjectNormalizer::normalize(array_intersect_key($data, array_flip(self::Columns)));
		if (isset($data['invoice_due_days'])) {
			$data['invoice_due_days'] = (int) $data['invoice_due_days'];
		}
		if (array_key_exists('legal_form', $data)) {
			$data['legal_form'] = isset(self::LegalForms[(string) $data['legal_form']]) ? $data['legal_form'] : 'company';
			$data['flat_expenses'] = $data['legal_form'] === 'person' && isset(self::FlatExpenses[(int) ($data['flat_expenses'] ?? 0)])
				? (int) $data['flat_expenses']
				: null;
		}
		if (array_key_exists('vat_period', $data)) {
			$data['vat_period'] = isset(self::VatPeriods[(string) $data['vat_period']]) ? $data['vat_period'] : 'month';
		}
		foreach (['tax_office', 'tax_workplace'] as $code) {
			if (array_key_exists($code, $data)) {
				$data[$code] = is_numeric($data[$code]) ? (int) $data[$code] : null;
			}
		}
		if (array_key_exists('nace', $data)) {
			$nace = preg_replace('~\D~', '', (string) $data['nace']);
			$data['nace'] = $nace !== '' ? $nace : null;
		}
		return $data;
	}
}
