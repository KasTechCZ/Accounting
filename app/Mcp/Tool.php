<?php declare(strict_types=1);

namespace App\Mcp;


/** One MCP tool; the handler returns data for structuredContent. */
final class Tool
{
	/**
	 * @param array<string, mixed> $inputSchema JSON Schema of arguments
	 * @param \Closure(array<string, mixed>, McpContext): array<string, mixed> $handler
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $title,
		public readonly string $description,
		public readonly array $inputSchema,
		public readonly bool $write,
		public readonly \Closure $handler,
		public readonly bool $destructive = false,
	) {
	}


	/** @return array<string, mixed> */
	public function describe(): array
	{
		return [
			'name' => $this->name,
			'title' => $this->title,
			'description' => $this->description,
			'inputSchema' => $this->inputSchema + ['type' => 'object'],
			'annotations' => [
				'title' => $this->title,
				'readOnlyHint' => !$this->write,
				'destructiveHint' => $this->destructive,
				'openWorldHint' => false,
			],
		];
	}
}
