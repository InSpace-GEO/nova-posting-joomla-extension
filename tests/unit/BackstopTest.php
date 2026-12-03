<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Tests;

use InSpace\Component\NovaPosting\Administrator\Core\Runner\PassRunner;
use InSpace\Component\NovaPosting\Administrator\Core\Runner\Settings;
use InSpace\Component\NovaPosting\Tests\Support\ArraySettings;
use InSpace\Component\NovaPosting\Tests\Support\InMemoryStore;
use InSpace\Component\NovaPosting\Administrator\Core\Trigger\Backstop;
use PHPUnit\Framework\TestCase;

final class BackstopTest extends TestCase
{
    private ArraySettings $settings;
    private InMemoryStore $store;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->settings = new ArraySettings([Settings::ENABLED => '1']);
        $this->store = new InMemoryStore();
        $this->now = new \DateTimeImmutable('2026-12-03 12:00:00', new \DateTimeZone('UTC'));
    }

    private function backstop(): Backstop
    {
        return new Backstop($this->settings, $this->store);
    }

    public function testAnIdleSiteMakesNoPass(): void
    {
        self::assertFalse($this->backstop()->isDue($this->now));
    }

    public function testAPendingWakeRunsAPass(): void
    {
        PassRunner::signalWake($this->settings);

        self::assertTrue($this->backstop()->isDue($this->now));
    }

    public function testADueRetryRunsAPassAndAFutureOneDoesNot(): void
    {
        $this->store->recordDiscovered('34567890-3456-4456-8456-34567890abcd', '1', str_repeat('a', 64), '2026-12-03T10:00:00Z', '2026-12-03 11:00:00');
        $this->store->updateDelivery('34567890-3456-4456-8456-34567890abcd', ['next_try_at' => '2026-12-03 12:05:00']);
        self::assertFalse($this->backstop()->isDue($this->now));

        self::assertTrue($this->backstop()->isDue($this->now->modify('+5 minutes')));
    }

    public function testHeldWorkDoesNotRunAPass(): void
    {
        $this->store->recordDiscovered('34567890-3456-4456-8456-34567890abcd', '1', str_repeat('a', 64), '2026-12-03T10:00:00Z', '2026-12-03 11:00:00');
        $this->store->updateDelivery('34567890-3456-4456-8456-34567890abcd', ['state' => 'held']);

        self::assertFalse($this->backstop()->isDue($this->now));
    }

    public function testNotWhilePausedAndNotWhenDisabled(): void
    {
        PassRunner::signalWake($this->settings);
        $this->settings->set(Settings::PAUSED_UNTIL, '2026-12-03 12:10:00');
        self::assertFalse($this->backstop()->isDue($this->now->modify('+5 minutes')));
        self::assertTrue($this->backstop()->isDue($this->now->modify('+11 minutes')));

        $this->settings->set(Settings::PAUSED_UNTIL, null);
        $this->settings->set(Settings::ENABLED, '0');
        self::assertFalse($this->backstop()->isDue($this->now->modify('+5 minutes')));
    }
}
