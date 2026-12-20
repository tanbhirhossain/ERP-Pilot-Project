<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * E2E BUG-008: grant the Manager role payroll.loans.approve so the
     * configured Manager approval stage is decidable out-of-box. Managers
     * gain read + decide only (EnsureLoanReviewer); loan creation, bulk
     * allocation and ledger posting stay behind payroll.loans.manage.
     */
    public function up(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('permissions') || ! Schema::hasTable('role_has_permissions')) {
            return;
        }

        $role = DB::table('roles')->where('name', 'Manager')->first();
        $perm = DB::table('permissions')->where('name', 'payroll.loans.approve')->first();

        if (! $role || ! $perm) {
            return;
        }

        $exists = DB::table('role_has_permissions')
            ->where('role_id', $role->id)
            ->where('permission_id', $perm->id)
            ->exists();

        if (! $exists) {
            DB::table('role_has_permissions')->insert([
                'permission_id' => $perm->id,
                'role_id' => $role->id,
            ]);
        }

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Additive reviewer grant; kept on rollback so approvals never re-deadlock.
    }
};
