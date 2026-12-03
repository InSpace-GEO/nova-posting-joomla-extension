<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Trigger;

\defined('_JEXEC') or die;

/**
 * Verifies posting-service's signed content.ready notification. A valid notification only asks
 * for a poll; it never proves that content exists or was published.
 *
 * Signature: X-Nova-Signature = "sha256=" + lowercase hex HMAC-SHA256(secret, timestamp + "." + raw body).
 */
final class WebhookVerifier
{
    public const DEFAULT_TOLERANCE_SECONDS = 300;

    public function __construct(
        private readonly string $secret,
        private readonly string $siteId,
        private readonly int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
    ) {
    }

    /** @return string|null null when valid, otherwise a short reason */
    public function verify(?string $timestampHeader, ?string $signatureHeader, string $rawBody, int $nowUnix): ?string
    {
        if ($this->secret === '') {
            return 'no_secret_configured';
        }
        if ($timestampHeader === null || !preg_match('/^\d{1,12}$/D', $timestampHeader)) {
            return 'bad_timestamp';
        }
        if (abs($nowUnix - (int) $timestampHeader) > $this->toleranceSeconds) {
            return 'stale_timestamp';
        }
        $expected = 'sha256=' . hash_hmac('sha256', $timestampHeader . '.' . $rawBody, $this->secret);
        if ($signatureHeader === null || !hash_equals($expected, $signatureHeader)) {
            return 'bad_signature';
        }
        try {
            $event = json_decode($rawBody, false, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return 'bad_body';
        }
        if (!is_object($event) || ($event->event ?? null) !== 'content.ready') {
            return 'unknown_event';
        }
        if (!is_string($event->site ?? null) || strtolower($event->site) !== strtolower($this->siteId)) {
            return 'wrong_site';
        }

        return null;
    }
}
