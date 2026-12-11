# ARTA and transaction lifecycle readiness

## Rule and data separation

- Statutory counting rules are code-managed and versioned in `ArtaCountingPolicy`; they do not require manual Super Admin verification.
- Citizen’s Charter, service periods, payment requirements, and Working Calendar remain institution-supplied records and require actual source/verification before official readiness.
- Per-service readiness is separate from system rule implementation. Hours/minutes periods and partial/after-hours receipt-day cases remain unavailable where the legal calculation is unresolved.
- Immediate-supervisor and agency-head designations are checked only for the respective formal decision/suspension actions.
- Local mock institutional records are enabled only by `ARTA_LOCAL_MOCK_DATA=true` with `APP_ENV=local`. They are marked in assessment/snapshots as local mock data, may exercise supported calculations with the same engine, and are rejected outside local mode. Do not treat them as official approvals or production readiness.

## Lifecycle flag

`APPOINTMENT_LIFECYCLE_INTEGRATION` remains unchanged and defaults to `false`. It controls appointment-to-transaction lifecycle integration only; it is not an ARTA rule or verification flag. Do not enable it as part of this regulatory correction.

## Historical protection

New transaction snapshots capture their regulatory version and institutional inputs. Existing snapshots and established deadlines are not migrated or recalculated. Keep discrepancy detection and the authorized, audited deadline-correction workflow. A configuration change affects only new snapshots unless a separately authorized correction is approved through the existing process.

## Remaining requirements before official OSS use

1. Confirm actual Citizen’s Charter documents, service classifications, prescribed periods, requirements, fees/payment facts, effective dates, and service standard references.
2. Verify the current ARTA Working Calendar, holidays, office hours, and actual service coverage.
3. Obtain authoritative guidance for partial receipt days, after-hours digital receipts, lunch/break treatment for elapsed-time measures, and hours/minutes statutory-cap comparison.
4. Verify authority designations and supporting references for applicable actions.
5. Review the complete ARTA 2025 Citizen’s Charter Handbook and MC 2025-03 before applying their specific directions; no multi-stage calculator is currently implemented.
6. Complete the institution’s own manual acceptance of local mock testing and later replace mock data with official OSS information. Do not alter past transaction snapshots to make them appear official.

Ordinary walk-in, appointment, and queue submissions remain available when ARTA information is incomplete. In those cases, UniServe must show the timing as unavailable rather than fabricate or infer a deadline. This document is not evidence of production approval or full ARTA compliance.
