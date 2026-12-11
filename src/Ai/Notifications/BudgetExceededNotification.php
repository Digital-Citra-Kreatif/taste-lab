<?php

declare(strict_types=1);

namespace TasteLab\Ai\Notifications;

use Illuminate\Notifications\Notification;
use TasteLab\Ai\Exceptions\BudgetExceededException;

/**
 * Database notification sent to Taste Lab admins when an AI spend cap is hit (SPEC §11.4).
 */
final class BudgetExceededNotification extends Notification
{
    public function __construct(
        public readonly string $budgetType,
        public readonly float $spentUsd,
        public readonly float $capUsd,
        public readonly ?string $projectId = null,
        public readonly string $message = '',
    ) {}

    public static function fromException(BudgetExceededException $exception): self
    {
        return new self(
            budgetType: $exception->budgetType,
            spentUsd: $exception->spentUsd,
            capUsd: $exception->capUsd,
            projectId: $exception->projectId,
            message: $exception->getMessage(),
        );
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'budget_type' => $this->budgetType,
            'spent_usd' => round($this->spentUsd, 6),
            'cap_usd' => round($this->capUsd, 2),
            'project_id' => $this->projectId,
            'message' => $this->message,
        ];
    }
}
