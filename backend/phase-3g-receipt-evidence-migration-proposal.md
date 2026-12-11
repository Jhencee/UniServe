# Phase 3G: proposed private receipt-evidence migration

Status: proposal for approval. This is not an executable migration and has not been applied.

## Storage change

Add two columns to the existing `personnel_assignments` table, whose primary key is the existing transaction assignment key:

```php
Schema::table('personnel_assignments', function (Blueprint $table) {
    $table->longText('receipt_evidence_payload')->nullable();
    $table->unsignedInteger('receipt_evidence_revision')->default(0);
});
```

`receipt_evidence_payload` is encrypted with Laravel Crypt and contains versioned receipt events, supporting references, actors, original transaction reference, service key, requirements snapshot identity and transfer revision. Its plaintext must never appear in queue, appointment, visitor, audit, or public API responses. `receipt_evidence_revision` is independent of personnel assignment revision. `NULL` means no evidence, never that requirements or payment were received.

No assignment or lifecycle status is implied by the row. A transaction without an assignment may acquire an existing-style unassigned personnel row (`staff_id` and `staff_name` null, assignment revision zero, empty assignment history). Existing assignment history and staff remain untouched. The payload row is keyed by the original `appointment:<id>` or `queue:<id>` assignment key and survives follow-ups, completion and transfers without introducing a new transaction identity.

## Required integration before activation

1. Implement a single staff-only evidence read/write path for appointments, walk-ins, and service records. Resolve the original assignment key and verify the underlying transaction, current service/snapshot and confidential edit permission. Lock the identity row, compare the independent evidence revision, reject stale or duplicate events, and append corrections rather than overwrite prior evidence. Record a corresponding audit event without private supporting text.
2. Change the existing service-record receipt action to use that same path. Do not write new evidence to `shared_transactions` payloads. Preserve existing receipt fields on existing records until their contents have been safely reconciled.
3. For old service-record evidence, reconcile under locks: identify the original assignment key, decrypt the existing event history, and move it into the canonical encrypted envelope only when identity and histories are unambiguous. Preserve actual timestamps and actors. Flag missing keys, multiple conflicting records, or mismatched histories for manual review; do not choose one or fabricate events. Do not delete the legacy fields until the copy has been verified and the read/write cutover is atomic.
4. Tie individual and derived evidence to the applicable frozen requirements snapshot and transfer revision. Recalculate only with valid accepted uploads or explicitly received checked physical requirements. Record the source timestamps and the later assessment separately. Invalidate or supersede a derived result when evidence is corrected; retain its history. Leave unknown when requirements, snapshot, receipt times or transfer provenance are insufficient.
5. Verify backup compatibility before deployment. `DatabaseBackup::decode` currently requires exact columns; old encrypted backups will otherwise be rejected after these columns are added. Explicitly support old backups with absent evidence columns as unknown, and prevent a restore of an older backup from silently erasing newer canonical evidence. Test preview and restore behaviour and document any explicit recovery decision.
6. Test concurrent acceptance and receipt updates, independent assignment/evidence revisions, stale and duplicate writes, confidentiality, visitor-facing response exclusion, both lifecycle switch settings, follow-ups, transfer histories, post-completion access, encrypted backup/restore, and transaction rollback.

## Deployment and rollback

First verify an encrypted database backup and application account permissions. Apply only after approval and test in an isolated copy. The migration does not alter existing values or delete rows. Do not use a destructive automatic rollback that drops populated evidence columns; any rollback must first preserve and verify the encrypted evidence and assignment history. The lifecycle integration switch remains disabled.
