# UniServe deployment runbook: December 2026 release

This runbook covers the release that contains the ARTA operational policy, file-specific confidential access, the Manage Service Confidentiality permission and audit actor identity. It describes steps only. Nothing in it has been run against production.

## 1. Before the maintenance window

1. Confirm the production `.env`:
   - `ARTA_LOCAL_MOCK_DATA=false` (the local development file uses `true`, which must never reach production)
   - `ARTA_COUNTING_POLICY_VERSION=office-calendar-operational-v1`, or leave it unset to use the code default
   - `APPOINTMENT_LIFECYCLE_INTEGRATION` set to the value the office has approved
   - the original `APP_KEY` is unchanged
2. Check which of these migrations production has already applied: `php artisan migrate:status --env=migrations`. If migration credentials are not separate, drop `--env=migrations`.
   - `2026_12_04_000001_personnel_assignments`, `2026_12_04_000002_transaction_lifecycles`
   - `2026_12_05_000003_receipt_evidence_columns`
   - `2026_12_06_000001_arta_authority_records`, `2026_12_06_000002_disapproval_notice_timing`
   - `2026_12_08_000001_create_academic_years_table`, `2026_12_08_000002_create_philippine_national_holidays`
   - `2026_12_08_000003_seed_verified_regular_holidays`: this one **writes data** (proclaimed regular holidays with their source URLs). Review its rows against the proclamations before you apply it.
   - `2026_12_08_000004_add_temporary_staff_password_policy`
   - `2026_12_09_000001_create_confidential_file_access`, `2026_12_09_000002_create_oss_announcements`
   - `2026_12_11_000001_add_manage_service_confidentiality_permission`
   - `2026_12_12_000001_add_audit_actor_identity`
3. Run `php artisan migrate --pretend --env=migrations` and review the SQL. Every schema migration above is additive and guarded by `hasTable`/`hasColumn`. None of them drops or rewrites existing columns.

## 2. Backups (required)

Take both backups and verify them before you migrate:

1. `php artisan backup:create`, then `php artisan backup:restore PATH --verify`. Store the file and the matching `APP_KEY` separately, off the application server.
2. A native database dump (`mysqldump --single-transaction --routines`) of the whole schema, including `migrations`. This dump is the rollback point for schema changes. It must include at least `staff_users`, `system_audit`, `personnel_assignments`, `service_catalog`, `office_calendar`, `shared_system_settings`, `queues`, `shared_transactions` and `notification_outbox`.

Record the backup file names, sizes and checksums in the change log.

## 3. Deployment order

1. Put the site in maintenance mode, or stop public traffic. Stop the queue and scheduler workers (`notifications:send`, `arta:monitor`).
2. Deploy the backend code. Run `composer install --no-dev --optimize-autoloader`.
3. Apply the migrations with the authorized schema account: `php artisan migrate --env=migrations --force`.
   - The migrations must run before the new code serves traffic. Without `2026_12_12_000001_add_audit_actor_identity`, the Super Admin audit page (`AuditController::index`) returns 500. Without `2026_12_11_000001`, the service editor cannot change confidentiality for anyone.
   - Without the receipt-evidence columns (`2026_12_05_000003`), `/receipt-evidence` returns 503. The Admin page then falls back to the legacy `/service-records/{id}/arta-evidence` endpoint (see section 6).
4. Run `php artisan config:clear && php artisan config:cache`, then `php artisan route:cache`.
5. Deploy the frontend bundle (`Admin`, `Super Admin`, `shared`, `User`, `Landing`).
6. Restart the workers and the scheduler. Confirm `arta:monitor` is registered every minute.
7. Smoke-check:
   - the Super Admin audit page loads
   - `/api/arta-dashboard` responds
   - an Admin opens one confidential file through a granted file permission
   - an anonymous request to `/api/queue/{id}/feedback` returns 401
8. Leave maintenance mode.

## 4. Manage Service Confidentiality: explicit grant

`2026_12_11_000001` adds `staff_users.manage_service_confidentiality` with default `false`. After migration, **no account holds it**, so no Admin can turn a service's confidentiality on or off until it is granted.

- The permission applies to Admin accounts only. `PUT /api/services/{key}` is Admin-only, and `/api/admins/{id}` edits Admin accounts only. Super Admins do not hold or need it.
- Grant procedure, after deployment:
  1. The office names the Admin(s) authorized to change service confidentiality. Record the approving document or reference.
  2. A Super Admin signs in, confirms their password, and opens **Super Admin → Admin Management**.
  3. Open each authorized Admin, enable **Manage Service Confidentiality** and enter the reason (5–500 characters; quote the approval reference).
  4. The server requires recent password confirmation and a reason of at least 5 non-blank characters. Each actual grant or revocation writes a server-side `system_audit` entry (`source=server`, category `Accounts`, action `Granted/Revoked Manage Service Confidentiality`). The entry is written in the same transaction as the change, so if the audit write fails the change is rolled back. It records:
     - the acting Super Admin's id, name, email and role
     - the affected Admin as the target id and full name
     - the before/after state and the trimmed reason
     - the server timestamp

     A request that leaves the permission unchanged writes no entry. The generic server entry "Admin account updated" is also still written after the response; it lists every changed field, including this permission and the reason. The browser's own activity entry is written separately with `source=browser` and cannot overwrite either server entry.
  5. Verify: in **Super Admin → Audit**, confirm a `Granted Manage Service Confidentiality` entry exists for each authorized Admin, with the correct actor and reason.
- Do not grant the permission with a direct SQL update. That bypasses password confirmation and the server audit entry.
- Rollback note: `down()` drops the column, which erases every grant. After a rollback the grants have to be made again.

## 5. Audit actor identity

`2026_12_12_000001` adds nullable `system_audit.actor_email` (120) and `system_audit.actor_role` (20).

- Existing audit rows keep `NULL` in both columns. They are not backfilled, and older entries are identified by `actor_id` alone.
- `SystemAudit::record` fills the columns only when they exist, so writes are safe before and after the migration. The audit list endpoint, however, requires the columns.
- Rollback note: `down()` drops both columns and loses the actor identity captured since deployment. Prefer restoring from backup over rolling back.

## 6. Legacy ARTA evidence endpoint

`POST /service-records/{id}/arta-evidence` (`ServiceRecordController::recordArtaEvidence`) returns 409 whenever the receipt-evidence columns exist. The only caller is the pre-migration fallback in `Admin/admin.js`: `recordCanonicalReceipt` calls `recordArtaReceipt` when `/receipt-evidence` returns 503. No other frontend, integration, documentation or external client in the repository calls it.

To remove the endpoint safely, wait until production confirms `2026_12_05_000003_receipt_evidence_columns` is applied. Then, in one change:

- remove the route
- remove `recordArtaEvidence`
- remove `recordArtaReceipt` and the 503 fallback branch in `Admin/admin.js`
- remove the obsolete AppointmentTest cases that target the endpoint

Keep `/receipt-evidence/{kind}/{id}` and its tests.

## 7. Rollback

1. Enter maintenance mode and stop the workers.
2. Redeploy the previous code and frontend bundles.
3. Leave the additive columns in place. The previous code ignores them. Roll back a migration only if it is the cause of the failure, and note the data loss described above.
4. If data is damaged, restore from the verified backup taken in section 2.
