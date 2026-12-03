<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Joomla\Layout;

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Core\Layout\LayoutStore;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/** Layouts and their frozen revisions in #__novaposting_layout and #__novaposting_layout_revision. */
final class DbLayoutStore implements LayoutStore
{
    private const LAYOUT = '#__novaposting_layout';
    private const REVISION = '#__novaposting_layout_revision';

    public function __construct(private readonly DatabaseInterface $db, private readonly \Closure $now)
    {
    }

    public function layout(int $id): ?array
    {
        $query = $this->db->createQuery()->select('*')->from($this->db->quoteName(self::LAYOUT))
            ->where($this->db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER);
        $row = $this->db->setQuery($query)->loadAssoc();

        return \is_array($row) ? self::typed($row) : null;
    }

    /** @return list<array<string, mixed>> the layouts of one connection */
    public function layouts(string $owner): array
    {
        $query = $this->db->createQuery()->select('*')->from($this->db->quoteName(self::LAYOUT))
            ->where($this->db->quoteName('owner') . ' = :owner')->bind(':owner', $owner)
            ->order($this->db->quoteName('page_type'));

        return array_map([self::class, 'typed'], $this->db->setQuery($query)->loadAssocList());
    }

    /** @param array<string, mixed> $values @return int the new layout's id */
    public function createLayout(array $values): int
    {
        $now = ($this->now)()->format('Y-m-d H:i:s');
        $row = (object) ($values + ['created_at' => $now, 'updated_at' => $now]);
        $this->db->insertObject(self::LAYOUT, $row, 'id');

        return (int) $row->id;
    }

    public function updateLayout(int $id, array $fields): void
    {
        if ($fields === []) {
            return;
        }

        $fields['updated_at'] = ($this->now)()->format('Y-m-d H:i:s');
        $query = $this->db->createQuery()->update($this->db->quoteName(self::LAYOUT));
        // bind() keeps a reference: each value needs its own slot, not one reused loop variable.
        $bound = [];
        $i = 0;

        foreach ($fields as $column => $value) {
            if ($value === null) {
                $query->set($this->db->quoteName($column) . ' = NULL');

                continue;
            }

            $bound[$i] = \is_int($value) ? $value : (string) $value;
            $query->set($this->db->quoteName($column) . ' = :v' . $i)
                ->bind(':v' . $i, $bound[$i], \is_int($bound[$i]) ? ParameterType::INTEGER : ParameterType::STRING);
            ++$i;
        }

        $query->where($this->db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER);
        $this->db->setQuery($query)->execute();
    }

    public function frozen(string $owner, string $templateId, int $revision): ?array
    {
        $query = $this->db->createQuery()->select($this->db->quoteName('authority'))->from($this->db->quoteName(self::REVISION))
            ->where($this->db->quoteName('owner') . ' = :owner')
            ->where($this->db->quoteName('template_id') . ' = :template')
            ->where($this->db->quoteName('template_revision') . ' = :revision')
            ->bind(':owner', $owner)
            ->bind(':template', $templateId)
            ->bind(':revision', $revision, ParameterType::INTEGER);
        $authority = $this->db->setQuery($query)->loadResult();

        return $authority !== null ? json_decode((string) $authority, true, 512, JSON_THROW_ON_ERROR) : null;
    }

    public function freeze(string $owner, string $templateId, int $revision, array $authority): void
    {
        $json = json_encode($authority, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $now = ($this->now)()->format('Y-m-d H:i:s');
        $query = $this->db->createQuery()->insert($this->db->quoteName(self::REVISION))
            ->columns($this->db->quoteName(['owner', 'template_id', 'template_revision', 'authority', 'created_at']))
            ->values(':owner, :template, :revision, :authority, :created')
            ->bind(':owner', $owner)
            ->bind(':template', $templateId)
            ->bind(':revision', $revision, ParameterType::INTEGER)
            ->bind(':authority', $json)
            ->bind(':created', $now);
        $this->db->setQuery($query)->execute();
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function typed(array $row): array
    {
        foreach (['id', 'catid', 'example_id', 'revision', 'template_revision', 'synced_revision'] as $column) {
            if (isset($row[$column])) {
                $row[$column] = (int) $row[$column];
            }
        }

        $row['rules'] = json_decode((string) $row['rules'], true) ?: [];

        return $row;
    }
}
