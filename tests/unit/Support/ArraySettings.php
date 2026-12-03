<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Tests\Support;

use InSpace\Component\NovaPosting\Administrator\Core\Runner\Settings;

final class ArraySettings implements Settings
{
    /** @param array<string, string> $values */
    public function __construct(public array $values = [])
    {
    }

    public function get(string $key): ?string
    {
        return $this->values[$key] ?? null;
    }

    public function set(string $key, ?string $value): void
    {
        if ($value === null) {
            unset($this->values[$key]);
        } else {
            $this->values[$key] = $value;
        }
    }
}
