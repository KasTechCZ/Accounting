<?php declare(strict_types=1);

namespace App\Presentation\Audit;

use App\Model\Audit\AuditLog;
use App\Presentation\Accessory\CompanyScopedPresenter;
use Nette\Application\Attributes\Persistent;
use Nette\Utils\Paginator;


/**
 * Change log of the current company (who changed what and when).
 */
final class AuditPresenter extends CompanyScopedPresenter
{
	private const PerPage = 50;

	/** Detail page of each logged entity. */
	public const Links = [
		'company' => 'Company:edit',
		'member' => null,
		'customer' => 'Customer:edit',
		'order' => 'Order:detail',
		'invoice' => 'Invoice:detail',
		'expense' => 'Expense:edit',
		'vehicle' => 'Vehicle:edit',
		'vehicle_rates' => 'Vehicle:edit',
		'trip' => 'Trip:edit',
	];

	#[Persistent]
	public ?string $entity = null;

	#[Persistent]
	public ?int $author = null;


	public function renderDefault(int $page = 1): void
	{
		$entity = isset(AuditLog::Entities[$this->entity ?? '']) ? $this->entity : null;
		$entries = $this->auditLog->findByCompany($this->getCompanyId(), $entity, $this->author);

		$paginator = new Paginator;
		$paginator->setItemsPerPage(self::PerPage);
		$paginator->setItemCount($entries->count('*'));
		$paginator->setPage($page);

		$this->template->entries = $entries->limit($paginator->getLength(), $paginator->getOffset());
		$this->template->paginator = $paginator;
		$this->template->entities = array_diff_key(AuditLog::Entities, ['user' => true, 'api_token' => true]);
		$this->template->authors = $this->auditLog->getAuthors($this->getCompanyId());
		$this->template->selectedEntity = $entity;
		$this->template->selectedAuthor = $this->author;
		$this->template->links = self::Links;
	}
}
