<?php

declare(strict_types=1);

namespace TasteLab\Ai\Tiers;

use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;

/**
 * Promptable agent with a JSON schema definition for structured tier calls.
 */
class StructuredTierAgent implements Agent, HasStructuredOutput
{
    use Promptable;

    /**
     * @param  array<string, Type>|Closure(JsonSchema): array<string, Type>  $schemaDefinition
     */
    public function __construct(
        private readonly array|Closure $schemaDefinition,
        private readonly string $systemInstructions = '',
        private readonly int $timeoutSeconds = 60,
    ) {}

    public function instructions(): string
    {
        return $this->systemInstructions;
    }

    public function timeout(): int
    {
        return $this->timeoutSeconds;
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        if ($this->schemaDefinition instanceof Closure) {
            return ($this->schemaDefinition)($schema);
        }

        return $this->schemaDefinition;
    }
}
