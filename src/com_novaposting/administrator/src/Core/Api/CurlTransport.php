<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Api;

\defined('_JEXEC') or die;

/**
 * HTTPS-only cURL transport. Never follows redirects, never asks for compressed bodies (the
 * snapshot ETag is the SHA-256 of the exact body bytes) and never logs headers (they carry the token).
 */
final class CurlTransport implements HttpTransport
{
    private const MAX_BODY_BYTES = 16 * 1024 * 1024;

    /** @param bool $allowHttp Docker test sites only (see RunnerFactory::allowHttp) */
    public function __construct(private readonly bool $allowHttp = false)
    {
    }

    public function send(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): HttpResponse
    {
        $https = strncmp($url, 'https://', 8) === 0;
        if (!$https && !($this->allowHttp && strncmp($url, 'http://', 7) === 0)) {
            throw new TransportException('only https URLs are allowed');
        }
        $handle = curl_init($url);
        if ($handle === false) {
            throw new TransportException('curl_init failed');
        }
        $responseHeaders = [];
        $received = '';
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => $https ? CURLPROTO_HTTPS : CURLPROTO_HTTP,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeoutSeconds),
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                } elseif (preg_match('#^HTTP/#', $line)) {
                    $responseHeaders = [];
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$received): int {
                if (strlen($received) + strlen($chunk) > self::MAX_BODY_BYTES) {
                    return 0;
                }
                $received .= $chunk;

                return strlen($chunk);
            },
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_errno($handle);
        curl_close($handle);
        if ($ok === false || $error !== 0 || $status === 0) {
            throw new TransportException('request failed (curl error ' . $error . ')');
        }

        return new HttpResponse($status, $responseHeaders, $received);
    }
}
