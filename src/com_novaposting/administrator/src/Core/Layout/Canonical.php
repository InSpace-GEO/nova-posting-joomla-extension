<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Layout;

\defined('_JEXEC') or die;

/** Order-independent comparison of decoded JSON (objects compared by keys, lists by order). */
final class Canonical
{
    public static function of(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }

        if (!\is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map([self::class, 'of'], $value);
    }

    public static function equal(mixed $a, mixed $b): bool
    {
        return self::of($a) === self::of($b);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> the keys of $remote that $input has */
    public static function subset(array $remote, array $input): array
    {
        return array_intersect_key($remote, $input);
    }
}
