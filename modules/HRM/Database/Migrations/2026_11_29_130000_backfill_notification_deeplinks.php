<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Approval pings written before the deep-link fix carry no `url`, so the bell
     * marks them read and goes nowhere. Rebuild the link from the frozen ref pair.
     * Also drops supervisor-mapping rows that point at nobody (null/empty/zero):
     * dead rows the resolver must never see.
     */
    public function up(): void
    {
        if (Schema::hasTable('notifications')) {
            $rows = DB::table('notifications')
                ->where('type', 'like', '%ApprovalNotification')
                ->get(['id', 'data']);

            foreach ($rows as $row) {
                $data = json_decode((string) $row->data, true);

                if (! is_array($data) || isset($data['url'])) {
                    continue;
                }

                $url = match ($data['ref_type'] ?? null) {
                    'leave' => '/hrm/leaves/'.(int) ($data['ref_id'] ?? 0),
                    'overtime' => '/hrm/overtimes/'.(int) ($data['ref_id'] ?? 0),
                    default => null,
                };

                $data['url'] = $url;
                $data['level'] = ($data['decision'] ?? null) === 'Rejected' ? 'danger' : 'info';

                DB::table('notifications')->where('id', $row->id)->update(['data' => json_encode($data)]);
            }
        }

        if (Schema::hasTable('employee_supervisors')) {
            DB::table('employee_supervisors')
                ->whereNull('supervisor_id')
                ->orWhere('supervisor_id', '')
                ->orWhere('supervisor_id', 0)
                ->delete();
        }
    }

    public function down(): void
    {
        // Payload enrichment is additive; nothing to revert.
    }
};
