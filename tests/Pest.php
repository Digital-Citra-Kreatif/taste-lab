<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Sunrice\Admin\Actions\Permissions\SeedRoles;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(function (): void {
        app(SeedRoles::class)->handle();
    })
    ->in('Feature');

pest()->extend(TestCase::class)
    ->in('Unit');
