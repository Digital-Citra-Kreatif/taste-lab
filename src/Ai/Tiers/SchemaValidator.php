<?php

declare(strict_types=1);

namespace TasteLab\Ai\Tiers;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\ObjectSchema;

/**
 * Validates decoded structured JSON outputs against a Laravel JsonSchema definition.
 */
final class SchemaValidator
{
    /**
     * @param  array<string, Type>|(callable(JsonSchema): array<string, Type>)  $schemaDefinition
     * @param  array<mixed>  $data
     * @return list<string> validation errors (empty if valid)
     */
    public static function validate(array|callable $schemaDefinition, array $data): array
    {
        if ($data === []) {
            return ['Response did not decode to a non-empty JSON object.'];
        }

        $factory = new JsonSchemaTypeFactory;
        $properties = is_callable($schemaDefinition) ? $schemaDefinition($factory) : $schemaDefinition;
        $jsonSchema = (new ObjectSchema($properties))->toSchema();

        $errors = [];
        self::validateNode($jsonSchema, $data, 'root', $errors);

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $errors
     */
    private static function validateNode(array $schema, mixed $value, string $path, array &$errors): void
    {
        $expectedType = $schema['type'] ?? null;

        if ($expectedType !== null && ! self::matchesType($expectedType, $value)) {
            $expectedLabel = is_array($expectedType) ? implode('|', $expectedType) : (string) $expectedType;
            $errors[] = "{$path}: expected {$expectedLabel}, got ".get_debug_type($value).'.';

            return;
        }

        if ($value === null) {
            return;
        }

        if (isset($schema['enum']) && is_array($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            $allowed = implode(', ', array_map(static fn (mixed $v): string => (string) $v, $schema['enum']));
            $errors[] = "{$path}: value must be one of [{$allowed}].";
        }

        if ((is_int($value) || is_float($value))) {
            if (isset($schema['minimum']) && is_numeric($schema['minimum']) && $value < $schema['minimum']) {
                $errors[] = "{$path}: must be >= {$schema['minimum']}.";
            }
            if (isset($schema['maximum']) && is_numeric($schema['maximum']) && $value > $schema['maximum']) {
                $errors[] = "{$path}: must be <= {$schema['maximum']}.";
            }
        }

        if (is_string($value)) {
            if (isset($schema['minLength']) && is_int($schema['minLength']) && mb_strlen($value) < $schema['minLength']) {
                $errors[] = "{$path}: length must be >= {$schema['minLength']}.";
            }
            if (isset($schema['maxLength']) && is_int($schema['maxLength']) && mb_strlen($value) > $schema['maxLength']) {
                $errors[] = "{$path}: length must be <= {$schema['maxLength']}.";
            }
        }

        if (self::allowsType($expectedType, 'object') && is_array($value)) {
            $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
            foreach ($required as $key) {
                if (is_string($key) && ! array_key_exists($key, $value)) {
                    $errors[] = "{$path}.{$key}: required field is missing.";
                }
            }

            $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            foreach ($properties as $propKey => $propSchema) {
                if (is_string($propKey) && is_array($propSchema) && array_key_exists($propKey, $value)) {
                    self::validateNode($propSchema, $value[$propKey], "{$path}.{$propKey}", $errors);
                }
            }

            if (($schema['additionalProperties'] ?? true) === false) {
                foreach (array_keys($value) as $actualKey) {
                    if (! array_key_exists((string) $actualKey, $properties)) {
                        $errors[] = "{$path}.{$actualKey}: unexpected property.";
                    }
                }
            }
        }

        if (self::allowsType($expectedType, 'array') && is_array($value)) {
            if (! array_is_list($value)) {
                $errors[] = "{$path}: expected JSON array list.";

                return;
            }

            if (isset($schema['minItems']) && is_int($schema['minItems']) && count($value) < $schema['minItems']) {
                $errors[] = "{$path}: must have at least {$schema['minItems']} item(s).";
            }
            if (isset($schema['maxItems']) && is_int($schema['maxItems']) && count($value) > $schema['maxItems']) {
                $errors[] = "{$path}: must have at most {$schema['maxItems']} item(s).";
            }

            if (is_array($schema['items'] ?? null)) {
                foreach ($value as $index => $item) {
                    self::validateNode($schema['items'], $item, "{$path}[{$index}]", $errors);
                }
            }
        }
    }

    /**
     * @param  string|array<int, string>  $expectedType
     */
    private static function matchesType(string|array $expectedType, mixed $value): bool
    {
        $types = is_array($expectedType) ? $expectedType : [$expectedType];

        foreach ($types as $type) {
            $matched = match ($type) {
                'null' => $value === null,
                'string' => is_string($value),
                'integer' => is_int($value),
                'number' => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'array' => is_array($value) && ($value === [] || array_is_list($value)),
                'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
                default => true,
            };

            if ($matched) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  string|array<int, string>|null  $expectedType
     */
    private static function allowsType(string|array|null $expectedType, string $target): bool
    {
        if ($expectedType === null) {
            return false;
        }

        $types = is_array($expectedType) ? $expectedType : [$expectedType];

        return in_array($target, $types, true);
    }
}
