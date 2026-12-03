<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Layout;

\defined('_JEXEC') or die;

/**
 * Durable layout state for V3 sync.
 *
 * Layout row: id, owner, page_type, name, revision (local), template_id, template_revision,
 *   synced_revision, sync_state ('' | 'creating' | 'pending'), pending (JSON projection).
 * Frozen revision: the native authority confirmed for one remote template revision. It never
 * changes once written; deliveries made against that revision resolve through it.
 */
interface LayoutStore
{
    /** @return array<string, mixed>|null */
    public function layout(int $id): ?array;

    /** @param array<string, mixed> $fields */
    public function updateLayout(int $id, array $fields): void;

    /** @return array<string, mixed>|null the decoded authority */
    public function frozen(string $owner, string $templateId, int $revision): ?array;

    /** @param array<string, mixed> $authority */
    public function freeze(string $owner, string $templateId, int $revision, array $authority): void;
}
