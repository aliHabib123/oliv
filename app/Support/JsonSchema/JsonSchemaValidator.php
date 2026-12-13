<?php

namespace App\Support\JsonSchema;

use RuntimeException;
use stdClass;

/**
 * Minimal JSON Schema (draft 2020-12) validator for the contracts/ folder.
 * Used by the contract tests and, at runtime, by the Home screen editor to check
 * every save against contracts/sections (see App\Services\Home\SectionValidator).
 *
 * Supports only the keywords our contract schemas use. Any other keyword is
 * reported as an error, so a schema can never pass because a rule was
 * silently ignored. Replace with opis/json-schema if it gets added as a
 * dependency.
 *
 * Data and schemas must be decoded with json_decode($json, false) so that
 * JSON objects (stdClass) and arrays (PHP lists) stay distinguishable.
 */
class JsonSchemaValidator
{
    private const ANNOTATIONS = ['$schema', '$id', '$defs', '$comment', 'title', 'description', 'examples', 'default'];

    private const SUPPORTED = [
        '$ref', 'type', 'enum', 'const', 'properties', 'required', 'additionalProperties', 'propertyNames',
        'minProperties', 'dependentRequired', 'items', 'minItems', 'maxItems', 'uniqueItems', 'minLength',
        'maxLength', 'pattern', 'format', 'minimum', 'maximum', 'multipleOf', 'allOf', 'anyOf', 'oneOf', 'not',
        'if', 'then', 'else',
    ];

    /** @var array<string, stdClass> */
    private array $documents = [];

    /**
     * @param  string  $baseUri  e.g. https://contracts.yottocode.com/
     * @param  string  $baseDir  local folder that $baseUri maps to
     */
    public function __construct(private string $baseUri, private string $baseDir) {}

    /**
     * @return list<string> error messages; empty when valid
     */
    public function validate(mixed $data, string $schemaUri): array
    {
        $errors = [];
        $this->check($data, $this->load($schemaUri), $schemaUri, '$', $errors);

        return $errors;
    }

    /**
     * @return list<string> keywords in the schema tree that this validator does not support
     */
    public function unsupportedKeywords(string $schemaUri): array
    {
        $found = [];
        $walk = function (mixed $node, string $path) use (&$walk, &$found): void {
            if ($node instanceof stdClass) {
                foreach (get_object_vars($node) as $key => $value) {
                    if (! in_array($key, self::SUPPORTED, true) && ! in_array($key, self::ANNOTATIONS, true)) {
                        $found[] = "{$path}/{$key}";
                    }
                    if (in_array($key, ['properties', '$defs', 'dependentRequired'], true) && $value instanceof stdClass) {
                        foreach (get_object_vars($value) as $name => $sub) {
                            if ($key !== 'dependentRequired') {
                                $walk($sub, "{$path}/{$key}/{$name}");
                            }
                        }
                    } elseif (! in_array($key, ['enum', 'const', 'required', 'examples', 'default'], true)) {
                        $walk($value, "{$path}/{$key}");
                    }
                }
            } elseif (is_array($node)) {
                foreach ($node as $i => $item) {
                    $walk($item, "{$path}/{$i}");
                }
            }
        };
        $walk($this->load($schemaUri), $schemaUri.'#');

        return $found;
    }

    public function load(string $uri): stdClass
    {
        $uri = explode('#', $uri, 2)[0];
        if (isset($this->documents[$uri])) {
            return $this->documents[$uri];
        }
        if (! str_starts_with($uri, $this->baseUri)) {
            throw new RuntimeException("Schema outside contracts: {$uri}");
        }
        $path = $this->baseDir.'/'.substr($uri, strlen($this->baseUri));
        if (! is_file($path)) {
            throw new RuntimeException("Schema file not found for {$uri}: {$path}");
        }
        $doc = json_decode(file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
        if (($doc->{'$id'} ?? null) !== $uri) {
            throw new RuntimeException("\$id of {$path} must be {$uri}");
        }

        return $this->documents[$uri] = $doc;
    }

    /**
     * @param  list<string>  $errors
     */
    private function check(mixed $data, mixed $schema, string $base, string $path, array &$errors): void
    {
        if ($schema === true) {
            return;
        }
        if ($schema === false) {
            $errors[] = "{$path}: not allowed";

            return;
        }

        foreach (get_object_vars($schema) as $keyword => $rule) {
            if (in_array($keyword, self::ANNOTATIONS, true) || in_array($keyword, ['then', 'else'], true)) {
                continue;
            }
            match ($keyword) {
                '$ref' => $this->checkRef($data, $rule, $base, $path, $errors),
                'type' => $this->matchesType($data, (array) $rule)
                    || $errors[] = "{$path}: expected ".implode('|', (array) $rule).', got '.get_debug_type($data),
                'enum' => $this->inList($data, $rule) || $errors[] = "{$path}: must be one of ".json_encode($rule),
                'const' => $this->same($data, $rule) || $errors[] = "{$path}: must equal ".json_encode($rule),
                'allOf' => $this->checkAll($data, $rule, $base, $path, $errors),
                'anyOf' => $this->countMatches($data, $rule, $base, $path) > 0
                    || $errors[] = "{$path}: matches none of anyOf",
                'oneOf' => $this->countMatches($data, $rule, $base, $path) === 1
                    || $errors[] = "{$path}: must match exactly one of oneOf",
                'not' => $this->isValid($data, $rule, $base, $path) && $errors[] = "{$path}: must not match 'not'",
                'if' => $this->checkIf($data, $schema, $base, $path, $errors),
                default => $this->checkTyped($keyword, $data, $rule, $schema, $base, $path, $errors),
            };
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function checkTyped(string $keyword, mixed $data, mixed $rule, stdClass $schema, string $base, string $path, array &$errors): void
    {
        if (! in_array($keyword, self::SUPPORTED, true)) {
            $errors[] = "{$path}: unsupported schema keyword '{$keyword}'";

            return;
        }

        if ($data instanceof stdClass) {
            $props = get_object_vars($data);
            switch ($keyword) {
                case 'properties':
                    foreach (get_object_vars($rule) as $name => $sub) {
                        if (array_key_exists($name, $props)) {
                            $this->check($props[$name], $sub, $base, "{$path}.{$name}", $errors);
                        }
                    }
                    break;
                case 'required':
                    foreach ($rule as $name) {
                        array_key_exists($name, $props) || $errors[] = "{$path}: missing required '{$name}'";
                    }
                    break;
                case 'additionalProperties':
                    $known = isset($schema->properties) ? array_keys(get_object_vars($schema->properties)) : [];
                    foreach ($props as $name => $value) {
                        if (! in_array($name, $known, true)) {
                            $rule === false
                                ? $errors[] = "{$path}: unexpected property '{$name}'"
                                : $this->check($value, $rule, $base, "{$path}.{$name}", $errors);
                        }
                    }
                    break;
                case 'propertyNames':
                    foreach (array_keys($props) as $name) {
                        $this->check((string) $name, $rule, $base, "{$path}[key {$name}]", $errors);
                    }
                    break;
                case 'minProperties':
                    count($props) >= $rule || $errors[] = "{$path}: needs at least {$rule} properties";
                    break;
                case 'dependentRequired':
                    foreach (get_object_vars($rule) as $name => $needs) {
                        if (array_key_exists($name, $props)) {
                            foreach ($needs as $need) {
                                array_key_exists($need, $props) || $errors[] = "{$path}: '{$name}' requires '{$need}'";
                            }
                        }
                    }
                    break;
            }
        }

        if (is_array($data)) {
            switch ($keyword) {
                case 'items':
                    foreach ($data as $i => $item) {
                        $this->check($item, $rule, $base, "{$path}[{$i}]", $errors);
                    }
                    break;
                case 'minItems':
                    count($data) >= $rule || $errors[] = "{$path}: needs at least {$rule} items";
                    break;
                case 'maxItems':
                    count($data) <= $rule || $errors[] = "{$path}: allows at most {$rule} items";
                    break;
                case 'uniqueItems':
                    if ($rule) {
                        $encoded = array_map(fn ($v) => json_encode($v), $data);
                        count(array_unique($encoded)) === count($encoded) || $errors[] = "{$path}: items must be unique";
                    }
                    break;
            }
        }

        if (is_string($data)) {
            switch ($keyword) {
                case 'minLength':
                    mb_strlen($data) >= $rule || $errors[] = "{$path}: shorter than {$rule}";
                    break;
                case 'maxLength':
                    mb_strlen($data) <= $rule || $errors[] = "{$path}: longer than {$rule}";
                    break;
                case 'pattern':
                    preg_match('~'.str_replace('~', '\~', $rule).'~u', $data) === 1
                        || $errors[] = "{$path}: '{$data}' does not match {$rule}";
                    break;
                case 'format':
                    $this->matchesFormat($data, $rule) || $errors[] = "{$path}: '{$data}' is not a valid {$rule}";
                    break;
            }
        }

        if (is_int($data) || is_float($data)) {
            switch ($keyword) {
                case 'minimum':
                    $data >= $rule || $errors[] = "{$path}: below minimum {$rule}";
                    break;
                case 'maximum':
                    $data <= $rule || $errors[] = "{$path}: above maximum {$rule}";
                    break;
                case 'multipleOf':
                    fmod($data, $rule) == 0 || $errors[] = "{$path}: not a multiple of {$rule}";
                    break;
            }
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function checkRef(mixed $data, string $ref, string $base, string $path, array &$errors): void
    {
        [$uri, $pointer] = $this->resolve($ref, $base);
        $target = $this->load($uri);
        foreach (array_filter(explode('/', $pointer), fn ($p) => $p !== '') as $part) {
            $part = str_replace(['~1', '~0'], ['/', '~'], $part);
            $target = $target instanceof stdClass ? ($target->{$part} ?? null) : null;
            if ($target === null) {
                throw new RuntimeException("Unresolvable \$ref {$ref} from {$base}");
            }
        }
        $this->check($data, $target, $uri, $path, $errors);
    }

    /**
     * @return array{0: string, 1: string} absolute document uri and json pointer
     */
    private function resolve(string $ref, string $base): array
    {
        [$file, $pointer] = array_pad(explode('#', $ref, 2), 2, '');
        if ($file === '') {
            return [explode('#', $base, 2)[0], $pointer];
        }
        if (preg_match('~^https?://~', $file)) {
            return [$file, $pointer];
        }
        $baseDoc = explode('#', $base, 2)[0];
        $root = substr($baseDoc, 0, strpos($baseDoc, '/', strlen('https://')) + 1);
        $segments = explode('/', substr($baseDoc, strlen($root)));
        array_pop($segments);
        foreach (explode('/', $file) as $seg) {
            if ($seg === '..') {
                array_pop($segments);
            } elseif ($seg !== '.') {
                $segments[] = $seg;
            }
        }

        return [$root.implode('/', $segments), $pointer];
    }

    /**
     * @param  list<string>  $errors
     */
    private function checkIf(mixed $data, stdClass $schema, string $base, string $path, array &$errors): void
    {
        $branch = $this->isValid($data, $schema->if, $base, $path) ? ($schema->then ?? null) : ($schema->else ?? null);
        if ($branch !== null) {
            $this->check($data, $branch, $base, $path, $errors);
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function checkAll(mixed $data, array $schemas, string $base, string $path, array &$errors): void
    {
        foreach ($schemas as $sub) {
            $this->check($data, $sub, $base, $path, $errors);
        }
    }

    private function isValid(mixed $data, mixed $schema, string $base, string $path): bool
    {
        $errors = [];
        $this->check($data, $schema, $base, $path, $errors);

        return $errors === [];
    }

    private function countMatches(mixed $data, array $schemas, string $base, string $path): int
    {
        return count(array_filter($schemas, fn ($s) => $this->isValid($data, $s, $base, $path)));
    }

    private function matchesType(mixed $data, array $types): bool
    {
        foreach ($types as $type) {
            $ok = match ($type) {
                'object' => $data instanceof stdClass,
                'array' => is_array($data),
                'string' => is_string($data),
                'integer' => is_int($data) || (is_float($data) && floor($data) === $data),
                'number' => is_int($data) || is_float($data),
                'boolean' => is_bool($data),
                'null' => $data === null,
                default => throw new RuntimeException("Unknown type {$type}"),
            };
            if ($ok) {
                return true;
            }
        }

        return false;
    }

    private function matchesFormat(string $value, string $format): bool
    {
        return match ($format) {
            'uri' => filter_var($value, FILTER_VALIDATE_URL) !== false,
            'date-time' => preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $value) === 1
                && strtotime($value) !== false,
            default => throw new RuntimeException("Unsupported format {$format}"),
        };
    }

    private function inList(mixed $data, array $list): bool
    {
        foreach ($list as $candidate) {
            if ($this->same($data, $candidate)) {
                return true;
            }
        }

        return false;
    }

    private function same(mixed $a, mixed $b): bool
    {
        return json_encode($a) === json_encode($b);
    }
}
