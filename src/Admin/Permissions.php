<?php

declare(strict_types=1);

namespace TasteLab\Admin;

use Sunrice\Admin\Panel;
use Sunrice\Admin\Permissions\Permission;

/**
 * Taste Lab permissions (SPEC §4) and default role definitions.
 */
final class Permissions
{
    public const string LIBRARY_MANAGE = 'taste.library.manage';

    /**
     * Added alongside SPEC §4 permissions so Designer can read Library
     * without having taste.library.manage, while Viewer cannot.
     */
    public const string LIBRARY_VIEW = 'taste.library.view';

    public const string TAXONOMY_MANAGE = 'taste.taxonomy.manage';

    public const string PROJECTS_MANAGE = 'taste.projects.manage';

    public const string PROJECTS_VIEW = 'taste.projects.view';

    public const string CREATE_RUN = 'taste.create.run';

    public const string SETTINGS_MANAGE = 'taste.settings.manage';

    /** @return list<Permission> */
    public static function all(): array
    {
        return [
            Permission::make(self::PROJECTS_VIEW, 'View projects, profiles and generations', 'Projects'),
            Permission::make(self::PROJECTS_MANAGE, 'Create projects and run, reset or review evaluations', 'Projects')
                ->short('Manage'),
            Permission::make(self::CREATE_RUN, 'Run the Create engine for a project', 'Projects')
                ->short('Run Create'),
            Permission::make(self::LIBRARY_VIEW, 'View the design library and coverage dashboard', 'Library'),
            Permission::make(self::LIBRARY_MANAGE, 'Manage library sources, crawl runs, review queue and design tags', 'Library')
                ->short('Manage'),
            Permission::make(self::TAXONOMY_MANAGE, 'Manage the design taxonomy and trigger re-tagging', 'Taxonomy')
                ->short('Manage'),
            Permission::make(self::SETTINGS_MANAGE, 'Manage Taste Lab tiers, budgets, defaults and AI logs', 'Taste Lab')
                ->short('Manage'),
        ];
    }

    /** @return array<string, list<string>> */
    public static function defaultRoles(): array
    {
        return [
            'admin' => ['*', '!sunrice.ai.run-commands', '!sunrice.ai.error-log'],
            'designer' => [
                Panel::ACCESS,
                self::PROJECTS_VIEW,
                self::PROJECTS_MANAGE,
                self::CREATE_RUN,
                self::LIBRARY_VIEW,
            ],
            'viewer' => [
                Panel::ACCESS,
                self::PROJECTS_VIEW,
            ],
        ];
    }
}
