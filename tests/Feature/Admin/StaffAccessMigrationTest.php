<?php

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ConfiguredStaffMigrationUser extends User
{
    protected $table = 'users';
}

afterEach(function () {
    Relation::morphMap([], false);
    Relation::requireMorphMap(false);
});

it('backfills only legacy admins and web editorial pivots without altering privileges or roles', function () {
    seedCmsRoles();
    $admin = cmsUser('super-admin', ['is_admin' => true]);
    $editor = cmsUser('editor');
    $author = cmsUser('author', ['suspended_at' => now()]);
    $viewer = cmsUser('viewer');
    $custom = User::factory()->create();
    $custom->givePermissionTo('edit-content');
    $otherGuard = \Spatie\Permission\Models\Role::create(['name' => 'author', 'guard_name' => 'api']);
    DB::table('model_has_roles')->insert(['role_id' => $otherGuard->id, 'model_type' => User::class, 'model_id' => $viewer->id]);
    $roles = DB::table('model_has_roles')->orderBy('role_id')->orderBy('model_id')->get()->toJson();
    $migration = require database_path('migrations/2026_11_27_000002_add_admin_access_to_users.php');
    $migration->down();
    $migration->up();
    foreach ([$admin, $editor, $author] as $staff) {
        expect($staff->fresh()->can_access_admin)->toBeTrue();
    }
    foreach ([$viewer, $custom] as $public) {
        expect($public->fresh()->can_access_admin)->toBeFalse();
    }
    expect($editor->fresh()->is_admin)->toBeFalse();
    expect($author->fresh()->is_admin)->toBeFalse();
    expect(DB::table('model_has_roles')->orderBy('role_id')->orderBy('model_id')->get()->toJson())->toBe($roles);
    $migration->down();
    expect(\Illuminate\Support\Facades\Schema::hasColumn('users', 'can_access_admin'))->toBeFalse();
    $migration->up();
});

it('backfills mapped editorial users without admitting unrelated morph types', function () {
    seedCmsRoles();
    Relation::enforceMorphMap(['cms-user' => User::class]);
    $editor = cmsUser('editor');
    $public = cmsUser('viewer');
    $editorRole = DB::table('roles')->where('name', 'editor')->where('guard_name', 'web')->value('id');
    DB::table('model_has_roles')->insert(['role_id' => $editorRole, 'model_type' => 'unrelated-model', 'model_id' => $public->id]);
    $migration = require database_path('migrations/2026_11_27_000002_add_admin_access_to_users.php');
    $migration->down();
    $migration->up();
    expect($editor->fresh()->can_access_admin)->toBeTrue();
    expect($editor->fresh()->is_admin)->toBeFalse();
    expect($public->fresh()->can_access_admin)->toBeFalse();
});

it('uses the configured auth model morph identity for staff backfill', function () {
    seedCmsRoles();
    config(['auth.providers.users.model' => ConfiguredStaffMigrationUser::class]);
    Relation::morphMap(['staff-user' => ConfiguredStaffMigrationUser::class], false);
    $staff = ConfiguredStaffMigrationUser::create(['name' => 'Configured staff', 'email' => 'configured@example.test', 'password' => 'password']);
    $staff->assignRole('author');
    $public = User::factory()->create();
    $role = DB::table('roles')->where('name', 'author')->where('guard_name', 'web')->value('id');
    DB::table('model_has_roles')->insert(['role_id' => $role, 'model_type' => User::class, 'model_id' => $public->id]);
    $migration = require database_path('migrations/2026_11_27_000002_add_admin_access_to_users.php');
    $migration->down();
    $migration->up();
    expect($staff->fresh()->can_access_admin)->toBeTrue();
    expect($public->fresh()->can_access_admin)->toBeFalse();
});

it('uses configured permission table and pivot key names', function () {
    seedCmsRoles();
    $staff = cmsUser('editor');
    Schema::create('staff_role_definitions', function ($table) {
        $table->unsignedBigInteger('id')->primary();
        $table->string('name');
        $table->string('guard_name');
    });
    Schema::create('staff_role_assignments', function ($table) {
        $table->unsignedBigInteger('assigned_role');
        $table->string('model_type');
        $table->string('subject_id');
    });
    $role = DB::table('roles')->where('name', 'editor')->where('guard_name', 'web')->first();
    DB::table('staff_role_definitions')->insert(['id' => $role->id, 'name' => $role->name, 'guard_name' => $role->guard_name]);
    DB::table('staff_role_assignments')->insert(['assigned_role' => $role->id, 'model_type' => User::class, 'subject_id' => $staff->id]);
    config(['permission.table_names.roles' => 'staff_role_definitions', 'permission.table_names.model_has_roles' => 'staff_role_assignments', 'permission.column_names.role_pivot_key' => 'assigned_role', 'permission.column_names.model_morph_key' => 'subject_id']);
    $migration = require database_path('migrations/2026_11_27_000002_add_admin_access_to_users.php');
    $migration->down();
    $migration->up();
    expect($staff->fresh()->can_access_admin)->toBeTrue();
    expect(DB::table('staff_role_assignments')->count())->toBe(1);
});
