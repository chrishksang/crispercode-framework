<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Mcp;

use CrisperCode\Mcp\McpScope;
use CrisperCode\Mcp\McpToolDefinition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class McpToolDefinitionTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalid(): iterable
    {
        yield 'name' => [['name' => 'has space']];
        yield 'scope' => [['scope' => 'read write']];
        yield 'required argument without a schema' => [['required' => ['id']]];
        yield 'destructive and read-only' => [['destructive' => true, 'scope' => McpScope::READ]];
    }

    /**
     * @param array<string, mixed> $values
     */
    #[DataProvider('invalid')]
    public function testMistakesAreRefused(array $values): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new McpToolDefinition(...[...['name' => 'x', 'title' => 'X', 'description' => 'X.'], ...$values]);
    }

    public function testArgumentsArePlainAndComplete(): void
    {
        $definition = new McpToolDefinition('x', 'X', 'X.', [
            'limit' => ['type' => 'integer', 'default' => 20],
            'offset' => ['type' => 'integer', 'default' => 0],
            'label' => ['type' => ['string', 'null'], 'default' => 'all'],
            'range' => ['type' => 'object'],
            'other' => ['type' => 'string'],
        ]);
        $range = (object) ['from' => (object) ['year' => 2026]];

        $this->assertSame(
            ['limit' => 5, 'label' => null, 'range' => ['from' => ['year' => 2026]], 'offset' => 0],
            $definition->arguments(['limit' => 5.0, 'label' => null, 'range' => $range])
        );
    }
}
