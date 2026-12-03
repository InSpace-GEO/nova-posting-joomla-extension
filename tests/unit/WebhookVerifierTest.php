<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Tests;

use InSpace\Component\NovaPosting\Administrator\Core\Trigger\WebhookVerifier;
use PHPUnit\Framework\TestCase;

final class WebhookVerifierTest extends TestCase
{
    private const SITE = '23456789-2345-4345-8345-23456789abcd';
    private const NOW = 1764763200;

    private function sign(string $timestamp, string $body, string $secret = 'whsec'): string
    {
        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    private function body(string $site = self::SITE, string $event = 'content.ready'): string
    {
        return json_encode(['event' => $event, 'content_id' => '10041', 'site' => $site, 'version' => 1]);
    }

    public function testAcceptsAValidNotification(): void
    {
        $body = $this->body();
        $ts = (string) self::NOW;

        self::assertNull((new WebhookVerifier('whsec', self::SITE))->verify($ts, $this->sign($ts, $body), $body, self::NOW + 10));
    }

    public function testRejections(): void
    {
        $verifier = new WebhookVerifier('whsec', self::SITE);
        $body = $this->body();
        $ts = (string) self::NOW;

        self::assertSame('stale_timestamp', $verifier->verify($ts, $this->sign($ts, $body), $body, self::NOW + 301));
        self::assertSame('bad_signature', $verifier->verify($ts, $this->sign($ts, $body, 'other'), $body, self::NOW));
        self::assertSame('bad_signature', $verifier->verify($ts, $this->sign($ts, $body), $body . ' ', self::NOW));
        self::assertSame('bad_timestamp', $verifier->verify('abc', $this->sign('abc', $body), $body, self::NOW));
        $wrongSite = $this->body('33456789-2345-4345-8345-23456789abcd');
        self::assertSame('wrong_site', $verifier->verify($ts, $this->sign($ts, $wrongSite), $wrongSite, self::NOW));
        $otherEvent = $this->body(self::SITE, 'content.deleted');
        self::assertSame('unknown_event', $verifier->verify($ts, $this->sign($ts, $otherEvent), $otherEvent, self::NOW));
        self::assertSame('no_secret_configured', (new WebhookVerifier('', self::SITE))->verify($ts, $this->sign($ts, $body, ''), $body, self::NOW));
    }
}
