<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Publish;

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Core\Delivery\Snapshot;

/**
 * Writes one delivery into one native Joomla object.
 *
 * plan() must not mutate anything; it resolves the target and throws ConfirmedFailure when the
 * delivery cannot be written here (no such category, unknown language, ...). The runner persists
 * the plan as the operation marker before apply(). If apply() throws or the process dies, the
 * marker stays 'started' and the next pass calls reconcile() before any other write.
 */
interface Writer
{
    /** @throws ConfirmedFailure */
    public function plan(Snapshot $snapshot): WritePlan;

    /** @throws ConfirmedFailure when the write was refused before anything changed */
    public function apply(WritePlan $plan, Snapshot $snapshot): WriteResult;

    public function reconcile(WritePlan $plan, Snapshot $snapshot): Reconciled;
}
