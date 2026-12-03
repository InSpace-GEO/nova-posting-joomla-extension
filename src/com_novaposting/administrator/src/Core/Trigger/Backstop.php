<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Trigger;

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Core\Runner\PassRunner;
use InSpace\Component\NovaPosting\Administrator\Core\Runner\Settings;
use InSpace\Component\NovaPosting\Administrator\Core\Store\Store;

/**
 * The backstop, the counterpart of the WordPress plugin's single WP-cron event: the Scheduled
 * Tasks routine runs a pass only while work is pending (a wake whose discovery has not finished,
 * or a delivery whose retry is due). An idle site makes no request to posting-service; new work
 * arrives through the content.ready webhook or the status page's "Check deliveries".
 */
final class Backstop
{
    public function __construct(private readonly Settings $settings, private readonly Store $store)
    {
    }

    public function isDue(\DateTimeImmutable $now): bool
    {
        if ($this->settings->get(Settings::ENABLED) !== '1') {
            return false;
        }

        $stamp = $now->format('Y-m-d H:i:s');
        $pausedUntil = $this->settings->get(Settings::PAUSED_UNTIL);

        if ($pausedUntil !== null && $pausedUntil > $stamp) {
            return false;
        }

        return PassRunner::wakePending($this->settings) || $this->store->hasDue($stamp);
    }
}
