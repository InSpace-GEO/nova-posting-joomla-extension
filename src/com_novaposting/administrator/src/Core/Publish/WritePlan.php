<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Publish;

\defined('_JEXEC') or die;

final class WritePlan
{
    /**
     * @param string $witness SHA-256 of what apply() writes, so reconcile() can recognise our own write
     * @param string|null $priorValue JSON of the native values apply() replaces, kept for restore
     */
    public function __construct(
        public readonly string $targetType,
        public readonly ?int $targetId,
        public readonly string $witness,
        public readonly ?string $priorValue,
    ) {
    }
}
