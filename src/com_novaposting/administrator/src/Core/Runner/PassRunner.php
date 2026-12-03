<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Runner;

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Core\Api\HttpResponse;
use InSpace\Component\NovaPosting\Administrator\Core\Api\PostingApi;
use InSpace\Component\NovaPosting\Administrator\Core\Api\TransportException;
use InSpace\Component\NovaPosting\Administrator\Core\Contract\SchemaValidator;
use InSpace\Component\NovaPosting\Administrator\Core\Contract\Uuid;
use InSpace\Component\NovaPosting\Administrator\Core\Delivery\Snapshot;
use InSpace\Component\NovaPosting\Administrator\Core\Delivery\SnapshotReader;
use InSpace\Component\NovaPosting\Administrator\Core\Delivery\SnapshotRejected;
use InSpace\Component\NovaPosting\Administrator\Core\Event\EventBuilder;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\ConfirmedFailure;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\Reconciled;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\WritePlan;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\Writer;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\WriteResult;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\WriterRegistry;
use InSpace\Component\NovaPosting\Administrator\Core\Store\Store;

/**
 * One pass of the connector: discover deliveries, then move each due delivery one step further.
 *
 * Per delivery and attempt the order is fixed by posting-service's contract (posting-service
 * llm.md, docs/handbook/integration-guideline.md):
 *   fetch exact bytes -> verify ETag, schema, identity, attempt header
 *   -> received_complete accepted (persisted before sending, replayed byte-for-byte)
 *   -> operation marker persisted -> native write -> publication_succeeded | publication_failed.
 * Nothing is written to the site before the receipt is accepted, nothing is reported before the
 * native result is confirmed, and a write whose outcome is unknown is reconciled before any
 * further write for that delivery.
 */
final class PassRunner
{
    public const PAGE_LIMIT = 50;
    private const MAX_PAGES = 10;
    private const MAX_DELIVERIES = 25;
    private const RETRY_BUDGET_SECONDS = 86400;
    private const MAX_BACKOFF_SECONDS = 1800;
    private const ATTEMPT_WAIT_SECONDS = 900;
    private const DEFAULT_RETRY_AFTER = 60;
    private const TS = 'Y-m-d H:i:s';

    private PassResult $result;
    private \DateTimeImmutable $startedAt;

    /** @param \Closure(string, array<string, mixed>): void|null $log */
    public function __construct(
        private readonly Settings $settings,
        private readonly Store $store,
        private readonly Lock $lock,
        private readonly Clock $clock,
        private readonly ?PostingApi $api,
        private readonly SnapshotReader $reader,
        private readonly SchemaValidator $validator,
        private readonly EventBuilder $events,
        private readonly WriterRegistry $writers,
        private readonly int $budgetSeconds = 25,
        private readonly ?\Closure $log = null,
    ) {
    }

    public function run(string $trigger): PassResult
    {
        if ($this->settings->get(Settings::ENABLED) !== '1') {
            return new PassResult('disabled');
        }
        if ($this->api === null || !Uuid::isValid((string) $this->settings->get(Settings::SITE_ID))) {
            return new PassResult('unconfigured');
        }
        $now = $this->clock->now();
        $pausedUntil = $this->settings->get(Settings::PAUSED_UNTIL);
        if ($pausedUntil !== null && $pausedUntil > $now->format(self::TS)) {
            return new PassResult('paused', 'until ' . $pausedUntil);
        }
        if (!$this->lock->acquire()) {
            return new PassResult('busy');
        }
        $this->result = new PassResult('completed');
        $this->startedAt = $now;
        try {
            // Discovery runs only for a pending wake, as in the WordPress and Craft plugins. A wake that
            // arrives during the pass writes a new generation, so it stays pending for the next pass.
            $wake = $this->settings->get(Settings::WAKE_GENERATION);
            if ($wake !== null && $wake !== $this->settings->get(Settings::CONSUMED_GENERATION) && $this->discover()) {
                $this->settings->set(Settings::CONSUMED_GENERATION, $wake);
            }
            $this->processDue();
        } catch (StopPass $stop) {
            $this->result->status = 'stopped';
            $this->result->message = $stop->getMessage();
        } catch (\Throwable $e) {
            // A bug or a database failure: record it and let the next pass resume from durable state.
            $this->result->status = 'error';
            $this->result->message = get_class($e);
            $this->note('pass_error', ['error' => get_class($e), 'at' => basename($e->getFile()) . ':' . $e->getLine()]);
        } finally {
            $this->lock->release();
            $this->settings->set(Settings::LAST_RUN_AT, $this->clock->now()->format(self::TS));
            $this->settings->set(Settings::LAST_RUN_SUMMARY, json_encode(['trigger' => $trigger] + $this->result->toArray()) ?: null);
        }

        return $this->result;
    }

    /** Returns true once the feed was read to its end; the wake is then consumed. */
    private function discover(): bool
    {
        $cursor = $this->settings->get(Settings::CURSOR);
        for ($page = 0; $page < self::MAX_PAGES && !$this->outOfTime(); ++$page) {
            try {
                $response = $this->api->listDeliveries($cursor, self::PAGE_LIMIT);
            } catch (TransportException $e) {
                $this->note('discovery_unreachable', []);

                return false;
            }
            $this->stopOnAuthOrRateLimit($response);
            if ($response->status !== 200) {
                $this->note('discovery_status', ['status' => $response->status]);

                return false;
            }
            $listing = $this->decode($response->body, 'DeliveryPage');
            if ($listing === null) {
                $this->note('discovery_contract_violation', []);

                return false;
            }
            $now = $this->stamp();
            // Every item is stored before the checkpoint moves, so a crash cannot skip work.
            foreach ($listing->items as $item) {
                if (!$this->store->recordDiscovered($item->id, $item->content_item_version_id, $item->source_sha256, $item->created_at, $now)) {
                    $this->note('discovery_identity_changed', ['delivery_id' => $item->id]);
                }
                $this->result->bump('discovered');
            }
            if ($listing->next_cursor !== null) {
                $cursor = $listing->next_cursor;
                $this->settings->set(Settings::CURSOR, $cursor);
            }
            if (count($listing->items) < self::PAGE_LIMIT) {
                return true;
            }
        }

        // Page or time budget used up: the wake stays pending and the next pass continues.
        return false;
    }

    /** Records a wake: the next pass reads the feed from the saved checkpoint. */
    public static function signalWake(Settings $settings): void
    {
        $settings->set(Settings::WAKE_GENERATION, bin2hex(random_bytes(16)));
    }

    public static function wakePending(Settings $settings): bool
    {
        $wake = $settings->get(Settings::WAKE_GENERATION);

        return $wake !== null && $wake !== $settings->get(Settings::CONSUMED_GENERATION);
    }

    private function processDue(): void
    {
        foreach ($this->store->dueDeliveries($this->stamp(), self::MAX_DELIVERIES) as $row) {
            if ($this->outOfTime()) {
                return;
            }
            $this->processDelivery($row);
        }
    }

    /** @param array<string, mixed> $row */
    private function processDelivery(array $row): void
    {
        $id = (string) $row['delivery_id'];
        if ($row['needs_fetch'] || $row['raw_body'] === null || $row['attempt_id'] === null) {
            if (!$this->fetch($row)) {
                return;
            }
            $row = $this->store->delivery($id);
        }
        $attemptId = (string) $row['attempt_id'];

        $pullFailed = $this->store->event($id, $attemptId, EventBuilder::PULL_FAILED);
        if ($pullFailed !== null) {
            if ($this->send($pullFailed)) {
                $this->finish($id, 'pull_failed');
            }

            return;
        }

        try {
            $snapshot = $this->reader->read((string) $row['raw_body'], (string) $row['etag'], $row, (string) $this->settings->get(Settings::SITE_ID));
        } catch (SnapshotRejected $e) {
            $this->hold($id, 'stored_snapshot_unreadable');

            return;
        }

        if (!$this->send($this->eventFor($snapshot, $attemptId, EventBuilder::RECEIVED, []))) {
            return;
        }

        $attempt = $this->store->attempt($id, $attemptId);
        if ($attempt['op_state'] === 'none') {
            if (!$this->settleEarlierAttempts($snapshot, $attemptId)) {
                return;
            }
            // Settling may have adopted an earlier attempt's committed write as this attempt's result.
            $attempt = $this->store->attempt($id, $attemptId);
        }
        if (!$this->publish($snapshot, $attempt)) {
            return;
        }

        $attempt = $this->store->attempt($id, $attemptId);
        if ($attempt['op_state'] === 'committed') {
            $event = $this->eventFor($snapshot, $attemptId, EventBuilder::SUCCEEDED, [
                'published_at' => (string) $attempt['published_at'],
                'publication_ref' => (string) $attempt['publication_ref'],
                'publication' => $attempt['publication_json'] !== null ? json_decode((string) $attempt['publication_json'], true) : null,
            ]);
            if ($this->send($event)) {
                $this->result->bump('published');
                $this->finish($id, 'published');
            }
        } elseif ($attempt['op_state'] === 'failed') {
            $event = $this->eventFor($snapshot, $attemptId, EventBuilder::FAILED, ['reason' => (string) $attempt['failure_reason']]);
            if ($this->send($event)) {
                $this->result->bump('failed');
                $this->finish($id, 'publication_failed');
            }
        }
    }

    /**
     * Fetch the exact snapshot and its current attempt. Returns true when the delivery is ready
     * for the receipt step.
     *
     * @param array<string, mixed> $row
     */
    private function fetch(array $row): bool
    {
        $id = (string) $row['delivery_id'];
        try {
            $response = $this->api->getDelivery($id);
        } catch (TransportException $e) {
            $this->backoff($id, $row, 'fetch_unreachable');

            return false;
        }
        $this->stopOnAuthOrRateLimit($response);

        switch ($response->status) {
            case 200:
                break;
            case 404:
                $this->finish($id, 'not_found');

                return false;
            case 409:
                $this->hold($id, 'conflict');

                return false;
            case 410:
                $gone = json_decode($response->body);
                if (isset($gone->error->code) && $gone->error->code === 'superseded') {
                    $this->finish($id, 'superseded');
                } else {
                    $this->hold($id, 'payload_purged');
                }

                return false;
            default:
                if ($response->status >= 500) {
                    $this->backoff($id, $row, 'fetch_status_' . $response->status);
                } else {
                    $this->hold($id, 'fetch_status_' . $response->status);
                }

                return false;
        }

        $this->result->bump('fetched');
        $attemptId = $response->header('x-nova-attempt-id');
        $now = $this->stamp();
        try {
            $this->reader->read($response->body, $response->header('etag'), $row, (string) $this->settings->get(Settings::SITE_ID));
        } catch (SnapshotRejected $e) {
            $this->rejectSnapshot($row, $response, $attemptId, $e);

            return false;
        }

        if ($attemptId === null) {
            // Withheld while NOVA pauses the site's template or holds the source. Keep the bytes and look again later.
            $this->store->updateDelivery($id, [
                'raw_body' => $response->body, 'etag' => SnapshotReader::etagOf($response->body), 'attempt_id' => null,
                'needs_fetch' => 1, 'reason' => 'waiting_for_attempt',
                'next_try_at' => $this->clock->now()->modify('+' . self::ATTEMPT_WAIT_SECONDS . ' seconds')->format(self::TS), 'updated_at' => $now,
            ]);

            return false;
        }
        if (!Uuid::isValid($attemptId)) {
            $this->hold($id, 'invalid_attempt_header');

            return false;
        }
        $this->store->updateDelivery($id, [
            'raw_body' => $response->body, 'etag' => SnapshotReader::etagOf($response->body), 'attempt_id' => strtolower($attemptId),
            'needs_fetch' => 0, 'reason' => null, 'tries' => 0, 'first_failure_at' => null, 'next_try_at' => null, 'updated_at' => $now,
        ]);
        $this->store->ensureAttempt($id, strtolower($attemptId), $now);

        return true;
    }

    /** @param array<string, mixed> $row */
    private function rejectSnapshot(array $row, HttpResponse $response, ?string $attemptId, SnapshotRejected $e): void
    {
        $id = (string) $row['delivery_id'];
        $decoded = json_decode($response->body);
        $version = is_object($decoded) && isset($decoded->version_number) && is_int($decoded->version_number) && $decoded->version_number >= 1
            ? $decoded->version_number : null;
        if (!$e->reportable || $attemptId === null || !Uuid::isValid($attemptId) || $version === null) {
            // No trustworthy identity: keep the evidence locally, report nothing.
            $this->hold($id, $e->reason);

            return;
        }
        $attemptId = strtolower($attemptId);
        $now = $this->stamp();
        $this->store->updateDelivery($id, [
            'raw_body' => $response->body, 'etag' => SnapshotReader::etagOf($response->body), 'attempt_id' => $attemptId,
            'needs_fetch' => 0, 'updated_at' => $now,
        ]);
        $this->store->ensureAttempt($id, $attemptId, $now);
        $identity = [
            'site_id' => (string) $this->settings->get(Settings::SITE_ID),
            'delivery_id' => $id,
            'content_item_version_id' => (string) $row['content_item_version_id'],
            'version_number' => $version,
            'source_sha256' => (string) $row['source_sha256'],
            'attempt_id' => $attemptId,
            'delivery_etag' => SnapshotReader::etagOf($response->body),
        ];
        $event = $this->persistEvent($id, $attemptId, EventBuilder::PULL_FAILED, $identity, ['reason' => $e->reason]);
        if ($this->send($event)) {
            $this->finish($id, 'pull_failed');
        }
    }

    /**
     * An earlier attempt whose write may have committed must be settled before this attempt
     * writes anything. Returns false when it cannot be settled now.
     */
    private function settleEarlierAttempts(Snapshot $snapshot, string $currentAttemptId): bool
    {
        foreach ($this->store->attempts($snapshot->deliveryId) as $earlier) {
            if ($earlier['attempt_id'] === $currentAttemptId || $earlier['op_state'] !== 'started') {
                continue;
            }
            $writer = $this->writers->for($snapshot);
            if ($writer === null) {
                $this->hold($snapshot->deliveryId, 'uncertain_write_no_writer');

                return false;
            }
            $outcome = $writer->reconcile($this->planOf($earlier), $snapshot);
            if ($outcome->kind === 'committed') {
                // Our write from the earlier attempt landed: it is this attempt's result too.
                $this->store->updateAttempt($snapshot->deliveryId, (string) $earlier['attempt_id'], ['op_state' => 'committed', 'updated_at' => $this->stamp()]);
                $this->commit($snapshot->deliveryId, $currentAttemptId, $this->planOf($earlier), $outcome->result);

                return true;
            }
            if ($outcome->kind === 'unknown') {
                $this->hold($snapshot->deliveryId, 'uncertain_write');

                return false;
            }
            $this->store->updateAttempt($snapshot->deliveryId, (string) $earlier['attempt_id'], ['op_state' => 'none', 'updated_at' => $this->stamp()]);
        }

        return true;
    }

    /**
     * Drive the native write of the attempt to a confirmed result. Returns true when the attempt's
     * op_state is committed or failed afterwards.
     *
     * @param array<string, mixed> $attempt
     */
    private function publish(Snapshot $snapshot, array $attempt): bool
    {
        $id = $snapshot->deliveryId;
        $attemptId = (string) $attempt['attempt_id'];
        if ($attempt['op_state'] === 'committed' || $attempt['op_state'] === 'failed') {
            return true;
        }
        $writer = $this->writers->for($snapshot);
        if ($writer === null) {
            $this->hold($id, 'no_writer_for_page_type');

            return false;
        }

        if ($attempt['op_state'] === 'started') {
            $plan = $this->planOf($attempt);
            $outcome = $writer->reconcile($plan, $snapshot);
            if ($outcome->kind === 'committed') {
                $this->commit($id, $attemptId, $plan, $outcome->result);

                return true;
            }
            if ($outcome->kind === 'unknown') {
                $this->hold($id, 'uncertain_write');

                return false;
            }
            // Shown not applied: writing again is safe.
        }

        try {
            $plan = $writer->plan($snapshot);
        } catch (ConfirmedFailure $failure) {
            $this->failAttempt($id, $attemptId, $failure->reason);

            return true;
        }
        $this->store->updateAttempt($id, $attemptId, [
            'op_state' => 'started', 'target_type' => $plan->targetType, 'target_id' => $plan->targetId,
            'witness' => $plan->witness, 'prior_value' => $plan->priorValue,
            'updated_at' => $this->stamp(),
        ]);
        try {
            $result = $writer->apply($plan, $snapshot);
        } catch (ConfirmedFailure $failure) {
            $this->failAttempt($id, $attemptId, $failure->reason);

            return true;
        } catch (\Throwable $e) {
            // The write may or may not have committed; the marker stays 'started' for reconcile().
            $this->note('write_error', [
                'delivery_id' => $id,
                'error' => get_class($e),
                // Joomla's own exception text and where it was raised; never delivery content.
                'message' => mb_substr($e->getMessage(), 0, 300, 'UTF-8'),
                'at' => basename($e->getFile()) . ':' . $e->getLine(),
            ]);
            $this->backoff($id, $this->store->delivery($id), 'write_error');

            return false;
        }
        $this->commit($id, $attemptId, $plan, $result);

        return true;
    }

    private function commit(string $deliveryId, string $attemptId, WritePlan $plan, WriteResult $result): void
    {
        $this->store->updateAttempt($deliveryId, $attemptId, [
            'op_state' => 'committed', 'target_type' => $plan->targetType, 'target_id' => $result->targetId,
            'witness' => $plan->witness, 'prior_value' => $plan->priorValue,
            'publication_ref' => $result->publicationRef,
            'published_at' => EventBuilder::formatTime($result->confirmedAt),
            'publication_json' => $result->publication !== null ? json_encode($result->publication, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            'updated_at' => $this->stamp(),
        ]);
    }

    private function failAttempt(string $deliveryId, string $attemptId, string $reason): void
    {
        $this->store->updateAttempt($deliveryId, $attemptId, [
            'op_state' => 'failed', 'failure_reason' => EventBuilder::reason($reason), 'updated_at' => $this->stamp(),
        ]);
    }

    /** @param array<string, mixed> $attempt */
    private function planOf(array $attempt): WritePlan
    {
        return new WritePlan(
            (string) $attempt['target_type'],
            $attempt['target_id'] !== null ? (int) $attempt['target_id'] : null,
            (string) $attempt['witness'],
            $attempt['prior_value'] !== null ? (string) $attempt['prior_value'] : null,
        );
    }

    /**
     * The stored event of this kind for the attempt, created and persisted on first use.
     *
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function eventFor(Snapshot $snapshot, string $attemptId, string $kind, array $extra): array
    {
        return $this->persistEvent($snapshot->deliveryId, $attemptId, $kind, [
            'site_id' => $snapshot->siteId,
            'delivery_id' => $snapshot->deliveryId,
            'content_item_version_id' => $snapshot->contentItemVersionId,
            'version_number' => $snapshot->versionNumber,
            'source_sha256' => $snapshot->sourceSha256,
            'attempt_id' => $attemptId,
            'delivery_etag' => $snapshot->etag,
        ], $extra);
    }

    /**
     * @param array{site_id: string, delivery_id: string, content_item_version_id: string, version_number: int, source_sha256: string, attempt_id: string, delivery_etag: string} $identity
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function persistEvent(string $deliveryId, string $attemptId, string $kind, array $identity, array $extra): array
    {
        $existing = $this->store->event($deliveryId, $attemptId, $kind);
        if ($existing !== null) {
            return $existing;
        }
        $built = $this->events->build($kind, $identity, $extra);
        $this->store->insertEvent([
            'event_id' => $built['event_id'], 'delivery_id' => $deliveryId, 'attempt_id' => $attemptId,
            'kind' => $kind, 'body' => $built['body'], 'accepted' => 0, 'accepted_at' => null,
            'last_status' => null, 'created_at' => $this->stamp(),
        ]);

        return $this->store->event($deliveryId, $attemptId, $kind);
    }

    /**
     * Send (or replay) a persisted event. Returns true once posting-service has accepted it.
     *
     * @param array<string, mixed> $event
     */
    private function send(array $event): bool
    {
        if ($event['accepted']) {
            return true;
        }
        $deliveryId = (string) $event['delivery_id'];
        try {
            $response = $this->api->postEvent($deliveryId, (string) $event['body']);
        } catch (TransportException $e) {
            $this->backoff($deliveryId, $this->store->delivery($deliveryId), 'event_unreachable');

            return false;
        }
        $this->store->updateEvent((string) $event['event_id'], ['last_status' => $response->status]);
        $this->stopOnAuthOrRateLimit($response);
        if ($response->status === 202) {
            $accepted = $this->decode($response->body, 'ConnectorEventAccepted');
            if ($accepted === null || $accepted->event_id !== $event['event_id']) {
                $this->hold($deliveryId, 'event_acceptance_contract_violation');

                return false;
            }
            $this->store->updateEvent((string) $event['event_id'], ['accepted' => 1, 'accepted_at' => $this->stamp()]);
            $this->result->bump('events_accepted');

            return true;
        }
        if ($response->status >= 500) {
            $this->backoff($deliveryId, $this->store->delivery($deliveryId), 'event_status_' . $response->status);
        } else {
            // 400, 404, 409: never bypassed with a fresh event id; a person reconciles with NOVA.
            $this->hold($deliveryId, 'event_' . $event['kind'] . '_status_' . $response->status);
        }

        return false;
    }

    private function stopOnAuthOrRateLimit(HttpResponse $response): void
    {
        if ($response->status === 401 || $response->status === 403) {
            $this->settings->set(Settings::AUTH_FAILED_AT, $this->stamp());

            throw new StopPass('credential refused (' . $response->status . ')');
        }
        if ($response->status === 429) {
            $seconds = self::retryAfterSeconds($response->header('retry-after'), $this->clock->now());
            $until = $this->clock->now()->modify('+' . $seconds . ' seconds')->format(self::TS);
            $this->settings->set(Settings::PAUSED_UNTIL, $until);

            throw new StopPass('rate limited until ' . $until);
        }
    }

    public static function retryAfterSeconds(?string $header, \DateTimeImmutable $now): int
    {
        $seconds = self::DEFAULT_RETRY_AFTER;
        if ($header !== null && preg_match('/^\d+$/D', trim($header))) {
            $seconds = (int) trim($header);
        } elseif ($header !== null && ($date = \DateTimeImmutable::createFromFormat(\DATE_RFC7231, trim($header))) !== false) {
            $seconds = $date->getTimestamp() - $now->getTimestamp();
        }

        return max(1, min(self::MAX_BACKOFF_SECONDS, $seconds));
    }

    /** @param array<string, mixed>|null $row */
    private function backoff(string $deliveryId, ?array $row, string $reason): void
    {
        $now = $this->clock->now();
        $tries = (int) ($row['tries'] ?? 0) + 1;
        $firstFailure = $row['first_failure_at'] ?? null;
        $firstFailure = $firstFailure !== null ? (string) $firstFailure : $now->format(self::TS);
        $since = $now->getTimestamp() - (new \DateTimeImmutable($firstFailure, new \DateTimeZone('UTC')))->getTimestamp();
        if ($since >= self::RETRY_BUDGET_SECONDS) {
            // A write may have happened; a day of failures goes to a person instead of a guess.
            $this->hold($deliveryId, 'retry_budget_exhausted: ' . $reason);

            return;
        }
        $delay = min(self::MAX_BACKOFF_SECONDS, 30 * (2 ** min($tries - 1, 10)));
        $delay += random_int(0, (int) ($delay / 10));
        $this->store->updateDelivery($deliveryId, [
            'tries' => $tries, 'first_failure_at' => $firstFailure, 'reason' => $reason,
            'next_try_at' => $now->modify('+' . $delay . ' seconds')->format(self::TS), 'updated_at' => $now->format(self::TS),
        ]);
    }

    private function hold(string $deliveryId, string $reason): void
    {
        $this->store->updateDelivery($deliveryId, ['state' => 'held', 'reason' => mb_substr($reason, 0, 255, 'UTF-8'), 'updated_at' => $this->stamp()]);
        $this->result->bump('held');
        $this->note('held', ['delivery_id' => $deliveryId, 'reason' => $reason]);
    }

    private function finish(string $deliveryId, string $reason): void
    {
        $this->store->updateDelivery($deliveryId, [
            'state' => 'done', 'reason' => $reason, 'needs_fetch' => 0, 'tries' => 0,
            'first_failure_at' => null, 'next_try_at' => null, 'updated_at' => $this->stamp(),
        ]);
    }

    /** @return mixed|null the decoded body, or null when it violates the named schema */
    private function decode(string $body, string $schema)
    {
        try {
            $decoded = json_decode($body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            return null;
        }

        return $this->validator->validate($schema, $decoded) === [] ? $decoded : null;
    }

    private function outOfTime(): bool
    {
        return $this->clock->now()->getTimestamp() - $this->startedAt->getTimestamp() >= $this->budgetSeconds;
    }

    private function stamp(): string
    {
        return $this->clock->now()->format(self::TS);
    }

    /** @param array<string, mixed> $context identifiers only; never content, tokens or bodies */
    private function note(string $what, array $context): void
    {
        if ($this->log !== null) {
            ($this->log)($what, $context);
        }
    }
}
