<?php declare(strict_types=1);

namespace App\Mcp;

use Nette\Utils\Json;
use Tracy\Debugger;


/**
 * MCP over Streamable HTTP, stateless JSON responses (spec 2025-06-18, older versions accepted).
 */
final class McpServer
{
	public const ProtocolVersions = ['2025-06-18', '2025-03-26', '2024-11-05'];

	private const ServerName = 'ucetnictvi';
	private const ServerVersion = '1.0.0';


	public function __construct(
		private readonly AccountingTools $tools,
	) {
	}


	/**
	 * @param mixed $message decoded JSON-RPC message
	 * @return array<string, mixed>|null response, null for notifications
	 */
	public function handle(mixed $message, McpContext $context): ?array
	{
		if (!is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0' || !is_string($message['method'] ?? null)) {
			return self::error($message['id'] ?? null, -32600, 'Invalid Request');
		}
		$id = $message['id'] ?? null;
		$params = is_array($message['params'] ?? null) ? $message['params'] : [];
		if (!array_key_exists('id', $message)) {
			return null; // notification (notifications/initialized, cancelled, …)
		}

		try {
			$result = match ($message['method']) {
				'initialize' => $this->initialize($params),
				'ping' => new \stdClass,
				'tools/list' => ['tools' => array_values(array_map(fn(Tool $t): array => $t->describe(), $this->tools->getTools($context)))],
				'tools/call' => $this->callTool($params, $context),
				'resources/list' => ['resources' => []],
				'prompts/list' => ['prompts' => []],
				default => throw new \DomainException('Method not found'),
			};
		} catch (\DomainException) {
			return self::error($id, -32601, 'Method not found: ' . $message['method']);
		} catch (\InvalidArgumentException $e) {
			return self::error($id, -32602, $e->getMessage());
		}

		return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
	}


	/**
	 * @param array<string, mixed> $params
	 * @return array<string, mixed>
	 */
	private function initialize(array $params): array
	{
		$requested = $params['protocolVersion'] ?? null;
		return [
			'protocolVersion' => in_array($requested, self::ProtocolVersions, true) ? $requested : self::ProtocolVersions[0],
			'capabilities' => ['tools' => ['listChanged' => false]],
			'serverInfo' => ['name' => self::ServerName, 'title' => 'Účetnictví', 'version' => self::ServerVersion],
			'instructions' => 'Účetnictví (fakturace) českých firem. Nejdřív zavolej list_companies; ostatní nástroje berou company_id '
				. '(lze vynechat, má-li uživatel jedinou společnost). Částky jsou v Kč, data ve formátu YYYY-MM-DD.',
		];
	}


	/**
	 * @param array<string, mixed> $params
	 * @return array<string, mixed>
	 */
	private function callTool(array $params, McpContext $context): array
	{
		$name = $params['name'] ?? null;
		$tool = is_string($name) ? ($this->tools->getTools($context)[$name] ?? null) : null;
		if ($tool === null) {
			throw new \InvalidArgumentException('Unknown tool: ' . (is_string($name) ? $name : '?'));
		}
		$arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

		try {
			$data = ($tool->handler)($arguments, $context);
		} catch (ToolException $e) {
			return ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true];
		} catch (\Throwable $e) {
			Debugger::log($e, Debugger::EXCEPTION);
			return ['content' => [['type' => 'text', 'text' => 'Interní chyba při provádění nástroje.']], 'isError' => true];
		}

		return [
			'content' => [['type' => 'text', 'text' => Json::encode($data, pretty: true)]],
			'structuredContent' => $data,
		];
	}


	/** @return array<string, mixed> */
	public static function error(mixed $id, int $code, string $message): array
	{
		return ['jsonrpc' => '2.0', 'id' => is_int($id) || is_string($id) ? $id : null, 'error' => ['code' => $code, 'message' => $message]];
	}
}
