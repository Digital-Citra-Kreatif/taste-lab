<?php

declare(strict_types=1);

namespace App\Policies\Taste;

use App\Models\Taste\Project;
use App\Models\User;
use TasteLab\Admin\Permissions;

class ProjectPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permissions::PROJECTS_VIEW);
    }

    public function view(User $user, Project $project): bool
    {
        return $user->can(Permissions::PROJECTS_VIEW);
    }

    public function create(User $user): bool
    {
        return $user->can(Permissions::PROJECTS_MANAGE);
    }

    public function update(User $user, Project $project): bool
    {
        return $user->can(Permissions::PROJECTS_MANAGE);
    }

    public function delete(User $user, Project $project): bool
    {
        return $user->can(Permissions::PROJECTS_MANAGE);
    }

    public function restore(User $user, Project $project): bool
    {
        return $user->can(Permissions::PROJECTS_MANAGE);
    }

    public function manageEvaluation(User $user, Project $project): bool
    {
        return $user->can(Permissions::PROJECTS_MANAGE);
    }
}
