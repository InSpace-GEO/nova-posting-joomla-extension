<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Joomla;

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Core\Runner\Settings;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Settings in the extension's own table, not the component parameters: reads are never served
 * from a request-start cache (the polling checkpoint must be current once the lock is held), and
 * the token and webhook secret are stored encrypted (SecretBox).
 */
final class DbSettings implements Settings
{
    private const TABLE = '#__novaposting_setting';
    private const SECRET = [Settings::TOKEN => true, Settings::WEBHOOK_SECRET => true];

    public function __construct(private readonly DatabaseInterface $db, private readonly SecretBox $box)
    {
    }

    public function get(string $key): ?string
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('value'))
            ->from($this->db->quoteName(self::TABLE))
            ->where($this->db->quoteName('name') . ' = :name')
            ->bind(':name', $key);
        $value = $this->db->setQuery($query)->loadResult();

        if ($value === null) {
            return null;
        }

        return isset(self::SECRET[$key]) ? $this->box->open((string) $value) : (string) $value;
    }

    public function set(string $key, ?string $value): void
    {
        $delete = $this->db->createQuery()
            ->delete($this->db->quoteName(self::TABLE))
            ->where($this->db->quoteName('name') . ' = :name')
            ->bind(':name', $key);

        if ($value === null) {
            $this->db->setQuery($delete)->execute();

            return;
        }

        if (isset(self::SECRET[$key])) {
            $value = $this->box->seal($value);
        }

        $update = $this->db->createQuery()
            ->update($this->db->quoteName(self::TABLE))
            ->set($this->db->quoteName('value') . ' = :value')
            ->where($this->db->quoteName('name') . ' = :name')
            ->bind(':value', $value)
            ->bind(':name', $key);
        $this->db->setQuery($update)->execute();

        if ($this->db->getAffectedRows() > 0 || $this->exists($key)) {
            return;
        }

        $insert = $this->db->createQuery()
            ->insert($this->db->quoteName(self::TABLE))
            ->columns($this->db->quoteName(['name', 'value']))
            ->values(':name, :value')
            ->bind(':name', $key)
            ->bind(':value', $value);
        $this->db->setQuery($insert)->execute();
    }

    private function exists(string $key): bool
    {
        $query = $this->db->createQuery()
            ->select('1')
            ->from($this->db->quoteName(self::TABLE))
            ->where($this->db->quoteName('name') . ' = :name')
            ->bind(':name', $key);

        return $this->db->setQuery($query)->loadResult() !== null;
    }
}
