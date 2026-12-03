<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Tests\Support;

use InSpace\Component\NovaPosting\Administrator\Core\Delivery\Snapshot;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\ConfirmedFailure;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\Reconciled;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\WritePlan;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\Writer;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\WriteResult;

/** A native "CMS" of numbered posts. Each apply() writes; reconcile() inspects what landed. */
final class FakeWriter implements Writer
{
    /** @var array<int, string> post id => witness of the content written */
    public array $posts = [];
    public int $applies = 0;
    public ?string $planFailure = null;
    /** @var \Throwable|null thrown by the next apply() after it wrote (commit then crash) */
    public ?\Throwable $crashAfterWrite = null;
    /** @var \Throwable|null thrown by the next apply() before it wrote */
    public ?\Throwable $crashBeforeWrite = null;
    public bool $reconcileUnknown = false;

    public function plan(Snapshot $snapshot): WritePlan
    {
        if ($this->planFailure !== null) {
            throw new ConfirmedFailure($this->planFailure);
        }

        return new WritePlan('fake_post', null, hash('sha256', (string) $snapshot->text('content')), null);
    }

    public function apply(WritePlan $plan, Snapshot $snapshot): WriteResult
    {
        if ($this->crashBeforeWrite !== null) {
            $e = $this->crashBeforeWrite;
            $this->crashBeforeWrite = null;

            throw $e;
        }
        ++$this->applies;
        $id = count($this->posts) + 1;
        $this->posts[$id] = $plan->witness;
        if ($this->crashAfterWrite !== null) {
            $e = $this->crashAfterWrite;
            $this->crashAfterWrite = null;

            throw $e;
        }

        return $this->resultFor($id);
    }

    public function reconcile(WritePlan $plan, Snapshot $snapshot): Reconciled
    {
        if ($this->reconcileUnknown) {
            return Reconciled::unknown();
        }
        $id = array_search($plan->witness, $this->posts, true);

        return $id === false ? Reconciled::notApplied() : Reconciled::committed($this->resultFor((int) $id));
    }

    private function resultFor(int $id): WriteResult
    {
        return new WriteResult($id, 'fake_post:' . $id, new \DateTimeImmutable('2026-12-03T12:00:05Z'), [
            'url' => 'https://www.example.test/blog/post-' . $id, 'url_status' => 'provisional', 'cms_status' => 'draft',
            'native' => ['system' => 'joomla', 'type' => 'fake_post', 'id' => (string) $id],
        ]);
    }
}
