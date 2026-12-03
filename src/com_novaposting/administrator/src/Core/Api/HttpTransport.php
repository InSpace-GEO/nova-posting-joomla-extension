<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Api;

\defined('_JEXEC') or die;

interface HttpTransport
{
    /**
     * @param array<string, string> $headers
     *
     * @throws TransportException when no HTTP response was received (DNS, TLS, timeout, reset)
     */
    public function send(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): HttpResponse;
}
