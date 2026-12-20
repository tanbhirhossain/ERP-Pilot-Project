<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Overtime eligibility was silently disabled for the whole company.
     *
     * The employee import mapped an EMPTY spreadsheet column to allow_overtime=false,
     * the column defaults to false, and the employee form defaults to false — so all
     * 998 employees were OT-blocked and the approval queues could never populate even
     * though attendance recorded thousands of 30min+ overtime days. The activity log
     * proves none of those flags were ever set deliberately (all 998 mentions are the
     * import's own "Employee created" entries), so resetting them is restoring intent,
     * not overriding it.
     *
     * Going forward: eligible unless explicitly blocked. Blocking stays a conscious,
     * per-employee decision in the employee form.
     */
    public function up(): void
    {
        if (! Schema::hasTable('employees') || ! Schema::hasColumn('employees', 'allow_overtime')) {
            return;
        }

        $fixed = DB::table('employees')->where('allow_overtime', 0)->update(['allow_overtime' => 1]);

        Log::info("Overtime eligibility fix: {$fixed} import-blocked employee(s) reset to eligible.");

        // New rows must default to eligible too. Only MySQL can change a column
        // default without a table rebuild, so SQLite (local dev) keeps the old
        // default and relies on the application layers (seeder + form), which now
        // both send explicit eligible values.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE employees ALTER COLUMN allow_overtime SET DEFAULT 1');
        }
    }

    /**
     * The data step is intentionally irreversible: after this migration an explicit
     * block and a former import artifact are indistinguishable, and flipping people
     * back to blocked would silently disable their overtime again.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'mysql' && Schema::hasTable('employees') && Schema::hasColumn('employees', 'allow_overtime')) {
            DB::statement('ALTER TABLE employees ALTER COLUMN allow_overtime SET DEFAULT 0');
        }
    }
};
