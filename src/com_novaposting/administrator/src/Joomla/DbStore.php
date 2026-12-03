<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Joomla;

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Core\Store\Store;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Database\QueryInterface;

/**
 * The connector ledger in the extension's tables (#__novaposting_delivery, _attempt, _event).
 * Every value is a bound parameter. Callers hold the pass lock, so check-then-insert is safe.
 */
final class DbStore implements Store
{
    private const DELIVERY = '#__novaposting_delivery';
    private const ATTEMPT = '#__novaposting_attempt';
    private const EVENT = '#__novaposting_event';
    private const INT_COLUMNS = ['needs_fetch', 'tries', 'target_id', 'accepted', 'last_status'];

    public function __construct(private readonly DatabaseInterface $db)
    {
    }

    public function recordDiscovered(string $deliveryId, string $contentItemVersionId, string $sourceSha256, string $remoteCreatedAt, string $now): bool
    {
        $existing = $this->delivery($deliveryId);

        if ($existing === null) {
            $this->insert(self::DELIVERY, [
                'delivery_id' => $deliveryId, 'content_item_version_id' => $contentItemVersionId,
                'source_sha256' => $sourceSha256, 'remote_created_at' => $remoteCreatedAt, 'state' => 'active',
                'needs_fetch' => 1, 'tries' => 0, 'discovered_at' => $now, 'updated_at' => $now,
            ]);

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
        $query = $this->dueQuery($now)->select('*')->order($this->db->quoteName(['discovered_at', 'delivery_id']))->setLimit($limit);

        return array_map([$this, 'typed'], $this->db->setQuery($query)->loadAssocList());
    }

    public function hasDue(string $now): bool
    {
        $query = $this->dueQuery($now)->select('1')->setLimit(1);

        return $this->db->setQuery($query)->loadResult() !== null;
    }

    public function delivery(string $deliveryId): ?array
    {
        return $this->one(self::DELIVERY, ['delivery_id' => $deliveryId]);
    }

    public function updateDelivery(string $deliveryId, array $fields): void
    {
        $this->update(self::DELIVERY, $fields, ['delivery_id' => $deliveryId]);
    }

    public function attempt(string $deliveryId, string $attemptId): ?array
    {
        return $this->one(self::ATTEMPT, ['delivery_id' => $deliveryId, 'attempt_id' => $attemptId]);
    }

    public function attempts(string $deliveryId): array
    {
        $query = $this->select(self::ATTEMPT, ['delivery_id' => $deliveryId])->order($this->db->quoteName(['created_at', 'attempt_id']));

        return array_map([$this, 'typed'], $this->db->setQuery($query)->loadAssocList());
    }

    public function ensureAttempt(string $deliveryId, string $attemptId, string $now): array
    {
        if ($this->attempt($deliveryId, $attemptId) === null) {
            $this->insert(self::ATTEMPT, [
                'delivery_id' => $deliveryId, 'attempt_id' => $attemptId, 'op_state' => 'none', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        return $this->attempt($deliveryId, $attemptId);
    }

    public function updateAttempt(string $deliveryId, string $attemptId, array $fields): void
    {
        $this->update(self::ATTEMPT, $fields, ['delivery_id' => $deliveryId, 'attempt_id' => $attemptId]);
    }

    public function event(string $deliveryId, string $attemptId, string $kind): ?array
    {
        return $this->one(self::EVENT, ['delivery_id' => $deliveryId, 'attempt_id' => $attemptId, 'kind' => $kind]);
    }

    public function insertEvent(array $row): bool
    {
        if ($this->event((string) $row['delivery_id'], (string) $row['attempt_id'], (string) $row['kind']) !== null) {
            return false;
        }

        $this->insert(self::EVENT, $row);

        return true;
    }

    public function updateEvent(string $eventId, array $fields): void
    {
        $this->update(self::EVENT, $fields, ['event_id' => $eventId]);
    }

    public function recentDeliveries(int $limit): array
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['delivery_id', 'content_item_version_id', 'state', 'reason', 'attempt_id', 'tries', 'next_try_at', 'discovered_at', 'updated_at']))
            ->from($this->db->quoteName(self::DELIVERY))
            ->order($this->db->quoteName('updated_at') . ' DESC')
            ->setLimit($limit);

        return $this->db->setQuery($query)->loadAssocList();
    }

    private function dueQuery(string $now): QueryInterface
    {
        $query = $this->db->createQuery()
            ->from($this->db->quoteName(self::DELIVERY))
            ->where($this->db->quoteName('state') . " = 'active'")
            ->where('(' . $this->db->quoteName('next_try_at') . ' IS NULL OR ' . $this->db->quoteName('next_try_at') . ' <= :now)');
        $query->bind(':now', $now);

        return $query;
    }

    /** @param array<string, scalar> $where */
    private function select(string $table, array $where): QueryInterface
    {
        $query = $this->db->createQuery()->select('*')->from($this->db->quoteName($table));
        $this->whereEquals($query, $where);

        return $query;
    }

    /** @param array<string, scalar> $where */
    private function one(string $table, array $where): ?array
    {
        $row = $this->db->setQuery($this->select($table, $where)->setLimit(1))->loadAssoc();

        return \is_array($row) ? $this->typed($row) : null;
    }

    /** @param array<string, mixed> $values */
    private function insert(string $table, array $values): void
    {
        $query = $this->db->createQuery()->insert($this->db->quoteName($table))->columns($this->db->quoteName(array_keys($values)));
        $placeholders = [];
        $i = 0;

        foreach ($values as $value) {
            $placeholders[] = $this->bindValue($query, ':v' . $i++, $value);
        }

        $query->values(implode(', ', $placeholders));
        $this->db->setQuery($query)->execute();
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, scalar> $where
     */
    private function update(string $table, array $fields, array $where): void
    {
        if ($fields === []) {
            return;
        }

        $query = $this->db->createQuery()->update($this->db->quoteName($table));
        $i = 0;

        foreach ($fields as $column => $value) {
            $query->set($this->db->quoteName($column) . ' = ' . $this->bindValue($query, ':s' . $i++, $value));
        }

        $this->whereEquals($query, $where);
        $this->db->setQuery($query)->execute();
    }

    /** @param array<string, scalar> $where */
    private function whereEquals(QueryInterface $query, array $where): void
    {
        $i = 0;

        foreach ($where as $column => $value) {
            $query->where($this->db->quoteName($column) . ' = ' . $this->bindValue($query, ':w' . $i++, $value));
        }
    }

    /** Binds a copy of the value (bind() takes a reference) and returns the placeholder, or NULL. */
    private function bindValue(QueryInterface $query, string $placeholder, mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        $copy = \is_bool($value) ? (int) $value : $value;
        $query->bind($placeholder, $copy, \is_int($copy) ? ParameterType::INTEGER : ParameterType::STRING);

        return $placeholder;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function typed(array $row): array
    {
        foreach (self::INT_COLUMNS as $column) {
            if (\array_key_exists($column, $row) && $row[$column] !== null) {
                $row[$column] = (int) $row[$column];
            }
        }

        return $row;
    }
}
