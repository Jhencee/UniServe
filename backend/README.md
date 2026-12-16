# UniServe

Super Admin health, access review, backup scope, deployment prerequisites and safe recovery steps are documented in [Super Admin oversight and recovery](docs/super-admin-recovery.md).

Laravel API and static portals for visitors, Admin and Super Admin. Portal entry points are Landing/landing.html, User/user.html, Admin/admin.html and Super Admin/superadmin.html in the parent directory.

New installations create their first account with `php artisan portal:create-super-admin`; migrations do not install default credentials.

Audit entries created by the server are distinct from browser-reported activity. Restrict database access and retain encrypted backups outside the application server; the database audit table alone is not tamper-proof. When clearing test visits, preserve `system_audit` and `calendar_audit` unless their deletion is explicitly intended.

## Setup and services

Keep runtime settings in .env; use .env.example as the configuration reference. Preserve the original APP_KEY: encrypted records, backups, tokens and email indexes depend on it. Never commit credentials or regenerate an existing key.

Install PHP dependencies with composer install. Apply migrations using the authorized schema account; installations with separate migration credentials use php artisan migrate --env=migrations. Keep database recovery files and migration history.

The PHP ZIP and fileinfo extensions are required to validate filled-out DOCX and other example files. The service editor accepts up to ten blank forms and ten examples of 2 MB each in one request. Appointments accept up to two files per requirement, 5 MB per file, 60 files and 40 MB total; corrected versions also count toward the 40 MB stored-document limit. Set PHP `post_max_size` and the web server or proxy request-body limit to at least 64 MB, MySQL `max_allowed_packet` to at least 128 MB, and PHP `memory_limit` to at least 512 MB. Encoded and encrypted payloads are larger than the original files. Confirm the limits on the actual API and database servers before testing maximum-size uploads; PHP CLI settings may differ from web-server settings.

Serve the frontend over HTTP/HTTPS. shared/api-config.js selects the API address; window.UNISERVE_API_BASE can override it before that script loads. Configure FRONTEND_ORIGINS and REVERB_ALLOWED_ORIGINS for the deployment. Use HTTPS and supervised services in production.

For local development, run these commands from backend in separate terminals:

    php artisan serve --host=127.0.0.1 --port=8000
    php artisan queue:work --queue=mail-verification,realtime,default --sleep=1 --tries=3 --timeout=60
    php artisan reverb:start --host=127.0.0.1 --port=8080
    php artisan schedule:work

The worker delivers queued mail and broadcasts. The scheduler handles reminders, no-shows, permission expiry, cutoff notices and previous-day queue closure. Configure SMTP and Turnstile in .env. Browser alerts require an open portal and notification permission.

The Super Admin Working Calendar uses locally stored regular national holiday records sourced from official presidential proclamations. The additive `2026_12_08_000003_seed_verified_regular_holidays` migration prepopulates the ten annual regular holidays for 2026 and 2027, plus 2026 Eid’l Fitr and Eid’l Adha after their dates were declared by separate proclamations. The 2027 Eid dates were not yet declared and are not assumed. This is regular-holiday coverage, not a complete verified working calendar: special/local holidays, work suspensions, and university closures must be recorded as authorized calendar exceptions. No live holiday fetch or recurring holiday synchronization job is used. New ARTA calculations incorporate verified regular holidays and authorized non-working exceptions into their stored calendar snapshot; special working holidays are not automatically excluded, and existing deadline snapshots are not rewritten. Calendar exceptions remain versioned and require an official basis.

ARTA monitoring runs as `arta:monitor` every minute through the scheduler. On Windows the existing supervised `schedule:work` process provides it; on other hosts run `php artisan schedule:run` every minute. Verify the scheduler heartbeat in System Health and run `php artisan schedule:list` to inspect the schedule. Set `ARTA_REMINDER_WORKING_MINUTES` to the office's operational lead time (default 480 working minutes); it is not a statutory period. A zero value disables approaching reminders. Due-today and overdue monitoring remain active. Staff notifications are encrypted in the assignment record and shown in the existing in-app notification feeds, not sent as email. A failed monitoring transaction is retried on the next scheduler run; the command returns failure when any record cannot be processed. Existing notifications are retained across deadline corrections and do not change transaction status. Verified policy, calendar and receipt evidence remain prerequisites.

Super Admin can record service-specific extension eligibility with the approved Charter and approval references, effective date, and notice route. This records an institutional service fact only; the API does not allow editing statutory duration or notification requirements. New transactions freeze this evidence in their service snapshot. The existing backend continues to apply the equal-period restriction, eligibility checks, authorization, timely notice, and acknowledgment or evidenced alternative communication. Hours and minutes remain unavailable while the counting policy is unresolved. Internal approval and a queued notice do not change the deadline. The scheduled `notifications:send` worker records SMTP transmission; Super Admin must verify and record a signed acknowledgment reference, or record the applicable alternative communication evidence and why a signature was not feasible. Evidence references are staff attestations and must correspond to retained, reviewable records. SMTP acceptance alone does not prove applicant acknowledgment. Activation after the original or corrected deadline is prohibited. Synthetic extension rules are available only to automated tests.

An interrupted extension notice or ambiguous mail transport failure is marked uncertain and is not automatically retried. Before resolving it, Super Admin must confirm that the original sending worker has stopped and inspect delivery records. Record the supporting evidence and either confirm that no transmission occurred and retry, or confirm the actual transmission time. Confirming transmission does not replace the required acknowledgment evidence.

The optional service evaluation uses quality, timeliness and courtesy on a five-point scale. These criteria are inspired by the client satisfaction form in PUP's published 2013 Citizen's Charter (https://www.pup.edu.ph/goodgovernance/2013/ThePUPCitizensCharter.pdf); they are not represented as the current SINTA questionnaire or the ARTA Harmonized Client Satisfaction Measurement instrument. Evaluations are stored in the protected original visit payload, with no new migration. In legacy operation, a completed visit with no outstanding document release or open case is the available completion evidence; after lifecycle activation, the transaction must also have Completed status.

ARTA dashboards group records by original assignment key and use the original request's received date in Philippine time; no date filter means all recorded dates. Records with no received date remain in all-time totals and are omitted when a date filter is applied. Admin results are limited to that Admin's assigned, authorized transactions; Super Admin results include only transactions for which the existing confidential access rules allow evidence access. Active means a known nonterminal processing status, while unknown statuses are not assumed active. The on-time rate divides reliable completions within the applicable deadline by all reliable completions; completed records with missing or disputed deadline or fulfillment evidence are counted separately as excluded. Original-deadline counts remain separate from applicable corrected or extended deadline counts. Documented delays do not alter timing. Satisfaction results use the same transaction cohort and the PUP-inspired evaluation, not the ARTA harmonized instrument.

The ARTA compliance report is available in the existing Reports screens. It uses the same cohort and measures as the dashboard, with an additional timing-state filter. The cohort uses request creation time when an explicit receipt time is unavailable; the report identifies this fallback rather than presenting creation as verified receipt. Print / Save PDF uses the browser's print dialog; Excel uses the existing XLSX exporter. Report preview and preparation for printing or Excel are recorded in the server audit log with filters, but the server cannot establish whether a browser print dialog was completed or the resulting file was retained. Existing confidentiality access is checked again for each report preparation; supporting receipt and notice evidence is not included in the report.

Incomplete follow-up tasks receive one reminder on the day before their due date, starting at 9:00 AM Philippine time. The notifications scheduler rechecks the task and visit before sending; completed tasks, changed due dates and cancelled visits are skipped.

On Windows, scripts/install-startup.ps1 installs a current-user logon task for scripts/run-services.ps1. That supervisor starts the worker, Reverb and scheduler; start the database and API separately. Its default PHP path is C:/tools/php85/php.exe.

After configuration changes, clear/rebuild the deployment config cache as appropriate. After template changes, run php artisan view:clear. Restart workers using php artisan queue:restart and confirm the supervisor starts replacements. Existing delivered emails do not change.

## Data and access

The backend is the source of truth for shared records. Visitor access requires verified Gmail or an applicable visit-scoped token; a Visit ID alone does not grant access. Staff permissions and confidential access are enforced server-side. Super Admin manages system/accounts, assigns confidential cases, decides file-specific access requests, and receives restricted operational data.

Confidential appointment intake before service uses the staff confidential-access permission. Once linked to a case, appointment details, notification actions, and queue and transaction records follow the case rule below.

Implemented confidential case rule: an Admin can open a confidential case's details only when the account has the confidential-access permission and is the case's permanently assigned Admin (`CaseAccess::canView`). No second unlock is required; the earlier password unlock and record-wide approval endpoints return 410. Unassigned Admins, Admins without the permission, and Super Admin (who is not the assigned Admin) are denied. When an Admin forwards a confidential transaction to the Super Admin, or the Super Admin takes one over, the Super Admin becomes that case's assigned handler (no separate permission needed), the previous holder loses access, and the change is audited as "Confidential case assigned". Temporary file grants approved by Super Admin cover only the specific file, for the session they were granted in, and never give access to transaction details or other cases. Each time an assigned Admin opens a confidential case in Admin Transaction Details, the backend re-checks the assignment and records a "Confidential case viewed" audit entry with the Admin, case code, time and action only, with repeat opens of the same case within 60 seconds recorded once. Listing records that include an authorized confidential case is separately audited as "Confidential record viewed". Confidential queue and appointment detail views are not yet audited individually.

Policy status: this describes the implemented system behavior. A formal OSS approval of this confidentiality rule (for example by the OSS Head or Data Protection Officer) is not documented in this repository; confirm it and keep the approval reference with the office's records.

Restricted queue responses use a safe-field list. Super Admin feedback is aggregate-only, including rating distribution and comment counts; visitor identities and comment text are excluded.

Private payloads and uploads are encrypted. Browser caches retain sanitized metadata; private records stay in tab memory. Keep shared privacy/cache/realtime scripts and their HTML loading order. API/UI helpers load before page scripts, and synchronization wrappers load after them. Asset changes require a query-string version update.

Visitors choose a service (purpose), date and an available 30-minute slot at the Office of Student Services before submitting. Requested slots reserve capacity immediately; staff approve the chosen schedule or reschedule through live availability. Requested, Booked and Checked-in appointments count toward per-office capacity. Submission and staff scheduling share the office calendar lock to prevent concurrent double-booking. Cancellations and rescheduling release the previous slot. The Office of Student Services uses the shared calendar, with one appointment per time slot. Existing requests without a slot can still be scheduled by staff. Staff check visitors in at the counter, then call, start and complete service. Document reviews, optional earlier-slot waitlists and dated follow-up tasks use the same encrypted appointment record. Waitlist changes require staff confirmation. Old active visits become Unfinished, not Completed.

Appointment status labels are Pending, Approved, Declined, Rescheduled, Checked In, No-Show, Completed, Cancelled, and Unfinished. Walk-in queue status labels are Waiting, Called, Serving, Skipped, Completed, Cancelled, and Unfinished. **Unfinished** means the visit ended without being completed; a return or follow-up may be arranged. The service request has its own status and may remain in progress or await compliance. Existing stored status values are translated to these labels where appropriate.

## Backups and recovery

Use Super Admin's encrypted backup tools and keep the matching APP_KEY separately. UI restore requires a preview and typing RESTORE, replaces listed table records transactionally, merges audit history, and creates a recovery copy under storage/app/private/activity-backups. Restored pending notifications are paused to prevent duplicate delivery.

To verify a backup without replacement:

    php artisan backup:restore PATH --verify

Command-line restoration without --verify does not create the UI recovery copy, pause restored notifications, or clear browser caches. Stop traffic/workers and save a current backup before an intentional restore. Rehearse only against a separate migrated database with the matching key. Schema snapshots under storage/app/private/schema-backups require DBA-assisted recovery; they are not ordinary restore files.

## Checks and tests

Read-only diagnostics:

    php scripts/check-runtime.php
    php scripts/check-connection.php

Inspect storage/logs and php artisan queue:failed when delivery stops. Do not clear jobs as a repair shortcut. Actual SMTP inbox delivery needs a separately authorized delivery check.

Backend tests use an isolated in-memory SQLite database and array mail. Never redirect them to live data. Enable PDO SQLite and SQLite3, then run:

    php vendor/bin/pest

For the local Windows PHP installation:

    php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/pest

Frontend tests are tests/ui/*.test.cjs; run each with Node. Browser checks in tests/browser require a static server on port 8765 and isolated Chrome CDP on port 9224; the system smoke also uses the API on port 8000 and live Reverb. Browser mutation checks use API fixtures. scripts/smoke-flow.php is a separate rollback-only MySQL diagnostic that verifies InnoDB before exercising flows.

## Visit process checks

Open the portals through your existing local HTTP server. Refresh the Admin and Visitor tabs after updating assets.

| Change | Where to check | What to try |
| --- | --- | --- |
| Corrected documents | Admin → Appointments → review uploaded requirements; Visitor → My Visit → Uploaded requirements | Mark a file **Needs correction** with a reason. The verified visitor can choose a corrected PDF/PNG/JPEG and **Submit replacement**. It becomes **Pending review**. Staff can open **Previous document versions**; earlier files remain encrypted on the server. |
| Pending request deadline | Visitor → My Visit; Admin → Notifications | A request shows its staff review deadline: 24 hours after submission or the requested slot, whichever comes first. Overdue review appears in staff notifications. When an unconfirmed slot passes, the scheduler releases it and marks the request **Needs rescheduling** without recording a no-show. Staff can confirm a new slot using the existing request. |
| Arrival window | Admin → Appointments → Check in | Normal check-in opens 30 minutes before the appointment and ends at the configured no-show threshold. Outside that window, staff must enter an override reason, which is audited. Early check-in does not permit calling a scheduled visitor before their appointment. A booking already marked No-show must be rescheduled. |
| Case ownership and resolution | Admin → Transactions → incident/concern detail | Set **Responsible Admin**, **Next action due**, **Next action**, and escalation. Resolving or reopening requires notes. **Case activity** retains changes; concurrent stale saves are rejected. The completed visit and the open/resolved case retain separate statuses. Confidential ownership must also be authorized through the existing Head Admin assignment/access process. |
| Other email providers | Visitor → appointment, walk-in, chat, or Visit History | Use a valid institutional, Outlook, Yahoo, or other email address. Inbox verification remains required. |
| Assisted intake | Admin → Queue → **Assisted walk-in** | Leave email blank, enter visitor details and an identity-check note, then **Issue ticket**. Use **Print ticket**. Existing opening hours, capacity, and priority rules still apply. Explain that updates and recovery are handled at the OSS counter after checking identity. A Visit ID alone does not grant online record access. |
| Multiple follow-ups | Admin → Appointments → detail → **Follow-up tasks** | Add two tasks, assign responsible Admins, and set due dates. Edit one without overwriting the other. Completing requires notes. Staff can expand task history. Visitors see their actions in My Visit. Overdue tasks appear in Notifications; tasks more than two days overdue also appear for the Head Admin when access permits. |

### Services and verification

The scheduler must be running for automatic request expiry, no-shows, and email delivery. The existing worker and SMTP setup are still required for verification emails and other queued mail. No database migration is needed for these changes.

From `backend`, run `php artisan schedule:work` for the local scheduler. To process elapsed unconfirmed slots immediately, run `php artisan appointments:review-pending`. This updates real records; use only when you intend to apply the expiry rule.

Automated checks use SQLite in memory and mocked browser API responses, without changing live records:

```powershell
cd backend
php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/pest
node --test tests/ui/*.test.cjs
node tests/browser/run-process-preview.cjs
```

The browser runner needs Chrome at its existing Windows install location and free localhost ports 8765/9224. It saves screenshots and generated results under `uniserve-browser-checks` in the operating system's temporary directory.

SMTP inbox receipt and physical printing need a manual check in the configured deployment; the automated browser check verifies the ticket and print action without opening a print dialog.
