<?php
/**
 * Validates decoded JSON against the connector schemas extracted from posting-service's
 * external OpenAPI file (schemas/contract.json).
 *
 * Supports exactly the keywords that file uses (scripts/extract-schemas.py prints them):
 * $ref, type, nullable, required, properties, additionalProperties, propertyNames, items,
 * uniqueItems, minItems, maxItems, enum, const, oneOf, pattern, format (uuid, date-time), minLength,
 * maxLength, minimum, maximum. An unknown keyword fails closed so a contract update cannot silently
 * weaken validation.
 */

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Contract;

\defined('_JEXEC') or die;

final class SchemaValidator
{
    private const PREFIX = '#/components/schemas/';
    private const ANNOTATIONS = ['description' => true, 'example' => true, 'title' => true];

    /** @var array<string, array<string, mixed>> */
    private array $schemas;

    /** @param array<string, array<string, mixed>> $schemas */
    public function __construct(array $schemas)
    {
        $this->schemas = $schemas;
    }

    public static function fromFile(string $path): self
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException('contract schema file unreadable');
        }
        $document = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        return new self($document['components']['schemas']);
    }

    /**
     * @param mixed $value decoded with json_decode($raw, false) so objects stay objects
     *
     * @return list<string> violations; empty when valid
     */
    public function validate(string $schemaName, $value): array
    {
        $errors = [];
        $this->check(['$ref' => self::PREFIX . $schemaName], $value, '$', $errors);

        return $errors;
    }

    /**
     * @param array<string, mixed> $schema
     * @param mixed $value
     * @param list<string> $errors
     */
    private function check(array $schema, $value, string $path, array &$errors): void
    {
        if (isset($schema['$ref'])) {
            $ref = $schema['$ref'];
            if (!is_string($ref) || strpos($ref, self::PREFIX) !== 0 || !isset($this->schemas[substr($ref, strlen(self::PREFIX))])) {
                $errors[] = $path . ': unresolvable $ref';

                return;
            }
            $this->check($this->schemas[substr($ref, strlen(self::PREFIX))], $value, $path, $errors);

            return;
        }

        foreach (array_keys($schema) as $keyword) {
            if (!isset(self::ANNOTATIONS[$keyword]) && !in_array($keyword, self::KEYWORDS, true)) {
                $errors[] = $path . ': unsupported schema keyword ' . $keyword;

                return;
            }
        }

        if ($value === null) {
            if (!empty($schema['nullable']) || (isset($schema['enum']) && in_array(null, $schema['enum'], true))) {
                return;
            }
            if (isset($schema['type']) || isset($schema['oneOf']) || isset($schema['enum']) || isset($schema['const'])) {
                $errors[] = $path . ': must not be null';

                return;
            }
        }

        if (isset($schema['oneOf'])) {
            $matches = 0;
            foreach ($schema['oneOf'] as $option) {
                $optionErrors = [];
                $this->check($option, $value, $path, $optionErrors);
                if ($optionErrors === []) {
                    ++$matches;
                }
            }
            if ($matches !== 1) {
                $errors[] = $path . ': must match exactly one schema in oneOf (matched ' . $matches . ')';
            }
        }

        if (isset($schema['type']) && !$this->hasType($value, $schema['type'])) {
            $errors[] = $path . ': must be of type ' . $schema['type'];

            return;
        }

        if (array_key_exists('const', $schema) && $value !== $schema['const']) {
            $errors[] = $path . ': must equal the constant';
        }
        if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            $errors[] = $path . ': must be one of the allowed values';
        }

        if (is_string($value)) {
            $this->checkString($schema, $value, $path, $errors);
        } elseif (is_int($value) || is_float($value)) {
            if (isset($schema['minimum']) && $value < $schema['minimum']) {
                $errors[] = $path . ': below minimum';
            }
            if (isset($schema['maximum']) && $value > $schema['maximum']) {
                $errors[] = $path . ': above maximum';
            }
        } elseif (is_array($value)) {
            $this->checkArray($schema, $value, $path, $errors);
        } elseif ($value instanceof \stdClass) {
            $this->checkObject($schema, $value, $path, $errors);
        }
    }

    private const KEYWORDS = [
        'type', 'nullable', 'required', 'properties', 'additionalProperties', 'propertyNames', 'items',
        'uniqueItems', 'minItems', 'maxItems', 'enum', 'const', 'oneOf', 'pattern', 'format', 'minLength', 'maxLength',
        'minimum', 'maximum',
    ];

    /** @param mixed $value */
    private function hasType($value, string $type): bool
    {
        switch ($type) {
            case 'object':
                return $value instanceof \stdClass;
            case 'array':
                return is_array($value) && array_is_list($value);
            case 'string':
                return is_string($value);
            case 'integer':
                return is_int($value);
            case 'number':
                return is_int($value) || is_float($value);
            case 'boolean':
                return is_bool($value);
            default:
                return false;
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<string> $errors
     */
    private function checkString(array $schema, string $value, string $path, array &$errors): void
    {
        $length = mb_strlen($value, 'UTF-8');
        if (isset($schema['minLength']) && $length < $schema['minLength']) {
            $errors[] = $path . ': shorter than minLength';
        }
        if (isset($schema['maxLength']) && $length > $schema['maxLength']) {
            $errors[] = $path . ': longer than maxLength';
        }
        if (isset($schema['pattern']) && !self::matches($schema['pattern'], $value)) {
            $errors[] = $path . ': does not match pattern';
        }
        if (isset($schema['format'])) {
            if ($schema['format'] === 'uuid' && !Uuid::isValid($value)) {
                $errors[] = $path . ': must be a uuid';
            } elseif ($schema['format'] === 'date-time' && !self::isDateTime($value)) {
                $errors[] = $path . ': must be an RFC 3339 date-time';
            } elseif (!in_array($schema['format'], ['uuid', 'date-time'], true)) {
                $errors[] = $path . ': unsupported format ' . $schema['format'];
            }
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<int, mixed> $value
     * @param list<string> $errors
     */
    private function checkArray(array $schema, array $value, string $path, array &$errors): void
    {
        if (isset($schema['items'])) {
            foreach ($value as $index => $item) {
                $this->check($schema['items'], $item, $path . '[' . $index . ']', $errors);
            }
        }
        if (isset($schema['minItems']) && \count($value) < $schema['minItems']) {
            $errors[] = $path . ': fewer items than minItems';
        }

        if (isset($schema['maxItems']) && \count($value) > $schema['maxItems']) {
            $errors[] = $path . ': more items than maxItems';
        }

        if (!empty($schema['uniqueItems'])) {
            $seen = [];
            foreach ($value as $item) {
                $key = json_encode($item);
                if (isset($seen[$key])) {
                    $errors[] = $path . ': items must be unique';
                    break;
                }
                $seen[$key] = true;
            }
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<string> $errors
     */
    private function checkObject(array $schema, \stdClass $value, string $path, array &$errors): void
    {
        $properties = $schema['properties'] ?? [];
        foreach ($schema['required'] ?? [] as $name) {
            if (!property_exists($value, $name)) {
                $errors[] = $path . ': missing required property ' . $name;
            }
        }
        foreach (get_object_vars($value) as $name => $item) {
            $name = (string) $name;
            if (isset($schema['propertyNames'])) {
                $this->check($schema['propertyNames'] + ['type' => 'string'], $name, $path . '{' . $name . '}', $errors);
            }
            if (isset($properties[$name])) {
                $this->check($properties[$name], $item, $path . '.' . $name, $errors);
                continue;
            }
            $additional = $schema['additionalProperties'] ?? true;
            if ($additional === false) {
                $errors[] = $path . ': unexpected property ' . $name;
            } elseif (is_array($additional)) {
                $this->check($additional, $item, $path . '.' . $name, $errors);
            }
        }
    }

    public static function matches(string $pattern, string $value): bool
    {
        $result = preg_match('/' . str_replace('/', '\\/', $pattern) . '/uD', $value);
        if ($result === false) {
            throw new \RuntimeException('invalid schema pattern');
        }

        return $result === 1;
    }

    public static function isDateTime(string $value): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})[Tt](\d{2}):(\d{2}):(\d{2})(\.\d+)?([Zz]|[+-](\d{2}):(\d{2}))$/D', $value, $m)) {
            return false;
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return false;
        }
        if ((int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 60) {
            return false;
        }

        return !isset($m[9]) || ((int) $m[9] <= 23 && (int) $m[10] <= 59);
    }
}
