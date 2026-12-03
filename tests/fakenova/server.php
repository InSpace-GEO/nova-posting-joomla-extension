<?php
/**
 * A stand-in for posting-service's connector API, for the Docker test sites only.
 * Run: php -S 0.0.0.0:8099 server.php. It is our reading of the contract, not posting-service:
 * scripts/test-posting.sh also validates what it captures against the pinned schemas.
 *
 * Connector routes (bearer FAKE_TOKEN, site FAKE_SITE):
 *   GET  /v1/sites/{site}/deliveries?limit=&cursor=
 *   GET  /v1/sites/{site}/deliveries/{id}        (ETag + X-Nova-Attempt-Id)
 *   POST /v1/sites/{site}/deliveries/{id}/events  (202, replay and conflict rules)
 * Test control routes:
 *   POST /__fake/reset
 *   POST /__fake/deliveries  body = Delivery JSON (+ optional "_attempt") -> announces it
 *   POST /__fake/notify      body = {"url", "secret", "site", "timestamp"?, "signature"?} -> signed content.ready, returns the status
 *   POST /__fake/faults      body = {"fail_events": {"<kind>": n}, "drop_events": {"<kind>": n}, "list_delay": seconds}
 *                            fail: stored but the 503 hides it (a lost 202); drop: refused with 503 and not stored
 *   GET  /__fake/events      accepted event bodies
 *   GET  /__fake/posts       every event POST received (body + status)
 *   GET  /__fake/requests    request log
 */
declare(strict_types=1);

const FAKE_SITE = '23456789-2345-4345-8345-23456789abcd';
const FAKE_TOKEN = 'nova_pk_fake';

$stateFile = sys_get_temp_dir() . '/novaposting-fake-state.json';
$fresh = ['seq' => 100, 'feed' => [], 'deliveries' => [], 'accepted' => [], 'posts' => [], 'requests' => [], 'faults' => ['fail_events' => [], 'drop_events' => [], 'list_delay' => 0]];
$handle = fopen($stateFile, 'c+');
flock($handle, LOCK_EX);
$raw = stream_get_contents($handle);
$state = $raw !== '' && $raw !== false ? json_decode($raw, true) : $fresh;
$save = static function () use (&$state, $handle): void {
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($state));
    fflush($handle);
};
$reply = static function (int $status, $body, array $headers = []) use ($handle): void {
    flock($handle, LOCK_UN);
    http_response_code($status);
    header('Content-Type: application/json');
    foreach ($headers as $name => $value) {
        header($name . ': ' . $value);
    }
    echo is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_SLASHES);
};

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = (string) file_get_contents('php://input');

if (str_starts_with($path, '/__fake/')) {
    $input = json_decode($body, true) ?? [];
    if ($method === 'POST' && $path === '/__fake/reset') {
        $state = $fresh;
        $save();
        $reply(200, ['ok' => true]);
    } elseif ($method === 'POST' && $path === '/__fake/deliveries') {
        $attempt = $input['_attempt'] ?? 'a0000000-0000-4000-8000-000000000001';
        unset($input['_attempt']);
        $rawDelivery = json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $state['deliveries'][$input['id']] = ['raw' => $rawDelivery, 'attempt' => $attempt, 'cvid' => $input['content_item_version_id'], 'sha' => $input['source_sha256']];
        $state['feed'][] = ['seq' => ++$state['seq'], 'id' => $input['id']];
        $save();
        $reply(201, ['announced' => $state['seq']]);
    } elseif ($method === 'POST' && $path === '/__fake/faults') {
        $state['faults'] = ['fail_events' => $input['fail_events'] ?? [], 'drop_events' => $input['drop_events'] ?? [], 'list_delay' => (int) ($input['list_delay'] ?? 0)];
        $save();
        $reply(200, $state['faults']);
    } elseif ($method === 'POST' && $path === '/__fake/notify') {
        $save();
        flock($handle, LOCK_UN);
        $payload = json_encode(['event' => 'content.ready', 'content_id' => '10041', 'site' => $input['site'] ?? FAKE_SITE, 'version' => 1], JSON_UNESCAPED_SLASHES);
        $timestamp = (string) ($input['timestamp'] ?? time());
        $signature = $input['signature'] ?? ('sha256=' . hash_hmac('sha256', $timestamp . '.' . $payload, (string) $input['secret']));
        $curl = curl_init((string) $input['url']);
        curl_setopt_array($curl, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'User-Agent: NOVA-Posting-Service (+fake)', 'X-Nova-Timestamp: ' . $timestamp, 'X-Nova-Signature: ' . $signature],
        ]);
        $started = microtime(true);
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        http_response_code(200);
        header('Content-Type: application/json');
        echo json_encode(['status' => $status, 'seconds' => round(microtime(true) - $started, 3), 'body' => $response]);
    } elseif ($path === '/__fake/events') {
        $reply(200, array_values(array_map(static fn ($e) => json_decode($e['body'], true), $state['accepted'])));
    } elseif ($path === '/__fake/posts') {
        $reply(200, $state['posts']);
    } elseif ($path === '/__fake/requests') {
        $reply(200, $state['requests']);
    } else {
        $reply(404, ['error' => ['code' => 'not_found', 'message' => 'not found']]);
    }
    exit;
}

$state['requests'][] = [
    'method' => $method, 'path' => $_SERVER['REQUEST_URI'],
    'plugin_version' => $_SERVER['HTTP_X_NOVA_PLUGIN_VERSION'] ?? null,
];
$save();

if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer ' . FAKE_TOKEN) {
    $reply(401, ['error' => ['code' => 'unauthorized', 'message' => 'unauthorized']]);
    exit;
}

$prefix = '/v1/sites/' . FAKE_SITE . '/deliveries';

if ($method === 'GET' && $path === $prefix) {
    $delay = (int) $state['faults']['list_delay'];
    $cursor = isset($_GET['cursor']) ? (int) $_GET['cursor'] : null;
    $limit = (int) ($_GET['limit'] ?? 50);
    $items = [];
    $last = null;
    foreach ($state['feed'] as $entry) {
        if ($cursor !== null && $entry['seq'] <= $cursor) {
            continue;
        }
        $d = $state['deliveries'][$entry['id']];
        $items[] = ['id' => $entry['id'], 'content_item_version_id' => $d['cvid'], 'source_sha256' => $d['sha'], 'created_at' => '2026-12-03T10:00:00.000Z'];
        $last = $entry['seq'];
        if (count($items) === $limit) {
            break;
        }
    }
    flock($handle, LOCK_UN);
    if ($delay > 0) {
        sleep($delay);
    }
    $reply(200, ['items' => $items, 'next_cursor' => $last !== null ? (string) $last : ($cursor !== null ? (string) $cursor : null)]);
} elseif ($method === 'GET' && preg_match('#^' . preg_quote($prefix, '#') . '/([0-9a-f-]{36})$#', $path, $m)) {
    $d = $state['deliveries'][$m[1]] ?? null;
    if ($d === null) {
        $reply(404, ['error' => ['code' => 'not_found', 'message' => 'not found']]);
    } else {
        $reply(200, $d['raw'], ['ETag' => '"' . hash('sha256', $d['raw']) . '"', 'X-Nova-Attempt-Id' => $d['attempt'], 'Cache-Control' => 'no-store']);
    }
} elseif ($method === 'POST' && preg_match('#^' . preg_quote($prefix, '#') . '/([0-9a-f-]{36})/events$#', $path, $m)) {
    $event = json_decode($body, true);
    $id = $event['event_id'] ?? '';
    $kind = $event['kind'] ?? '';
    if (($state['faults']['drop_events'][$kind] ?? 0) > 0) {
        $state['faults']['drop_events'][$kind]--;
        $state['posts'][] = ['event_id' => $id, 'kind' => $kind, 'status' => 503, 'body' => $body];
        $save();
        $reply(503, ['error' => ['code' => 'unavailable', 'message' => 'not stored']]);
        exit;
    }
    if (($state['faults']['fail_events'][$kind] ?? 0) > 0) {
        // Accepted and stored, but the response is lost: the connector must replay the same bytes.
        $state['faults']['fail_events'][$kind]--;
        if (!isset($state['accepted'][$id])) {
            $state['accepted'][$id] = ['body' => $body, 'response' => json_encode(['event_id' => $id, 'kind' => $kind, 'site_id' => $event['site_id'], 'delivery_id' => $m[1], 'attempt_id' => $event['attempt_id'], 'accepted_at' => gmdate('Y-m-d\TH:i:s.000\Z'), 'status' => 'pending'])];
        }
        $state['posts'][] = ['event_id' => $id, 'kind' => $kind, 'status' => 503, 'body' => $body];
        $save();
        $reply(503, ['error' => ['code' => 'unavailable', 'message' => 'response lost']]);
        exit;
    }
    if (isset($state['accepted'][$id])) {
        $same = $state['accepted'][$id]['body'] === $body;
        $state['posts'][] = ['event_id' => $id, 'kind' => $kind, 'status' => $same ? 202 : 409, 'body' => $body];
        $save();
        $same ? $reply(202, $state['accepted'][$id]['response']) : $reply(409, ['error' => ['code' => 'conflict', 'message' => 'conflict']]);
        exit;
    }
    foreach ($state['accepted'] as $other) {
        $previous = json_decode($other['body'], true);
        if ($previous['delivery_id'] === $m[1] && $previous['attempt_id'] === $event['attempt_id'] && $previous['kind'] === $kind) {
            $state['posts'][] = ['event_id' => $id, 'kind' => $kind, 'status' => 409, 'body' => $body];
            $save();
            $reply(409, ['error' => ['code' => 'conflict', 'message' => 'conflict']]);
            exit;
        }
    }
    $response = json_encode(['event_id' => $id, 'kind' => $kind, 'site_id' => $event['site_id'], 'delivery_id' => $m[1], 'attempt_id' => $event['attempt_id'], 'accepted_at' => gmdate('Y-m-d\TH:i:s.000\Z'), 'status' => 'pending']);
    $state['accepted'][$id] = ['body' => $body, 'response' => $response];
    $state['posts'][] = ['event_id' => $id, 'kind' => $kind, 'status' => 202, 'body' => $body];
    $save();
    $reply(202, $response);
} else {
    $reply(404, ['error' => ['code' => 'not_found', 'message' => 'not found']]);
}
