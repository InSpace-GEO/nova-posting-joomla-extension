<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Event;

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Core\Contract\SchemaValidator;
use InSpace\Component\NovaPosting\Administrator\Core\Contract\Uuid;

/**
 * Builds ConnectorEventInput bodies. A body is built once, validated, persisted, and then sent
 * byte-for-byte on every replay.
 */
final class EventBuilder
{
    public const RECEIVED = 'received_complete';
    public const PULL_FAILED = 'pull_failed';
    public const SUCCEEDED = 'publication_succeeded';
    public const FAILED = 'publication_failed';

    public function __construct(private readonly SchemaValidator $validator)
    {
    }

    /**
     * @param array{site_id: string, delivery_id: string, content_item_version_id: string, version_number: int, source_sha256: string, attempt_id: string, delivery_etag: string} $identity
     * @param array<string, mixed> $extra reason | published_at + publication_ref (+ publication)
     *
     * @return array{event_id: string, body: string}
     */
    public function build(string $kind, array $identity, array $extra): array
    {
        $eventId = Uuid::v4();
        $event = ['event_id' => $eventId, 'kind' => $kind] + $identity;
        if ($kind === self::PULL_FAILED || $kind === self::FAILED) {
            $event['reason'] = self::reason((string) ($extra['reason'] ?? 'unspecified'));
        } elseif ($kind === self::SUCCEEDED) {
            $event['published_at'] = $extra['published_at'];
            $event['publication_ref'] = mb_substr((string) $extra['publication_ref'], 0, 1024, 'UTF-8');
            if (!empty($extra['publication'])) {
                $withReport = $event + ['publication' => $extra['publication']];
                // The URL report is optional: one the contract would refuse is dropped, never the event.
                if ($this->validator->validate('ConnectorEventInput', self::decode(self::encode($withReport))) === []) {
                    $event = $withReport;
                }
            }
        }
        $body = self::encode($event);
        $errors = $this->validator->validate('ConnectorEventInput', self::decode($body));
        if ($errors !== []) {
            throw new \LogicException('event would violate the contract: ' . implode('; ', $errors));
        }

        return ['event_id' => $eventId, 'body' => $body];
    }

    public static function formatTime(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    /** Reasons are short, single-line and never carry content or secrets. */
    public static function reason(string $reason): string
    {
        $reason = trim(preg_replace('/\s+/u', ' ', $reason) ?? '');

        return $reason === '' ? 'unspecified' : mb_substr($reason, 0, 1024, 'UTF-8');
    }

    /** @param array<string, mixed> $event */
    private static function encode(array $event): string
    {
        return json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @return mixed */
    private static function decode(string $json)
    {
        return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
    }
}
