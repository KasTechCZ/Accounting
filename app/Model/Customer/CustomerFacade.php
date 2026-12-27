<?php declare(strict_types=1);

namespace App\Model\Customer;

use App\Model\Audit\AuditLog;
use App\Model\Common\SubjectNormalizer;
use Nette;
use Nette\Database\Table\ActiveRow;
use Nette\Database\Table\Selection;


/**
 * Customers of a company. Every method takes the company ID, so data never leak between companies.
 */
final class CustomerFacade
{
	private const Table = 'customers';

	private const Columns = [
		'name', 'ico', 'dic', 'vat_payer',
		'street', 'city', 'zip', 'country',
		'delivery_name', 'delivery_street', 'delivery_city', 'delivery_zip', 'delivery_country',
		'contact_person', 'email', 'phone',
		'due_days', 'note',
	];


	public function __construct(
		private readonly Nette\Database\Explorer $database,
		private readonly AuditLog $auditLog,
	) {
	}


	/**
	 * @return Selection<ActiveRow>
	 */
	public function findByCompany(int $companyId, ?string $search = null, bool $archived = false): Selection
	{
		$selection = $this->database->table(self::Table)
			->where('company_id', $companyId)
			->where($archived ? 'archived_at IS NOT NULL' : 'archived_at IS NULL')
			->order('name');

		$search = trim((string) $search);
		if ($search !== '') {
			$like = '%' . addcslashes($search, '%_\\') . '%';
			$selection->where('name LIKE ? OR ico LIKE ? OR dic LIKE ? OR email LIKE ? OR city LIKE ?', $like, $like, $like, $like, $like);
		}

		return $selection;
	}


	public function get(int $companyId, int $customerId): ?ActiveRow
	{
		return $this->database->table(self::Table)
			->where('company_id', $companyId)
			->where('id', $customerId)
			->fetch();
	}


	/**
	 * @param array<string, mixed> $data
	 * @throws DuplicateCustomerException
	 */
	public function create(int $companyId, array $data): int
	{
		try {
			$row = $this->database->table(self::Table)->insert(
				['company_id' => $companyId] + $this->normalize($data),
			);
		} catch (Nette\Database\UniqueConstraintViolationException $e) {
			throw new DuplicateCustomerException('Customer with this IČO already exists.', previous: $e);
		}

		$id = $row instanceof ActiveRow ? (int) $row['id'] : (int) $row;
		$this->log(null, $this->getOrFail($companyId, $id));
		return $id;
	}


	/**
	 * @param array<string, mixed> $data
	 * @throws DuplicateCustomerException
	 */
	public function update(int $companyId, int $customerId, array $data): void
	{
		$customer = $this->getOrFail($companyId, $customerId);
		$before = $customer->toArray();
		try {
			$customer->update($this->normalize($data));
		} catch (Nette\Database\UniqueConstraintViolationException $e) {
			throw new DuplicateCustomerException('Customer with this IČO already exists.', previous: $e);
		}
		$this->log($before, $customer);
	}


	public function setArchived(int $companyId, int $customerId, bool $archived): void
	{
		$customer = $this->getOrFail($companyId, $customerId);
		$before = $customer->toArray();
		$customer->update(['archived_at' => $archived ? new \DateTimeImmutable : null]);
		$this->log($before, $customer);
	}


	/** @param array<string, mixed>|null $before */
	private function log(?array $before, ActiveRow $customer): void
	{
		$this->auditLog->record('customer', (int) $customer['id'], (int) $customer['company_id'], $before, $customer->toArray(), (string) $customer['name']);
	}


	private function getOrFail(int $companyId, int $customerId): ActiveRow
	{
		return $this->get($companyId, $customerId)
			?? throw new Nette\InvalidStateException("Customer $customerId not found in company $companyId.");
	}


	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private function normalize(array $data): array
	{
		$data = SubjectNormalizer::normalize(array_intersect_key($data, array_flip(self::Columns)), '', 'delivery_');

		// No delivery street = no delivery address at all
		if (array_key_exists('delivery_street', $data) && $data['delivery_street'] === null) {
			foreach (['delivery_name', 'delivery_city', 'delivery_zip', 'delivery_country'] as $key) {
				$data[$key] = null;
			}
		}

		if (array_key_exists('due_days', $data) && $data['due_days'] !== null) {
			$data['due_days'] = (int) $data['due_days'];
		}

		return $data;
	}
}
