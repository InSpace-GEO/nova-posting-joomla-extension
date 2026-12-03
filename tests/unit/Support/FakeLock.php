<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Tests\Support;

use InSpace\Component\NovaPosting\Administrator\Core\Runner\Lock;

final class FakeLock implements Lock
{
    public bool $held = false;
    public bool $heldElsewhere = false;

    public function acquire(): bool
    {
        if ($this->heldElsewhere || $this->held) {
            return false;
        }
        $this->held = true;

        return true;
    }

    public function release(): void
    {
        $this->held = false;
    }
}
