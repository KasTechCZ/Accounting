<?php declare(strict_types=1);

namespace App\Model;

use Nette;
use Nette\Security\AuthenticationException;
use Nette\Security\Passwords;
use Nette\Security\SimpleIdentity;


/**
 * Manages users and authenticates them by e-mail and password.
 */
final class UserFacade implements Nette\Security\Authenticator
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

		return new SimpleIdentity(
			(int) $row['id'],
			(string) $row['role'],
			['email' => (string) $row['email'], 'name' => (string) $row['name']],
		);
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

		return $row instanceof Nette\Database\Table\ActiveRow ? (int) $row['id'] : (int) $row;
	}


	private static function normalizeEmail(string $email): string
	{
		return mb_strtolower(trim($email));
	}
}
