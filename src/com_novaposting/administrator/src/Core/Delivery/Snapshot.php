<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Delivery;

\defined('_JEXEC') or die;

/** A fetched delivery whose bytes, ETag, schema and identity have been verified. */
final class Snapshot
{
    /** @param array<string, string|list<string>> $content */
    public function __construct(
        public readonly string $deliveryId,
        public readonly string $siteId,
        public readonly string $urlId,
        public readonly ?string $url,
        public readonly ?string $pageTypeFrontend,
        public readonly ?string $language,
        public readonly string $contentItemVersionId,
        public readonly int $versionNumber,
        public readonly string $sourceSha256,
        public readonly ?string $publicationStatus,
        public readonly ?\stdClass $configuration,
        public readonly array $content,
        public readonly string $etag,
    ) {
    }

    public function text(string $key): ?string
    {
        $value = $this->content[$key] ?? null;

        return is_string($value) ? $value : null;
    }
}
