<?php declare(strict_types=1);

namespace App\Model\Company;

use Nette;
use Nette\Database\Table\ActiveRow;


/**
 * The company the logged-in user is currently working in.
 * Stored in session; membership is verified on every read, falls back to the user's first company.
 */
final class CurrentCompany
{
	private const SessionSection = 'currentCompany';

	private ?ActiveRow $company = null;
	private bool $loaded = false;


	public function __construct(
		private readonly Nette\Http\Session $session,
		private readonly Nette\Security\User $user,
		private readonly CompanyFacade $companyFacade,
	) {
	}


	public function get(): ?ActiveRow
	{
		if ($this->loaded) {
			return $this->company;
		}

		$this->loaded = true;
		$userId = $this->getUserId();
		if ($userId === null) {
			return null;
		}

		$storedId = $this->getSection()->get('id');
		$this->company = (is_int($storedId) ? $this->companyFacade->getForUser($storedId, $userId) : null)
			?? $this->companyFacade->findByUser($userId)->limit(1)->fetch();

		$this->getSection()->set('id', $this->company ? (int) $this->company['id'] : null);
		return $this->company;
	}


	public function getId(): ?int
	{
		$company = $this->get();
		return $company ? (int) $company['id'] : null;
	}


	/** Switches to the given company; returns false if the user is not its member. */
	public function switch(int $companyId): bool
	{
		$userId = $this->getUserId();
		$company = $userId === null ? null : $this->companyFacade->getForUser($companyId, $userId);
		if (!$company) {
			return false;
		}

		$this->getSection()->set('id', $companyId);
		$this->company = $company;
		$this->loaded = true;
		return true;
	}


	private function getUserId(): ?int
	{
		$id = $this->user->isLoggedIn() ? $this->user->getId() : null;
		return is_numeric($id) ? (int) $id : null;
	}


	private function getSection(): Nette\Http\SessionSection
	{
		return $this->session->getSection(self::SessionSection);
	}
}
