<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Api;

\defined('_JEXEC') or die;

final class HttpResponse
{
    /** @param array<string, string> $headers lowercase header names; the last value wins */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
