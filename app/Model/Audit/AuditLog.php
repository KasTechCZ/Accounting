<?php declare(strict_types=1);

namespace App\Model\Audit;

use Nette;
use Nette\Database\Table\ActiveRow;
use Nette\Database\Table\Selection;
use Nette\Utils\Json;


/**
 * Append-only change log (diff of a record before / after).
 * @phpstan-type State array<string, mixed>
 */
final class AuditLog
{
	public const ActionCreate = 'create';
	public const ActionUpdate = 'update';
	public const ActionDelete = 'delete';

	public const Actions = [
		self::ActionCreate => 'vytvořeno',
		self::ActionUpdate => 'změněno',
		self::ActionDelete => 'smazáno',
	];

	public const Entities = [
		'company' => 'Společnost',
		'member' => 'Člen společnosti',
		'customer' => 'Zákazník',
		'order' => 'Objednávka',
		'invoice' => 'Faktura',
		'expense' => 'Náklad',
		'vehicle' => 'Vozidlo',
		'vehicle_rates' => 'Sazby náhrad',
		'trip' => 'Jízda',
		'user' => 'Uživatelský účet',
		'api_token' => 'MCP token',
	];

	/** Not worth logging (keys, technical timestamps). */
	private const Ignored = ['id', 'company_id', 'created_at', 'updated_at', 'last_used_at'];

	/** Logged only as "changed", never with the value. */
	private const Secret = ['password', 'token_hash'];

	private const Masked = '••••';

	/** @var array<int, ?string> */
	private array $userNames = [];


	public function __construct(
		private readonly Nette\Database\Explorer $database,
		private readonly AuditActor $actor,
	) {
	}


	/**
	 * Null $before = created, null $after = deleted.
	 * @param ?State $before
	 * @param ?State $after
	 */
	public function record(string $entity, ?int $entityId, ?int $companyId, ?array $before, ?array $after, ?string $label = null): void
	{
		$action = match (true) {
			$before === null => self::ActionCreate,
			$after === null => self::ActionDelete,
			default => self::ActionUpdate,
		};
		$changes = self::diff($before ?? [], $after ?? []);
		if ($action === self::ActionUpdate && !$changes) {
			return; // nothing changed
		}

		$userId = $this->actor->getUserId();
		$this->database->table('audit_log')->insert([
			'company_id' => $companyId,
			'user_id' => $userId,
			'user_name' => $userId !== null ? $this->userName($userId) : null,
			'source' => $this->actor->getSource(),
			'entity' => $entity,
			'entity_id' => $entityId,
			'label' => $label !== null ? mb_substr($label, 0, 255) : null,
			'action' => $action,
			'changes' => Json::encode((object) $changes),
		]);
	}


	/** @return Selection<ActiveRow> newest first */
	public function findByCompany(int $companyId, ?string $entity = null, ?int $userId = null): Selection
	{
		$selection = $this->database->table('audit_log')
			->where('company_id', $companyId)
			->order('id DESC');
		if ($entity !== null && isset(self::Entities[$entity])) {
			$selection->where('entity', $entity);
		}
		if ($userId !== null) {
			$selection->where('user_id', $userId);
		}
		return $selection;
	}


	/**
	 * History of one record, newest first.
	 * @param string|list<string> $entity
	 * @return Selection<ActiveRow>
	 */
	public function findByEntity(?int $companyId, string|array $entity, int $entityId): Selection
	{
		return $this->database->table('audit_log')
			->where('company_id', $companyId)
			->where('entity', $entity)
			->where('entity_id', $entityId)
			->order('id DESC');
	}


	/** @return Selection<ActiveRow> changes of the user's own account (profile, password, MCP token) */
	public function findForAccount(int $userId): Selection
	{
		return $this->database->table('audit_log')
			->where('company_id', null)
			->where('entity', ['user', 'api_token'])
			->where('entity_id', $userId)
			->order('id DESC');
	}


	/** @return array<int, string> user id => name of users who changed something in the company */
	public function getAuthors(int $companyId): array
	{
		$authors = [];
		$rows = $this->database->query(
			'SELECT DISTINCT user_id, user_name FROM audit_log WHERE company_id = ? AND user_id IS NOT NULL ORDER BY user_name',
			$companyId,
		);
		foreach ($rows as $row) {
			$authors[(int) $row['user_id']] = (string) $row['user_name'];
		}
		return $authors;
	}


	/** @return array<string, array{mixed, mixed}> field => [old, new] */
	public static function getChanges(ActiveRow $row): array
	{
		$changes = Json::decode((string) $row['changes'], forceArrays: true);
		return is_array($changes) ? $changes : [];
	}


	/**
	 * @param State $before
	 * @param State $after
	 * @return array<string, array{mixed, mixed}>
	 */
	public static function diff(array $before, array $after): array
	{
		$changes = [];
		foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
			if (in_array($key, self::Ignored, true)) {
				continue;
			}
			$old = self::normalize($before[$key] ?? null);
			$new = self::normalize($after[$key] ?? null);
			if ($old === $new) {
				continue;
			}
			if (in_array($key, self::Secret, true)) {
				$old = $old === null ? null : self::Masked;
				$new = $new === null ? null : self::Masked;
			}
			$changes[(string) $key] = [$old, $new];
		}
		return $changes;
	}


	/** One invoice/order item as a readable line, for diffs of the item list. */
	public static function itemLine(ActiveRow $item): string
	{
		$number = fn(mixed $value): string => rtrim(rtrim(number_format((float) $value, 4, ',', ' '), '0'), ',');
		return trim($item['description'] . ' – ' . $number($item['quantity']) . ' ' . $item['unit'])
			. ' × ' . $number($item['unit_price']) . ' (DPH ' . $number($item['vat_rate']) . ' %)';
	}


	private static function normalize(mixed $value): mixed
	{
		return match (true) {
			$value === null, $value === '', $value === [] => null,
			$value instanceof \DateTimeInterface => $value->format('H:i:s') === '00:00:00' ? $value->format('Y-m-d') : $value->format('Y-m-d H:i:s'),
			is_bool($value) => (int) $value,
			is_float($value) => round($value, 4),
			is_array($value) => array_map(self::normalize(...), $value),
			default => $value,
		};
	}


	private function userName(int $userId): ?string
	{
		if (!array_key_exists($userId, $this->userNames)) {
			$name = $this->database->table('users')->where('id', $userId)->fetchField('name');
			$this->userNames[$userId] = is_string($name) ? $name : null;
		}
		return $this->userNames[$userId];
	}
}
