<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Joomla;

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Core\Runner\Lock;
use Joomla\Database\DatabaseInterface;

/** A MySQL named lock: released on RELEASE_LOCK or when the connection ends (a crashed pass). */
final class DbLock implements Lock
{
    public function __construct(private readonly DatabaseInterface $db, private readonly string $name)
    {
    }

    public function acquire(): bool
    {
        // bind() takes a reference, which a readonly property cannot give.
        $name = $this->name;
        $query = $this->db->createQuery()->select('GET_LOCK(:name, 0)')->bind(':name', $name);

        return (string) $this->db->setQuery($query)->loadResult() === '1';
    }

    public function release(): void
    {
        $name = $this->name;
        $query = $this->db->createQuery()->select('RELEASE_LOCK(:name)')->bind(':name', $name);
        $this->db->setQuery($query)->loadResult();
    }
}
