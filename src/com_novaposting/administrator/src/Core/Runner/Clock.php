<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Runner;

\defined('_JEXEC') or die;

interface Clock
{
    public function now(): \DateTimeImmutable;
}
