<?php declare(strict_types=1);

namespace App\Presentation\Mcp;

use App\Mcp\McpContext;
use App\Mcp\McpServer;
use App\Model\Api\ApiTokenFacade;
use App\Model\Audit\AuditActor;
use Nette;
use Nette\Application\Responses\JsonResponse;
use Nette\Http\IResponse;
use Nette\Utils\Json;


/**
 * MCP endpoint (Streamable HTTP, JSON responses only). Auth: "Authorization: Bearer <token>" from the user profile.
 */
final class McpPresenter extends Nette\Application\UI\Presenter
{
	public function __construct(
		private readonly McpServer $server,
		private readonly ApiTokenFacade $tokens,
		private readonly AuditActor $auditActor,
	) {
		parent::__construct();
	}


	public function actionDefault(): void
	{
		$request = $this->getHttpRequest();
		$response = $this->getHttpResponse();

		if (!$request->isMethod('POST')) {
			$response->setHeader('Allow', 'POST');
			$this->sendStatus(IResponse::S405_MethodNotAllowed, 'Use POST with JSON-RPC (Streamable HTTP, no SSE stream).');
		}

		// DNS rebinding protection: browsers send Origin; only our own origin is allowed
		$origin = $request->getHeader('Origin');
		if ($origin !== null && $origin !== $request->getUrl()->getHostUrl()) {
			$this->sendStatus(IResponse::S403_Forbidden, 'Origin not allowed.');
		}

		$auth = $request->getHeader('Authorization') ?? (is_string($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null) ? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] : '');
		$identity = preg_match('~^Bearer\s+(\S+)$~i', trim($auth), $m) ? $this->tokens->authenticate($m[1]) : null;
		if ($identity === null) {
			$response->setHeader('WWW-Authenticate', 'Bearer realm="mcp", error="invalid_token"');
			$this->sendStatus(IResponse::S401_Unauthorized, 'Missing or invalid token. Create one in the user profile.');
		}

		try {
			$message = Json::decode((string) $request->getRawBody(), forceArrays: true);
		} catch (Nette\Utils\JsonException) {
			$this->sendJson(McpServer::error(null, -32700, 'Parse error'));
		}
		if (is_array($message) && array_is_list($message)) {
			$this->sendJson(McpServer::error(null, -32600, 'Batch requests are not supported.'));
		}

		$this->auditActor->set($identity['userId'], AuditActor::SourceMcp);
		$result = $this->server->handle($message, new McpContext($identity['userId'], $identity['scope']));
		if ($result === null) {
			$response->setCode(IResponse::S202_Accepted);
			$response->setContentType('application/json');
			$this->terminate();
		}
		$this->sendResponse(new JsonResponse($result, 'application/json'));
	}


	private function sendStatus(int $code, string $message): never
	{
		$this->getHttpResponse()->setCode($code);
		$this->sendJson(['error' => $message]);
	}
}
