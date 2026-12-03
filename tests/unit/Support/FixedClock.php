<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Tests\Support;

use InSpace\Component\NovaPosting\Administrator\Core\Runner\Clock;

final class FixedClock implements Clock
{
    public \DateTimeImmutable $now;

    public function __construct(string $now = '2026-12-03 12:00:00')
    {
        $this->now = new \DateTimeImmutable($now, new \DateTimeZone('UTC'));
    }

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(int $seconds): void
    {
        $this->now = $this->now->modify('+' . $seconds . ' seconds');
    }
}
