<?php

declare(strict_types=1);

namespace TasteLab\Ai\Exceptions;

use RuntimeException;

/**
 * Thrown when an AI spend cap is reached before queuing or running a task (SPEC §11.4).
 */
final class BudgetExceededException extends RuntimeException
{
    public const string BUDGET_GLOBAL_DAILY = 'global_daily';

    public const string BUDGET_CURATION_MONTHLY = 'curation_monthly';

    public const string BUDGET_PROJECT_CREATE = 'project_create';

    public function __construct(
        public readonly string $budgetType,
        public readonly float $spentUsd,
        public readonly float $capUsd,
        public readonly ?string $projectId = null,
        string $message = '',
    ) {
        if ($message === '') {
            $scopeLabel = match ($budgetType) {
                self::BUDGET_GLOBAL_DAILY => 'Global daily AI budget',
                self::BUDGET_CURATION_MONTHLY => 'Monthly curation AI budget',
                self::BUDGET_PROJECT_CREATE => 'Project Create AI budget'.($projectId !== null ? " for project [{$projectId}]" : ''),
                default => "AI budget [{$budgetType}]",
            };

            $message = sprintf(
                '%s exceeded: spent $%.4f of $%.2f cap.',
                $scopeLabel,
                $spentUsd,
                $capUsd,
            );
        }

        parent::__construct($message);
    }
}
