<?php declare(strict_types=1);

namespace App\Model;

use Nette;
use Nette\Database\Table\ActiveRow;
use Nette\Security\AuthenticationException;
use Nette\Security\IIdentity;
use Nette\Security\Passwords;
use Nette\Security\SimpleIdentity;


/**
 * Users: authentication by e-mail and password; identity is reloaded from DB on every request.
 */
final class UserFacade implements Nette\Security\Authenticator, Nette\Security\IdentityHandler
{
	public const PasswordMinLength = 8;

	private const Table = 'users';


	public function __construct(
		private readonly Nette\Database\Explorer $database,
		private readonly Passwords $passwords,
	) {
	}


	public function authenticate(string $username, string $password): SimpleIdentity
	{
		$row = $this->database->table(self::Table)
			->where('email', self::normalizeEmail($username))
			->fetch();

		// Same message for unknown e-mail and wrong password (no account enumeration)
		if (!$row || !$this->passwords->verify($password, (string) $row['password'])) {
			throw new AuthenticationException('Nesprávný e-mail nebo heslo.', self::InvalidCredential);
		}

		if ($this->passwords->needsRehash((string) $row['password'])) {
			$row->update(['password' => $this->passwords->hash($password)]);
		}

		return self::createIdentity($row);
	}


	public function sleepIdentity(IIdentity $identity): IIdentity
	{
		return $identity;
	}


	/** Null (= logged out) when the user is gone or the password changed meanwhile. */
	public function wakeupIdentity(IIdentity $identity): ?IIdentity
	{
		$row = $this->get((int) $identity->getId());
		$token = $identity instanceof SimpleIdentity ? ($identity->getData()['authToken'] ?? null) : null;
		return $row && $token === self::authToken($row) ? self::createIdentity($row) : null;
	}


	public function getIdentity(int $userId): SimpleIdentity
	{
		return self::createIdentity($this->get($userId) ?? throw new Nette\InvalidStateException("User $userId not found."));
	}


	public function get(int $userId): ?ActiveRow
	{
		return $this->database->table(self::Table)->get($userId);
	}


	/**
	 * @throws DuplicateEmailException
	 */
	public function add(string $email, string $name, string $password): int
	{
		Nette\Utils\Validators::assert($email, 'email');
		if (mb_strlen($password) < self::PasswordMinLength) {
			throw new Nette\InvalidArgumentException('Password is too short.');
		}

		try {
			$row = $this->database->table(self::Table)->insert([
				'email' => self::normalizeEmail($email),
				'name' => trim($name),
				'password' => $this->passwords->hash($password),
			]);
		} catch (Nette\Database\UniqueConstraintViolationException $e) {
			throw new DuplicateEmailException('E-mail is already registered.', previous: $e);
		}

		return $row instanceof ActiveRow ? (int) $row['id'] : (int) $row;
	}


	/** New e-mail (= login) needs the current password; throws Authentication/DuplicateEmail exception. */
	public function updateProfile(int $userId, string $name, string $email, ?string $currentPassword): void
	{
		$row = $this->get($userId) ?? throw new Nette\InvalidStateException("User $userId not found.");
		$email = self::normalizeEmail($email);
		Nette\Utils\Validators::assert($email, 'email');

		$values = ['name' => trim($name)];
		if ($email !== $row['email']) {
			$this->verifyPassword($row, (string) $currentPassword);
			$values['email'] = $email;
		}

		try {
			$row->update($values);
		} catch (Nette\Database\UniqueConstraintViolationException $e) {
			throw new DuplicateEmailException('E-mail is already registered.', previous: $e);
		}
	}


	/** @throws AuthenticationException wrong current password */
	public function changePassword(int $userId, string $currentPassword, string $newPassword): void
	{
		$row = $this->get($userId) ?? throw new Nette\InvalidStateException("User $userId not found.");
		$this->verifyPassword($row, $currentPassword);
		if (mb_strlen($newPassword) < self::PasswordMinLength) {
			throw new Nette\InvalidArgumentException('Password is too short.');
		}
		$row->update(['password' => $this->passwords->hash($newPassword)]);
	}


	private function verifyPassword(ActiveRow $row, string $password): void
	{
		if (!$this->passwords->verify($password, (string) $row['password'])) {
			throw new AuthenticationException('Současné heslo není správné.', self::InvalidCredential);
		}
	}


	private static function createIdentity(ActiveRow $row): SimpleIdentity
	{
		return new SimpleIdentity(
			(int) $row['id'],
			(string) $row['role'],
			['email' => (string) $row['email'], 'name' => (string) $row['name'], 'authToken' => self::authToken($row)],
		);
	}


	/** Changes whenever the password hash changes. */
	private static function authToken(ActiveRow $row): string
	{
		return substr(hash('sha256', (string) $row['password']), 0, 16);
	}


	private static function normalizeEmail(string $email): string
	{
		return mb_strtolower(trim($email));
	}
}
