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
 * Template routes (V3 layout sync), with revision ETags and If-Match (428 missing, 412 stale):
 *   GET/POST /v1/sites/{site}/templates, GET/PUT /v1/sites/{site}/templates/{id},
 *   GET/PUT /v1/sites/{site}/template-defaults (routes only with X-Nova-Include-Template-Routes: 1)
 * Template test controls:
 *   POST /__fake/templates          body = template input -> created as if by someone else (returns it)
 *   POST /__fake/defaults           body = {"defaults": {...}} -> replaces the defaults
 *   POST /__fake/templated-delivery body = {"template_id", "revision"?, "delivery": {...}} -> announces a
 *                                   delivery whose configuration is projected from that template revision
 *   GET  /__fake/config-writes      every template/defaults write received (method, path, body)
 *   faults: "lose_create": n (create stored, answered 503), "lose_defaults": n (defaults stored, answered 503)
 */
declare(strict_types=1);

const FAKE_SITE = '23456789-2345-4345-8345-23456789abcd';
const FAKE_TOKEN = 'nova_pk_fake';

$stateFile = sys_get_temp_dir() . '/novaposting-fake-state.json';
$fresh = ['seq' => 100, 'feed' => [], 'deliveries' => [], 'accepted' => [], 'posts' => [], 'requests' => [], 'faults' => ['fail_events' => [], 'drop_events' => [], 'list_delay' => 0],
    'templates' => [], 'defaults' => ['revision' => 1, 'defaults' => [], 'routes' => []], 'config_writes' => []];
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

$newTemplate = static function (array $input) use (&$state): array {
    $id = sprintf('%08x-%04x-4%03x-8%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, 0xffffffffffff));
    $now = gmdate('Y-m-d\TH:i:s.000\Z');
    $template = ['id' => $id] + array_intersect_key($input, array_flip(['name', 'page_type', 'enabled', 'definition', 'mapping']))
        + ['revision' => 1, 'created_at' => $now, 'updated_at' => $now, 'retired_at' => null];
    $state['templates'][$id] = $template + ['history' => [1 => $template]];

    return $template;
};
$public = static fn (array $template): array => array_diff_key($template, ['history' => true]);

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
        $state['faults'] = ['fail_events' => $input['fail_events'] ?? [], 'drop_events' => $input['drop_events'] ?? [], 'list_delay' => (int) ($input['list_delay'] ?? 0),
            'lose_create' => (int) ($input['lose_create'] ?? 0), 'lose_defaults' => (int) ($input['lose_defaults'] ?? 0)];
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
    } elseif ($method === 'POST' && $path === '/__fake/templates') {
        $template = $newTemplate($input);
        $save();
        $reply(201, $template);
    } elseif ($method === 'POST' && $path === '/__fake/defaults') {
        $state['defaults']['defaults'] = $input['defaults'] ?? [];
        $state['defaults']['revision']++;
        $save();
        $reply(200, $state['defaults']);
    } elseif ($method === 'POST' && $path === '/__fake/templated-delivery') {
        $template = $state['templates'][$input['template_id']] ?? null;
        $revision = (int) ($input['revision'] ?? ($template['revision'] ?? 0));
        $version = $template['history'][$revision] ?? null;
        if ($version === null) {
            $reply(404, ['error' => ['code' => 'not_found', 'message' => 'no such template revision']]);
            exit;
        }
        $delivery = $input['delivery'];
        $delivery['configuration'] = [
            'id' => $template['id'], 'name' => $version['name'], 'page_type' => $version['page_type'], 'revision' => $revision,
            'fields' => array_map(static fn ($f) => array_intersect_key($f, array_flip(['id', 'label', 'value_type', 'required', 'constraints'])), $version['definition']['fields']),
            'groups' => [],
        ];
        $attempt = $delivery['_attempt'] ?? 'a0000000-0000-4000-8000-0000000000ff';
        unset($delivery['_attempt']);
        $rawDelivery = json_encode($delivery, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $state['deliveries'][$delivery['id']] = ['raw' => $rawDelivery, 'attempt' => $attempt, 'cvid' => $delivery['content_item_version_id'], 'sha' => $delivery['source_sha256']];
        $state['feed'][] = ['seq' => ++$state['seq'], 'id' => $delivery['id']];
        $save();
        $reply(201, ['announced' => $state['seq'], 'delivery' => json_decode($rawDelivery, true)]);
    } elseif ($path === '/__fake/config-writes') {
        $reply(200, $state['config_writes']);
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
} elseif (str_starts_with($path, '/v1/sites/' . FAKE_SITE . '/template')) {
    $tail = substr($path, strlen('/v1/sites/' . FAKE_SITE));
    $ifMatch = $_SERVER['HTTP_IF_MATCH'] ?? null;
    if ($method !== 'GET') {
        $state['config_writes'][] = ['method' => $method, 'path' => $tail, 'body' => json_decode($body, true), 'if_match' => $ifMatch];
        $save();
    }
    $precondition = static function (?string $ifMatch, int $revision) use ($reply): bool {
        if ($ifMatch === null) {
            $reply(428, ['error' => ['code' => 'precondition_required', 'message' => 'If-Match required']]);
            return false;
        }
        if ($ifMatch !== '"' . $revision . '"') {
            $reply(412, ['error' => ['code' => 'stale_revision', 'message' => 'stale revision']]);
            return false;
        }
        return true;
    };
    if ($tail === '/templates' && $method === 'GET') {
        $reply(200, array_values(array_map($public, $state['templates'])));
    } elseif ($tail === '/templates' && $method === 'POST') {
        $template = $newTemplate(json_decode($body, true));
        if (($state['faults']['lose_create'] ?? 0) > 0) {
            $state['faults']['lose_create']--;
            $save();
            $reply(503, ['error' => ['code' => 'unavailable', 'message' => 'response lost']]);
            exit;
        }
        $save();
        $reply(201, $template, ['ETag' => '"1"']);
    } elseif (preg_match('#^/templates/([0-9a-f-]{36})$#', $tail, $m)) {
        $stored = $state['templates'][$m[1]] ?? null;
        if ($stored === null) {
            $reply(404, ['error' => ['code' => 'not_found', 'message' => 'not found']]);
        } elseif ($method === 'GET') {
            $reply(200, $public($stored), ['ETag' => '"' . $stored['revision'] . '"']);
        } elseif ($method === 'PUT' && $precondition($ifMatch, $stored['revision'])) {
            $input = json_decode($body, true);
            $next = array_merge($public($stored), array_intersect_key($input, array_flip(['name', 'page_type', 'enabled', 'definition', 'mapping'])));
            $next['revision'] = $stored['revision'] + 1;
            $next['updated_at'] = gmdate('Y-m-d\TH:i:s.000\Z');
            $state['templates'][$m[1]] = $next + ['history' => $stored['history'] + [$next['revision'] => $next]];
            $save();
            $reply(200, $next, ['ETag' => '"' . $next['revision'] . '"']);
        }
    } elseif ($tail === '/template-defaults') {
        $withRoutes = ($_SERVER['HTTP_X_NOVA_INCLUDE_TEMPLATE_ROUTES'] ?? '') === '1';
        $view = static fn (array $d): array => ['defaults' => (object) $d['defaults'], 'revision' => $d['revision']] + ($withRoutes ? ['routes' => $d['routes']] : []);
        if ($method === 'GET') {
            $reply(200, $view($state['defaults']), ['ETag' => '"' . $state['defaults']['revision'] . '"']);
        } elseif ($method === 'PUT' && $precondition($ifMatch, $state['defaults']['revision'])) {
            $input = json_decode($body, true);
            $state['defaults'] = ['revision' => $state['defaults']['revision'] + 1, 'defaults' => $input['defaults'] ?? [], 'routes' => $input['routes'] ?? $state['defaults']['routes']];
            if (($state['faults']['lose_defaults'] ?? 0) > 0) {
                $state['faults']['lose_defaults']--;
                $save();
                $reply(503, ['error' => ['code' => 'unavailable', 'message' => 'response lost']]);
                exit;
            }
            $save();
            $reply(200, $view($state['defaults']), ['ETag' => '"' . $state['defaults']['revision'] . '"']);
        }
    } else {
        $reply(404, ['error' => ['code' => 'not_found', 'message' => 'not found']]);
    }
} else {
    $reply(404, ['error' => ['code' => 'not_found', 'message' => 'not found']]);
}
