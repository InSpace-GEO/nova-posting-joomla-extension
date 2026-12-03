<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Publish;

\defined('_JEXEC') or die;

final class WriteResult
{
    /** @param array<string, mixed>|null $publication optional ConnectorPublication report */
    public function __construct(
        public readonly int $targetId,
        public readonly string $publicationRef,
        public readonly \DateTimeImmutable $confirmedAt,
        public readonly ?array $publication,
    ) {
    }
}
