<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Tests\Support;

use InSpace\Component\NovaPosting\Administrator\Core\Store\Store;

/** Mirrors DbStore's semantics; scripts/test-posting.sh exercises DbStore itself on the Docker Joomla sites. */
final class InMemoryStore implements Store
{
    /** @var array<string, array<string, mixed>> */
    public array $deliveries = [];
    /** @var array<string, array<string, mixed>> keyed delivery_id|attempt_id */
    public array $attempts = [];
    /** @var array<string, array<string, mixed>> keyed event_id, insertion ordered */
    public array $events = [];

    public function recordDiscovered(string $deliveryId, string $contentItemVersionId, string $sourceSha256, string $remoteCreatedAt, string $now): bool
    {
        $existing = $this->deliveries[$deliveryId] ?? null;
        if ($existing === null) {
            $this->deliveries[$deliveryId] = [
                'delivery_id' => $deliveryId, 'content_item_version_id' => $contentItemVersionId,
                'source_sha256' => $sourceSha256, 'remote_created_at' => $remoteCreatedAt,
                'state' => 'active', 'reason' => null, 'needs_fetch' => 1, 'raw_body' => null, 'etag' => null,
                'attempt_id' => null, 'tries' => 0, 'first_failure_at' => null, 'next_try_at' => null,
                'discovered_at' => $now, 'updated_at' => $now,
            ];

            return true;
        }
        if ($existing['content_item_version_id'] !== $contentItemVersionId || $existing['source_sha256'] !== $sourceSha256) {
            $this->updateDelivery($deliveryId, ['state' => 'held', 'reason' => 'discovery_identity_changed', 'updated_at' => $now]);

            return false;
        }
        $this->updateDelivery($deliveryId, ['state' => 'active', 'needs_fetch' => 1, 'next_try_at' => null, 'tries' => 0, 'first_failure_at' => null, 'updated_at' => $now]);

        return true;
    }

    public function dueDeliveries(string $now, int $limit): array
    {
        $due = array_values(array_filter($this->deliveries, static fn (array $row): bool => $row['state'] === 'active' && ($row['next_try_at'] === null || $row['next_try_at'] <= $now)));
        usort($due, static fn (array $a, array $b): int => [$a['discovered_at'], $a['delivery_id']] <=> [$b['discovered_at'], $b['delivery_id']]);

        return array_slice($due, 0, $limit);
    }

    public function hasDue(string $now): bool
    {
        return $this->dueDeliveries($now, 1) !== [];
    }

    public function delivery(string $deliveryId): ?array
    {
        return $this->deliveries[$deliveryId] ?? null;
    }

    public function updateDelivery(string $deliveryId, array $fields): void
    {
        $this->deliveries[$deliveryId] = $fields + $this->deliveries[$deliveryId];
    }

    public function attempt(string $deliveryId, string $attemptId): ?array
    {
        return $this->attempts[$deliveryId . '|' . $attemptId] ?? null;
    }

    public function attempts(string $deliveryId): array
    {
        return array_values(array_filter($this->attempts, static fn (array $row): bool => $row['delivery_id'] === $deliveryId));
    }

    public function ensureAttempt(string $deliveryId, string $attemptId, string $now): array
    {
        $key = $deliveryId . '|' . $attemptId;
        $this->attempts[$key] ??= [
            'delivery_id' => $deliveryId, 'attempt_id' => $attemptId, 'op_state' => 'none', 'target_type' => null,
            'target_id' => null, 'witness' => null, 'prior_value' => null, 'publication_ref' => null,
            'published_at' => null, 'publication_json' => null, 'failure_reason' => null, 'created_at' => $now, 'updated_at' => $now,
        ];

        return $this->attempts[$key];
    }

    public function updateAttempt(string $deliveryId, string $attemptId, array $fields): void
    {
        $key = $deliveryId . '|' . $attemptId;
        $this->attempts[$key] = $fields + $this->attempts[$key];
    }

    public function event(string $deliveryId, string $attemptId, string $kind): ?array
    {
        foreach ($this->events as $row) {
            if ($row['delivery_id'] === $deliveryId && $row['attempt_id'] === $attemptId && $row['kind'] === $kind) {
                return $row;
            }
        }

        return null;
    }

    public function insertEvent(array $row): bool
    {
        if ($this->event($row['delivery_id'], $row['attempt_id'], $row['kind']) !== null) {
            return false;
        }
        $this->events[$row['event_id']] = $row;

        return true;
    }

    public function updateEvent(string $eventId, array $fields): void
    {
        $this->events[$eventId] = $fields + $this->events[$eventId];
    }

    public function recentDeliveries(int $limit): array
    {
        return array_slice(array_values($this->deliveries), 0, $limit);
    }
}
