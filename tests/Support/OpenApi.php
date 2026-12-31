<?php

declare(strict_types=1);

namespace SimpleSigning\Tests\Support;

use DateTimeImmutable;
use LogicException;
use RuntimeException;
use Throwable;

/** The API's own description, which every call and answer in these tests is held against. */
final class OpenApi
{
    /** The keywords that are only words to a reader. */
    private const WORDS = ['description', 'example', 'examples', 'default', 'title', 'readOnly', 'writeOnly', 'deprecated'];

    /** @var array<string, mixed> */
    public readonly array $file;

    public function __construct()
    {
        $this->file = json_decode((string) file_get_contents(__DIR__.'/../openapi/v1.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array{0: string, 1: array<string, mixed>} the path as the description writes it, and the operation */
    public function operation(string $method, string $path): array
    {
        foreach ($this->file['paths'] as $template => $operations) {
            $pattern = '#^'.preg_replace('/\\\\\{[^}]+\\\\\}/', '[^/]+', preg_quote($template, '#')).'$#D';
            if (isset($operations[strtolower($method)]) && preg_match($pattern, $path)) {
                $operation = $operations[strtolower($method)];
                $operation['parameters'] = array_map($this->resolve(...), [
                    ...$operations['parameters'] ?? [],
                    ...$operation['parameters'] ?? [],
                ]);

                return [$template, $operation];
            }
        }
        throw new RuntimeException("The API has no {$method} {$path}");
    }

    /** @param array<string, mixed> $node @return array<string, mixed> */
    public function resolve(array $node): array
    {
        while (isset($node['$ref'])) {
            $found = $this->file;
            foreach (array_slice(explode('/', $node['$ref']), 1) as $step) {
                $found = $found[$step] ?? throw new LogicException("Nothing at {$node['$ref']}");
            }
            $node = $found;
        }

        return $node;
    }

    /**
     * What is wrong with a value, as `json_decode` gives it with objects as objects. A keyword this doesn't know is an
     * error rather than passed over, so a change to the description can't quietly stop being checked.
     *
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    public function problems(mixed $value, array $schema, string $at = '$'): array
    {
        $schema = $this->resolve($schema);
        $problems = [];
        foreach ($schema as $keyword => $rule) {
            $problem = match (true) {
                in_array($keyword, self::WORDS, true) => null,
                $keyword === 'type' => array_filter((array) $rule, fn ($type) => self::is($value, $type)) === []
                    ? 'is '.get_debug_type($value).', not '.implode(' or ', (array) $rule) : null,
                $keyword === 'enum' => in_array($value, $rule, true) ? null : 'is not one of '.json_encode($rule),
                $keyword === 'format' => is_string($value) && ! self::formatted($value, $rule) ? "is not a {$rule}" : null,
                $keyword === 'minLength' => is_string($value) && mb_strlen($value) < $rule ? "is shorter than {$rule}" : null,
                $keyword === 'maxLength' => is_string($value) && mb_strlen($value) > $rule ? "is longer than {$rule}" : null,
                $keyword === 'minimum' => is_numeric($value) && $value < $rule ? "is under {$rule}" : null,
                $keyword === 'maximum' => is_numeric($value) && $value > $rule ? "is over {$rule}" : null,
                $keyword === 'minItems' => is_array($value) && count($value) < $rule ? "has fewer than {$rule}" : null,
                $keyword === 'maxItems' => is_array($value) && count($value) > $rule ? "has more than {$rule}" : null,
                $keyword === 'minProperties' => is_object($value) && count((array) $value) < $rule ? "has fewer than {$rule}" : null,
                $keyword === 'required' => is_object($value) && ($missing = array_diff($rule, array_keys((array) $value))) !== []
                    ? 'has no '.implode(', ', $missing) : null,
                in_array($keyword, ['properties', 'additionalProperties', 'items', 'allOf', 'anyOf', 'oneOf'], true) => null,
                default => throw new LogicException("{$at}: these tests don't know the keyword {$keyword}"),
            };
            if ($problem !== null) {
                $problems[] = "{$at} {$problem}";
            }
        }

        foreach ($schema['allOf'] ?? [] as $part) {
            array_push($problems, ...$this->problems($value, $part, $at));
        }
        foreach (['oneOf', 'anyOf'] as $choice) {
            if (isset($schema[$choice])) {
                $fits = count(array_filter($schema[$choice], fn ($part) => $this->problems($value, $part, $at) === []));
                if ($fits === 0 || ($choice === 'oneOf' && $fits > 1)) {
                    $problems[] = "{$at} fits {$fits} of its shapes";
                }
            }
        }
        if (is_array($value) && isset($schema['items'])) {
            foreach ($value as $i => $item) {
                array_push($problems, ...$this->problems($item, $schema['items'], "{$at}[{$i}]"));
            }
        }
        if (is_object($value)) {
            foreach ((array) $value as $name => $item) {
                $rule = $schema['properties'][$name] ?? $schema['additionalProperties'] ?? true;
                if ($rule === false) {
                    $problems[] = "{$at}.{$name} is not in the description";
                } elseif (is_array($rule)) {
                    array_push($problems, ...$this->problems($item, $rule, "{$at}.{$name}"));
                }
            }
        }

        return $problems;
    }

    /**
     * The names in a value that its schema doesn't have: one we send that the API would drop, a misspelled one say.
     *
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    public function unknownNames(object $value, array $schema): array
    {
        return array_values(array_diff(array_keys((array) $value), array_keys($this->resolve($schema)['properties'] ?? [])));
    }

    private static function is(mixed $value, string $type): bool
    {
        return match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'null' => $value === null,
            'array' => is_array($value),
            'object' => is_object($value),
            default => throw new LogicException("An unknown type: {$type}"),
        };
    }

    private static function formatted(string $value, string $format): bool
    {
        try {
            return match ($format) {
                'date-time' => preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d+)?(Z|[+-]\d\d:\d\d)$/D', $value) === 1
                    && new DateTimeImmutable($value) instanceof DateTimeImmutable,
                'date' => preg_match('/^\d{4}-\d\d-\d\d$/D', $value) === 1,
                'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
                'uri' => is_string(parse_url($value, PHP_URL_SCHEME)),
                'binary' => true,
                default => throw new LogicException("These tests don't know the format {$format}"),
            };
        } catch (LogicException $e) {
            throw $e;
        } catch (Throwable) {
            return false;
        }
    }
}
