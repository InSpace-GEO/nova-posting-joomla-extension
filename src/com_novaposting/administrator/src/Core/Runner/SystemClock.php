<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Runner;

\defined('_JEXEC') or die;

final class SystemClock implements Clock
{
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
