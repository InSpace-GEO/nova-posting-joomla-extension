<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Runner;

\defined('_JEXEC') or die;

/** Ends the whole pass: the credential was refused, or posting-service asked us to back off. */
final class StopPass extends \RuntimeException
{
}
