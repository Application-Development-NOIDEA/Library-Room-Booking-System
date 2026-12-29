# KAN-43 — Security & role-access test record

Jira: https://syamarsya4.atlassian.net/browse/KAN-43  
Scope: Laravel Sanctum roles, booking ownership, staff AI access, and Supabase RLS.

## 1. Automated Laravel tests

New test suite: `backend/tests/Feature/Sprint5SecurityAccessTest.php`

| Case | Expected |
| --- | --- |
| Unauthenticated requests to private endpoints | 401 |
| Student tries staff reports, booking management, AI review, summaries | 403 |
| Staff tries student-only booking, waiting list and AI suggestion endpoints | 403 |
| Student guesses another student's booking ID | 403 for cancel/extension, 404 for QR issue/status |
| Student requests their own booking data | 200, only own row |
| Staff accesses authorized dashboards | 200, no configured AI secret in responses |

Existing related suites: `BookingTest.php`, `BookingQrTest.php`, `StaffIssueReviewTest.php`, `AiSecurityTest.php`, `AuditLogTest.php`.

**Run from `backend/`:**

```powershell
php artisan test tests/Feature/Sprint5SecurityAccessTest.php
php artisan test tests/Feature/AiSecurityTest.php tests/Feature/BookingQrTest.php tests/Feature/StaffIssueReviewTest.php
```

`backend/phpunit.xml` targets SQLite in-memory for tests. Check the test environment before running; do not run migrations, destructive SQL, or stress testing against the shared Supabase database.

**Execution record:** NOT RUN in this review environment; attach passing CLI output before marking KAN-43 Done.

## 2. Read-only Supabase audit (30 December 2026)

Project: LIBRARY ROOM BOOKING SYSTEM (Supabase project ID suffix `veeqc`).

Read-only inspection of 21 `public` tables found RLS enabled and zero policies on each. For the inspected tables, `anon` and `authenticated` did not have direct table CRUD privileges. This can be an appropriate deny-by-default design because Laravel handles authorization and connects directly to PostgreSQL.

**Important:** Laravel PostgreSQL connections can bypass this RLS boundary depending on the DB role. Application-level ownership and role checks remain mandatory.

```sql
-- Review-only. Run in Supabase SQL Editor; DO NOT add permissive policies blindly.
select c.relname as table_name,
       c.relrowsecurity as rls_enabled,
       (select count(*) from pg_policies p
         where p.schemaname='public' and p.tablename=c.relname) as policy_count,
       has_table_privilege('anon', c.oid, 'SELECT, INSERT, UPDATE, DELETE') as anon_crud,
       has_table_privilege('authenticated', c.oid, 'SELECT, INSERT, UPDATE, DELETE') as auth_crud
from pg_class c
join pg_namespace n on n.oid=c.relnamespace
where n.nspname='public' and c.relkind in ('r','p')
order by c.relname;
```

### Open security finding

The function `public.rls_auto_enable()` is marked executable by both `anon` and `authenticated` in the current permission metadata. Supabase Security Advisor flags its public `SECURITY DEFINER` exposure. **Do not treat the project as fully security-cleared while this warning is unresolved.**

- Remediation guide: https://supabase.com/docs/guides/database/database-linter?lint=0028_anon_security_definer_function_executable
- Inspect who uses the function and the event trigger; restrict EXECUTE on this function from untrusted roles in a reviewed migration or staging first.
- Re-run Security Advisor and permission audit after correction. Avoid changing production DB privileges as part of automated tests.

Other advisory: `btree_gist` extension is installed in `public`; assess moving it to a dedicated schema in a separately reviewed migration.

## 3. Evidence & acceptance

- [x] Security controls and potential public DB exposure assessed read-only.
- [x] Automated test coverage added to feature branch.
- [ ] PHPUnit/Pest tests passed locally with screenshots/CLI output.
- [ ] Verify positive staff/student UI paths with designated test accounts.
- [ ] Review and resolve/accept `rls_auto_enable()` advisory.
- [ ] Attach Supabase Advisor screenshot (do not expose credentials).
- [ ] Attach results to Jira and have task owner/team review.
