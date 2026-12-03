<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Runner;

\defined('_JEXEC') or die;

/** One runner per site at a time. Acquire never waits. */
interface Lock
{
    public function acquire(): bool;

    public function release(): void;
}
