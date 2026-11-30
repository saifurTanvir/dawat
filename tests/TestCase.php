<?php

namespace Tests;

use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    /** Roles must exist before users can be given one (applies with RefreshDatabase). */
    protected bool $seed = true;

    protected string $seeder = RoleSeeder::class;

    /**
     * F119: the migration opens posts in Badda only. Tests start with no area ticked
     * ("no limit"), so factory posts in any area show; F119's own tests tick areas.
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (isset(class_uses_recursive($this)[RefreshDatabase::class]) && Schema::hasColumn('areas', 'posts_open')) {
            DB::table('areas')->update(['posts_open' => false]);
        }
    }
}
