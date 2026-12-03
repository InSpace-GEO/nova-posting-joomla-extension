<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Publish;

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Core\Delivery\Snapshot;

/** Picks the writer for a delivery by its page_type_frontend. */
final class WriterRegistry
{
    /** @param array<string, Writer> $byPageType keys are page_type_frontend values; '*' is the default */
    public function __construct(private readonly array $byPageType)
    {
    }

    public function for(Snapshot $snapshot): ?Writer
    {
        $type = $snapshot->pageTypeFrontend;
        if ($type !== null && isset($this->byPageType[$type])) {
            return $this->byPageType[$type];
        }

        return $this->byPageType['*'] ?? null;
    }
}
