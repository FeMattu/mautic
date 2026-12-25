<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Service;

use Mcp\Schema\ToolAnnotations;

/**
 * A tool of the MCP server. Its description and parameters come from the
 * PHPDoc and signature of the handler method.
 */
final readonly class McpTool
{
    private function __construct(
        public string $name,
        public string $title,
        public \Closure $handler,
        public string $scope,
        public ToolAnnotations $annotations,
    ) {
    }

    public static function read(string $name, string $title, \Closure $handler, string $scope): self
    {
        return new self($name, $title, $handler, $scope, new ToolAnnotations(readOnlyHint: true, openWorldHint: false));
    }

    /**
     * @param bool                  $destructive The tool may replace or remove something
     * @param bool                  $idempotent  Calling it twice has the same result as once
     * @param bool                  $openWorld   The effect leaves Mautic, e.g. a message is sent
     */
    public static function write(string $name, string $title, \Closure $handler, string $scope, bool $destructive = false, bool $idempotent = false, bool $openWorld = false): self
    {
        return new self($name, $title, $handler, $scope, new ToolAnnotations(readOnlyHint: false, destructiveHint: $destructive, idempotentHint: $idempotent, openWorldHint: $openWorld));
    }
}
