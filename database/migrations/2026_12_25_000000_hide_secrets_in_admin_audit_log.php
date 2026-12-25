<?php

use App\Support\AuditRedactor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::table('v2_admin_audit_log')->select(['id', 'action', 'request_data'])->lazyById(200)
            ->each(function (object $entry): void {
                $data = json_decode((string) $entry->request_data, true);
                if (!is_array($data)) {
                    return;
                }
                $clean = AuditRedactor::clean($data, $entry->action);
                if ($clean !== $data) {
                    DB::table('v2_admin_audit_log')->where('id', $entry->id)
                        ->update(['request_data' => json_encode($clean, JSON_UNESCAPED_UNICODE)]);
                }
            });
    }

    // The secrets are gone on purpose.
    public function down(): void
    {
    }
};
