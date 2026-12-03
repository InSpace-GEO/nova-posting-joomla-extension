<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Publish;

\defined('_JEXEC') or die;

final class Reconciled
{
    private function __construct(public readonly string $kind, public readonly ?WriteResult $result)
    {
    }

    /** The native object carries our witness: the write committed. */
    public static function committed(WriteResult $result): self
    {
        return new self('committed', $result);
    }

    /** The native object shows the write did not happen: writing again is safe. */
    public static function notApplied(): self
    {
        return new self('not_applied', null);
    }

    /** Neither can be shown: a person must look. */
    public static function unknown(): self
    {
        return new self('unknown', null);
    }
}
