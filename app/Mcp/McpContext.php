<?php declare(strict_types=1);

namespace App\Mcp;

use App\Model\Api\ApiTokenFacade;


/** Who calls the MCP server: user of the bearer token and its scope. */
final class McpContext
{
	public function __construct(
		public readonly int $userId,
		public readonly string $scope,
	) {
	}


	public function canWrite(): bool
	{
		return $this->scope === ApiTokenFacade::ScopeWrite;
	}
}
