<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Browser-facing Supabase roles must never read or write the audit ledger.
        // The Laravel server uses its existing privileged database connection.
        DB::statement('ALTER TABLE audit_logs ENABLE ROW LEVEL SECURITY');
        DB::statement('REVOKE ALL PRIVILEGES ON TABLE audit_logs FROM PUBLIC');

        foreach (['anon', 'authenticated'] as $role) {
            if (DB::table('pg_roles')->where('rolname', $role)->exists()) {
                DB::statement("REVOKE ALL PRIVILEGES ON TABLE audit_logs FROM {$role}");
            }
        }
    }

    public function down(): void
    {
        // Do not reopen access to private audit records on rollback.
    }
};
