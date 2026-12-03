<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Runner;

\defined('_JEXEC') or die;

final class PassResult
{
    /** @var array<string, int> */
    public array $counts = [
        'discovered' => 0,
        'fetched' => 0,
        'published' => 0,
        'failed' => 0,
        'held' => 0,
        'events_accepted' => 0,
    ];

    public function __construct(public string $status, public string $message = '')
    {
    }

    public function bump(string $counter): void
    {
        $this->counts[$counter] = ($this->counts[$counter] ?? 0) + 1;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['status' => $this->status, 'message' => $this->message] + $this->counts;
    }
}
