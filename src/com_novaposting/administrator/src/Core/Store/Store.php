<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Store;

\defined('_JEXEC') or die;

/**
 * Durable connector state: discovered deliveries with their exact snapshot bytes, one record per
 * posting-issued attempt (with the native operation marker), and every lifecycle event body
 * persisted before it is sent.
 *
 * Delivery row: delivery_id, content_item_version_id, source_sha256, remote_created_at,
 *   state ('active' | 'held' | 'done'), reason, needs_fetch (bool), raw_body, etag, attempt_id,
 *   tries (int), first_failure_at, next_try_at, discovered_at, updated_at.
 * Attempt row: delivery_id, attempt_id, op_state ('none' | 'started' | 'committed' | 'failed'),
 *   target_type, target_id, witness, prior_value, publication_ref, published_at,
 *   publication_json, failure_reason, created_at, updated_at.
 * Event row: event_id, delivery_id, attempt_id, kind, body, accepted (bool), accepted_at,
 *   last_status, created_at.
 *
 * Timestamps are UTC strings 'Y-m-d H:i:s'.
 */
interface Store
{
    /**
     * Record a discovery list item. A new delivery is inserted as active and due for fetching.
     * A known one is marked due for fetching again (a new attempt may have been announced), and
     * re-activated if it was done or held for a reason a new announcement can resolve.
     * Returns false when the item's identity differs from the stored discovery record.
     */
    public function recordDiscovered(string $deliveryId, string $contentItemVersionId, string $sourceSha256, string $remoteCreatedAt, string $now): bool;

    /** @return list<array<string, mixed>> active deliveries due now, oldest first */
    public function dueDeliveries(string $now, int $limit): array;

    /** Whether any active delivery is due now: the backstop trigger only fires for pending work. */
    public function hasDue(string $now): bool;

    /** @return array<string, mixed>|null */
    public function delivery(string $deliveryId): ?array;

    /** @param array<string, mixed> $fields */
    public function updateDelivery(string $deliveryId, array $fields): void;

    /** @return array<string, mixed>|null */
    public function attempt(string $deliveryId, string $attemptId): ?array;

    /** @return list<array<string, mixed>> */
    public function attempts(string $deliveryId): array;

    /** Insert the attempt if missing; returns the stored row. */
    public function ensureAttempt(string $deliveryId, string $attemptId, string $now): array;

    /** @param array<string, mixed> $fields */
    public function updateAttempt(string $deliveryId, string $attemptId, array $fields): void;

    /** @return array<string, mixed>|null */
    public function event(string $deliveryId, string $attemptId, string $kind): ?array;

    /**
     * Insert a new event row. Returns false (and stores nothing) when an event of that kind already
     * exists for the attempt: an event body, once persisted, is never regenerated.
     *
     * @param array<string, mixed> $row
     */
    public function insertEvent(array $row): bool;

    /** @param array<string, mixed> $fields */
    public function updateEvent(string $eventId, array $fields): void;

    /** @return list<array<string, mixed>> most recently updated first, without raw bodies */
    public function recentDeliveries(int $limit): array;
}
