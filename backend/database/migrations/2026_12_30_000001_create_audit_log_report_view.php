<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // PostgreSQL only: the tests use SQLite.
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement(<<<'SQL'
            create or replace view public.audit_log_report
            with (security_invoker = true) as
            select a.id,
                   a.created_at at time zone 'Asia/Kuala_Lumpur' as time_my,
                   u.name, u.email, a.actor_role, a.action,
                   a.subject_type, a.subject_id, a.details, a.ip_address
            from public.audit_logs a
            left join public.users u on u.id = a.actor_id
        SQL);

        // These two roles exist on Supabase.
        DB::statement('revoke all on public.audit_log_report from anon, authenticated');
    }

    public function down(): void
    {
        DB::statement('drop view if exists public.audit_log_report');
    }
};