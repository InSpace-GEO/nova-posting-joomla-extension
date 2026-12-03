<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Publish;

\defined('_JEXEC') or die;

/** The delivery cannot be written and nothing was changed; reported as publication_failed. */
final class ConfirmedFailure extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
