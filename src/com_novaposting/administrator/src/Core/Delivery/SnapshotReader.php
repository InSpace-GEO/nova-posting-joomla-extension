<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Delivery;

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Core\Contract\SchemaValidator;

/**
 * Turns exact snapshot bytes into a Snapshot, or explains why they cannot be used.
 *
 * Order matters: the ETag is checked on the raw bytes before anything is parsed, so a failure
 * there carries no trustworthy identity and must not be reported as an event.
 */
final class SnapshotReader
{
    public function __construct(private readonly SchemaValidator $validator)
    {
    }

    public static function etagOf(string $raw): string
    {
        return '"' . hash('sha256', $raw) . '"';
    }

    /**
     * @param array<string, mixed> $discovery the stored discovery record of this delivery
     *
     * @throws SnapshotRejected
     */
    public function read(string $raw, ?string $etagHeader, array $discovery, string $siteId): Snapshot
    {
        $etag = self::etagOf($raw);
        if ($etagHeader === null || !hash_equals($etag, $etagHeader)) {
            throw new SnapshotRejected('etag_mismatch', false);
        }
        try {
            $decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            throw new SnapshotRejected('invalid_delivery: body is not JSON', true);
        }
        $errors = $this->validator->validate('Delivery', $decoded);
        if ($errors !== []) {
            throw new SnapshotRejected('invalid_delivery: ' . implode('; ', array_slice($errors, 0, 5)), true);
        }
        if ($decoded->id !== $discovery['delivery_id']
            || $decoded->site_id !== $siteId
            || $decoded->content_item_version_id !== $discovery['content_item_version_id']
            || $decoded->source_sha256 !== $discovery['source_sha256']) {
            // Not reported: identity that disagrees with discovery cannot be trusted in an event.
            throw new SnapshotRejected('identity_mismatch', false);
        }
        $content = [];
        foreach (get_object_vars($decoded->content) as $key => $value) {
            $content[(string) $key] = $value;
        }

        return new Snapshot(
            $decoded->id,
            $decoded->site_id,
            $decoded->url_id,
            $decoded->url,
            $decoded->page_type_frontend,
            $decoded->language,
            $decoded->content_item_version_id,
            $decoded->version_number,
            $decoded->source_sha256,
            $decoded->publication_status ?? null,
            $decoded->configuration,
            $content,
            $etag,
        );
    }
}
