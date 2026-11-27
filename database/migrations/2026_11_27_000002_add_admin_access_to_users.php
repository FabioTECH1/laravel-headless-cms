<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $user = $this->userModel();
        $users = $user->getTable();
        Schema::table($users, fn (Blueprint $table) => $table->boolean('can_access_admin')->default(false));
        DB::table($users)->where('is_admin', true)->update(['can_access_admin' => true]);
        $pivots = config('permission.table_names.model_has_roles', 'model_has_roles');
        $roles = config('permission.table_names.roles', 'roles');
        $roleKey = config('permission.column_names.role_pivot_key') ?: 'role_id';
        $modelKey = config('permission.column_names.model_morph_key', 'model_id');
        $roleClass = config('permission.models.role', \Spatie\Permission\Models\Role::class);
        $rolePrimaryKey = (new $roleClass)->getKeyName();
        if (Schema::hasTable($pivots) && Schema::hasTable($roles)) {
            $staff = DB::table($pivots.' as staff_roles')->join($roles.' as staff_role', 'staff_role.'.$rolePrimaryKey, '=', 'staff_roles.'.$roleKey)
                ->whereIn('staff_roles.model_type', array_unique([$user::class, $user->getMorphClass()]))->where('staff_role.guard_name', 'web')
                ->whereIn('staff_role.name', ['editor', 'author'])->pluck('staff_roles.'.$modelKey);
            DB::table($users)->whereIn($user->getKeyName(), $staff)->update(['can_access_admin' => true]);
        }
    }

    public function down(): void
    {
        Schema::table($this->userModel()->getTable(), fn (Blueprint $table) => $table->dropColumn('can_access_admin'));
    }

    private function userModel(): \Illuminate\Database\Eloquent\Model
    {
        $provider = config('auth.guards.web.provider', 'users');
        $class = config('auth.providers.'.$provider.'.model', \App\Models\User::class);

        return new $class;
    }
};
