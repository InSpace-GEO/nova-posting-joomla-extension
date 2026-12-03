<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Api;

\defined('_JEXEC') or die;

/**
 * The three connector calls of posting-service's public contract (contract/external.openapi.yaml):
 * list deliveries, fetch one exact snapshot, post a lifecycle event. Responses are returned raw;
 * the runner classifies them and validates bodies against the contract schemas.
 */
final class PostingApi
{
    private const TIMEOUT_SECONDS = 20;

    public function __construct(
        private readonly HttpTransport $transport,
        private readonly string $baseUrl,
        private readonly string $siteId,
        private readonly string $token,
        private readonly string $pluginVersion,
    ) {
    }

    public function listDeliveries(?string $cursor, int $limit): HttpResponse
    {
        $query = ['limit' => (string) $limit];
        if ($cursor !== null) {
            $query['cursor'] = $cursor;
        }

        return $this->transport->send('GET', $this->siteUrl('/deliveries') . '?' . http_build_query($query), $this->headers(), null, self::TIMEOUT_SECONDS);
    }

    public function getDelivery(string $deliveryId): HttpResponse
    {
        return $this->transport->send('GET', $this->siteUrl('/deliveries/' . rawurlencode($deliveryId)), $this->headers(), null, self::TIMEOUT_SECONDS);
    }

    /** @param string $body the exact persisted event JSON; replays send the same bytes */
    public function postEvent(string $deliveryId, string $body): HttpResponse
    {
        $headers = $this->headers() + ['Content-Type' => 'application/json'];

        return $this->transport->send('POST', $this->siteUrl('/deliveries/' . rawurlencode($deliveryId) . '/events'), $headers, $body, self::TIMEOUT_SECONDS);
    }

    /**
     * Template and defaults configuration (V3 layout sync). $ifMatch is the quoted revision ETag;
     * $routes asks posting-service for the URL route list on template-defaults, which it sends
     * unasked only to WordPress.
     */
    public function configuration(string $method, string $suffix, ?string $body = null, ?string $ifMatch = null, bool $routes = false): HttpResponse
    {
        $headers = $this->headers();

        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }

        if ($ifMatch !== null) {
            $headers['If-Match'] = $ifMatch;
        }

        if ($routes) {
            $headers['X-Nova-Include-Template-Routes'] = '1';
        }

        return $this->transport->send($method, $this->siteUrl($suffix), $headers, $body, self::TIMEOUT_SECONDS);
    }

    private function siteUrl(string $suffix): string
    {
        return rtrim($this->baseUrl, '/') . '/v1/sites/' . rawurlencode($this->siteId) . $suffix;
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return [
            'Authorization' => 'Bearer ' . $this->token,
            'Accept' => 'application/json',
            'X-Nova-Plugin-Version' => $this->pluginVersion,
        ];
    }
}
