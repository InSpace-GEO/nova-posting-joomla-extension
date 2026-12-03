<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Layout;

\defined('_JEXEC') or die;

/** A layout sync that stopped. $reason is a short code; the message is shown to the administrator. */
final class SyncFailed extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }
}
