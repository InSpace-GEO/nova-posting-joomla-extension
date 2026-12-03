<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Tests\Support;

use InSpace\Component\NovaPosting\Administrator\Core\Api\HttpResponse;
use InSpace\Component\NovaPosting\Administrator\Core\Api\HttpTransport;
use InSpace\Component\NovaPosting\Administrator\Core\Api\TransportException;

/**
 * An in-process posting-service speaking the public connector contract: a feed with numeric
 * checkpoints, exact snapshot bytes with ETag and attempt headers, and event acceptance with the
 * replay / conflict rules. Tests script failures with fail().
 */
final class FakePostingService implements HttpTransport
{
    public const BASE = 'https://posting.test';
    public const SITE = '23456789-2345-4345-8345-23456789abcd';

    /** @var list<array{seq: int, id: string}> */
    private array $feed = [];
    private int $seq = 100;
    /** @var array<string, array{body: string, attempt: ?string, cvid: string, sha: string, status: int, error: ?string}> */
    public array $deliveries = [];
    /** @var array<string, array{body: string, response: string}> accepted events by event_id */
    public array $accepted = [];
    /** @var list<array{method: string, path: string, body: ?string}> */
    public array $requests = [];
    /** @var list<array{match: string, response: HttpResponse|TransportException|null}> */
    private array $scripted = [];

    /** @param array<string, mixed> $overrides */
    public function addDelivery(string $id, string $cvid, array $overrides = [], ?string $attempt = 'a0000000-0000-4000-8000-000000000001'): string
    {
        $sha = hash('sha256', 'source-' . $id);
        $delivery = $overrides + [
            'id' => $id,
            'site_id' => self::SITE,
            'client_id' => '1',
            'domain_id' => '1',
            'url_id' => '1001',
            'url' => '/blog/category/example-post',
            'page_type_frontend' => 'informative',
            'language' => 'nl-NL',
            'content_item_id' => '9001',
            'content_item_version_id' => $cvid,
            'version_number' => 1,
            'source_sha256' => $sha,
            'publication_status' => 'draft',
            'configuration' => null,
            'content' => ['title' => 'Example post', 'h1' => 'Example post', 'content' => '<h1>Example post</h1><p>Text</p>'],
        ];
        $body = json_encode($delivery, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->deliveries[$id] = ['body' => $body, 'attempt' => $attempt, 'cvid' => $cvid, 'sha' => $delivery['source_sha256'], 'status' => 200, 'error' => null];
        $this->announce($id);

        return $body;
    }

    /** Put the delivery in the feed again (a new attempt, or a resume). */
    public function announce(string $id, ?string $newAttempt = null): void
    {
        if ($newAttempt !== null) {
            $this->deliveries[$id]['attempt'] = $newAttempt;
        }
        $this->feed[] = ['seq' => ++$this->seq, 'id' => $id];
    }

    /** Next request whose "METHOD path" contains $match gets this response (or exception) instead. */
    public function fail(string $match, HttpResponse|TransportException $response): void
    {
        $this->scripted[] = ['match' => $match, 'response' => $response];
    }

    public function send(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): HttpResponse
    {
        $path = substr($url, strlen(self::BASE));
        $this->requests[] = ['method' => $method, 'path' => $path, 'body' => $body];
        foreach ($this->scripted as $index => $script) {
            if (str_contains($method . ' ' . $path, $script['match'])) {
                unset($this->scripted[$index]);
                $this->scripted = array_values($this->scripted);
                if ($script['response'] instanceof TransportException) {
                    throw $script['response'];
                }

                return $script['response'];
            }
        }
        if (($headers['Authorization'] ?? '') !== 'Bearer nova_pk_test') {
            return self::json(401, ['error' => ['code' => 'unauthorized']]);
        }
        $prefix = '/v1/sites/' . self::SITE . '/deliveries';
        if ($method === 'GET' && preg_match('#^' . preg_quote($prefix, '#') . '\?(.*)$#', $path, $m)) {
            parse_str($m[1], $query);

            return $this->list(isset($query['cursor']) ? (int) $query['cursor'] : null, (int) $query['limit']);
        }
        if ($method === 'GET' && preg_match('#^' . preg_quote($prefix, '#') . '/([0-9a-f-]{36})$#', $path, $m)) {
            return $this->get($m[1]);
        }
        if ($method === 'POST' && preg_match('#^' . preg_quote($prefix, '#') . '/([0-9a-f-]{36})/events$#', $path, $m)) {
            return $this->event($m[1], (string) $body);
        }

        return self::json(404, ['error' => ['code' => 'not_found']]);
    }

    private function list(?int $cursor, int $limit): HttpResponse
    {
        $items = [];
        $last = null;
        foreach ($this->feed as $entry) {
            if ($cursor !== null && $entry['seq'] <= $cursor) {
                continue;
            }
            $delivery = $this->deliveries[$entry['id']];
            $items[] = ['id' => $entry['id'], 'content_item_version_id' => $delivery['cvid'], 'source_sha256' => $delivery['sha'], 'created_at' => '2026-12-03T10:00:00.000Z'];
            $last = $entry['seq'];
            if (count($items) === $limit) {
                break;
            }
        }

        return self::json(200, ['items' => $items, 'next_cursor' => $last !== null ? (string) $last : ($cursor !== null ? (string) $cursor : null)]);
    }

    private function get(string $id): HttpResponse
    {
        $delivery = $this->deliveries[$id] ?? null;
        if ($delivery === null) {
            return self::json(404, ['error' => ['code' => 'not_found']]);
        }
        if ($delivery['status'] !== 200) {
            return self::json($delivery['status'], ['error' => ['code' => $delivery['error'], 'message' => $delivery['error']]]);
        }
        $headers = ['etag' => '"' . hash('sha256', $delivery['body']) . '"', 'cache-control' => 'no-store'];
        if ($delivery['attempt'] !== null) {
            $headers['x-nova-attempt-id'] = $delivery['attempt'];
        }

        return new HttpResponse(200, $headers, $delivery['body']);
    }

    private function event(string $deliveryId, string $body): HttpResponse
    {
        $event = json_decode($body, true);
        $id = $event['event_id'];
        if (isset($this->accepted[$id])) {
            return $this->accepted[$id]['body'] === $body
                ? new HttpResponse(202, [], $this->accepted[$id]['response'])
                : self::json(409, ['error' => ['code' => 'conflict']]);
        }
        foreach ($this->accepted as $other) {
            $previous = json_decode($other['body'], true);
            if ($previous['delivery_id'] === $deliveryId && $previous['attempt_id'] === $event['attempt_id'] && $previous['kind'] === $event['kind']) {
                return self::json(409, ['error' => ['code' => 'conflict']]);
            }
        }
        $response = json_encode([
            'event_id' => $id, 'kind' => $event['kind'], 'site_id' => $event['site_id'], 'delivery_id' => $deliveryId,
            'attempt_id' => $event['attempt_id'], 'accepted_at' => '2026-12-03T12:00:01.000Z', 'status' => 'pending',
        ]);
        $this->accepted[$id] = ['body' => $body, 'response' => $response];

        return new HttpResponse(202, [], $response);
    }

    /** @return list<array<string, mixed>> accepted event bodies, decoded, in acceptance order */
    public function acceptedEvents(): array
    {
        return array_values(array_map(static fn (array $e): array => json_decode($e['body'], true), $this->accepted));
    }

    /** @param array<string, mixed> $body */
    public static function json(int $status, array $body, array $headers = []): HttpResponse
    {
        return new HttpResponse($status, $headers, json_encode($body));
    }
}
