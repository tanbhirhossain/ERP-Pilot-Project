<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * E2E BUG-001/BUG-005: the HR Admin role could see (then 403 on) the
     * Employees pages and could open the leave form but never submit it —
     * the role held leaves.view/approve but no employees or leaves.manage
     * grant. Give HR Admin the deliberate operational set it needs to run
     * the HR desk. Idempotent: only missing grants are inserted.
     */
    public function up(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('permissions') || ! Schema::hasTable('role_has_permissions')) {
            return;
        }

        $role = DB::table('roles')->where('name', 'HR Admin')->first();

        if (! $role) {
            return;
        }

        $grants = [
            'hrm.view',
            'hrm.organization.view',
            'hrm.departments.view',
            'hrm.designations.view',
            'hrm.employees.view',
            'hrm.employees.manage',
            'hrm.leaves.manage',
            'hrm.regularizations.view',
            'hrm.regularizations.manage',
            'hrm.attendance.view',
        ];

        $permIds = DB::table('permissions')->whereIn('name', $grants)->pluck('id', 'name');
        $have = DB::table('role_has_permissions')
            ->where('role_id', $role->id)
            ->whereIn('permission_id', $permIds->values())
            ->pluck('permission_id')
            ->all();

        foreach ($permIds as $name => $id) {
            if (! in_array($id, $have, true)) {
                DB::table('role_has_permissions')->insert([
                    'permission_id' => $id,
                    'role_id' => $role->id,
                ]);
            }
        }

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Operational grants are additive and safe to keep; removing them
        // could re-lock the HR desk on rollback, so down() is a no-op.
    }
};
