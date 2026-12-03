<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Delivery;

\defined('_JEXEC') or die;

final class SnapshotRejected extends \RuntimeException
{
    /** @param bool $reportable whether a pull_failed event with this snapshot's identity may be sent */
    public function __construct(public readonly string $reason, public readonly bool $reportable)
    {
        parent::__construct($reason);
    }
}
