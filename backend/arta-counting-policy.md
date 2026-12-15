# UniServe operational deadline policy

## Scope

UniServe has one versioned deadline calculator. New operational deadlines use the office-based convention `office-calendar-operational-v1`, registered in `config/arta.php`. It is a documented operational policy for UniServe monitoring. It is **not** an officially confirmed ARTA interpretation, institutional approval record, or statutory-compliance assessment. The policy registration contains no invented legal citation, approval, or verification evidence.

The policy uses the transaction's captured complete-requirements receipt, applicable fee receipt, verified Charter standard, and verified office working calendar. It applies these rules:

1. The receipt date is excluded from whole working-day counts.
2. Hours and minutes accrue only inside the captured working intervals.
3. Configured breaks, closed days, holidays, and non-working days are excluded.
4. A receipt outside an open interval begins at the next available working interval.
5. Compound durations are applied in this order: working days, then hours, then minutes.
6. No working-day-to-hour conversion is used.

Deadlines and overdue indicators measure operational timeliness against the verified Citizen's Charter period. They do not establish statutory compliance. The service's Charter period remains the prescribed period; it is never replaced by the statutory maximum.

## Start and end of processing time

- **Start.** Processing time starts when the office has received the complete application: every requirement listed in the captured Citizen's Charter checklist, plus the fee where one applies (RA 11032 §4(j) and §9(b)(1)). Booking an appointment, issuing a queue number, arrival and check-in never start it. An online document counts from its upload time once OSS accepts it, so a complete online application can start processing time before the appointment date.
- **Incomplete applications.** While any listed requirement is missing, there is no start and no deadline. Processing time starts when the last missing item is received.
- **Manual receipt entries.** An Admin may record a receipt time with written evidence, but never a time later than the receipt the server already recorded (checklist ticks, accepted uploads, the counter payment check). When the deadline is first saved, an earlier server-recorded receipt is used in place of a later manual time; the manual entry stays in the evidence history. If an earlier server-recorded receipt appears only after the deadline was saved (for example an upload accepted again after a correction request), the saved deadline is kept and the transaction is marked for a reviewed correction.
- **End.** Processing time ends at the event that issues the decision or document (RA 11032 §4(j)). The service record decides which event applies:
  - a disapproval: the recorded written disapproval, with its reason, the responsible staff member and the immediate supervisor's written approval, which every disapproval route requires (Admin transaction dialog, appointment dialog and the queue *Complete visit* outcome; IRR Rule VII §§3(f), 4). The decision is read from the service record when one exists, so the visit, dashboard and report show the same end. A cancellation is shown separately as a cancellation;
  - a physical document: the recorded **official issuance** of the signed document (Admin action *Record official issuance*, server time, recorded once and audited). Marking a document *Ready* is preparation only and never ends processing time. A document released without a recorded issuance has no end and needs review;
  - a physical document issued before UniServe recorded issuance separately (historical records): it stays under *Requires review* until a Super Admin records a **historical issuance reconciliation** with the actual issuance date and time, the staff member who issued it, an evidence reference and a description of the evidence. The time must fall between the visit registration and the recorded release, is recorded once, and is audited with its evidence. The Ready time, release time, status history and saved deadline are never changed, and the record is labelled *Reconciled from documentary evidence after the event*. If the issuance cannot be verified, nothing is recorded and the review flag stays;
  - a soft copy: when the email carrying it was actually sent. Approval or the *Ready* mark is never used in its place; without a recorded sending time there is no end, and a completed request needs review;
  - a service set to produce no document: the final approval. An approval that was later reopened does not count;
  - otherwise (no written decision recorded, or the service's document output not confirmed): the recorded completion of the service is shown for reference, marked *completion event not confirmed*, and counted under *Requires review* on the dashboard.

  If a physical issuance is recorded and the visitor later asks for a soft copy, the recorded issuance still ends processing time.

  Release to the client (physical handover or soft-copy fulfilment) is a separate, later event. A request whose processing has ended but which is not yet released is shown as *Processing completed, awaiting release*; extensions no longer apply to it.
- **Time measures.** Appointment waiting (booking to check-in), queue waiting (check-in to being called), ARTA processing time and on-site time (check-in to the end of the visit) and document collection waiting (official issuance to release to the client) are reported separately and never combined.
- **Receipt day.** The IRR counts working days "from the date the request or complete application was received" (Rule VII §3(a)) and defines a working day only as a day when personnel must work (Rule I §4(ooo)); it does not say whether the receipt date is day one. The deadline convention lives in one function, `ArtaCountingPolicy::excludesReceiptDate`, and comes from the policy version captured with each transaction (the operational policy excludes the receipt date; an officially confirmed version may include it). Elapsed processing time is always measured from the actual receipt, because RA 11032 §4(j) defines processing time as the time the office actually consumed.
- **Section 10 automatic approval.** Automatic approval exists by law (RA 11032 §10; IRR Rule VIII §1(a)) once its conditions are met; UniServe does not grant or declare it. Under IRR Rule VIII §4 the applicant files a complaint with ARTA, which verifies the application and declares it complete and approved by order. UniServe only reports an eligibility assessment for an overdue request: *overdue, not covered*, *overdue, coverage not determined* or *overdue, may qualify for ARTA determination*; a request that is not overdue is *not applicable*.
- **Section 10 coverage of a service.** A Super Admin toggle is not enough. Coverage is recorded only as a documented determination: status (covered original application, not covered, or not determined), the statutory category for covered services (license, clearance, permit, certification or authorization), the name and designation of the OSS or legal authority who made it, a validation reference, the determination date (not in the future) and the basis. An incomplete record is refused. Each change is kept in the service's coverage history and in the audit trail, and transactions keep the coverage captured with their Charter snapshot.
- **Multi-stage processing.** Not implemented. Under IRR Rule VII §3(c) it applies only to highly technical transactions with ARTA approval, and the Citizen's Charter data holds no stage definitions. Transfers between staff never restart the timer.

> **Requires official OSS confirmation:** who may record the official issuance of a signed document and who may reconcile historical issuances, that sending a soft copy is its issuance, that a recorded approval is the written decision for services without a document, that an accepted online upload (counted from its upload time, or from the next office opening when uploaded after hours) is the office's receipt of that requirement, and the Section 10 coverage of each service.

## Separate statutory assessment

Simple, Complex, and Highly Technical working-day periods are assessed independently against the 3, 7, and 20 working-day statutory ceilings. A Charter period above the ceiling may still be recorded and verified as the published Charter standard, while its limit assessment is reported as exceeding the ceiling. If the institution has prescribed a shorter Highly Technical limit, that requires a separately documented approved value before it can be assessed.

Hour/minute and compound periods retain `not_assessed` statutory-limit status. Highly Technical periods of 20 working days or less also remain `not_assessed` because the agency may prescribe a shorter limit and no verified OSS value is recorded; periods above 20 days are flagged as exceeding the statutory ceiling. UniServe does not infer a conversion or treat an operational deadline as proof of statutory compliance. Official interpretation questions include receipt-day counting, after-hours electronic receipt treatment, hour/minute treatment across office intervals, compound duration semantics, comparison of sub-day or compound periods with day-based statutory ceilings, and the applicable agency-set Highly Technical limit.

The IRR permits Charter periods in working days, hours, or minutes (Rule IV §2(d)(i)); it does not define this office calculation method. RA 11032 §9(b)(1) states day-based statutory ceilings. Those provisions are recorded as legal context, not as approval for this operational convention.

## Extensions and history

Existing extension eligibility, approval authorities, evidence, prior notice, and audit safeguards remain in force. Extension calculation is available only where the captured verified eligibility and supported working-day rules permit it. Hour/minute and compound extension calculation remains unavailable pending an applicable confirmed rule. Operational deadline changes do not rewrite historical transaction snapshots, original deadlines, receipt evidence, or correction history.

## Suspensions: current technical behavior

> **Requires official OSS policy confirmation.** The treatment of partial-day suspensions below describes what the software currently does. It is not a confirmed OSS or ARTA interpretation, and the office has not approved it as policy.

Only the specifically designated agency head can record a suspension, and only for a qualifying circumstance (`disaster_document_damage` or `system_failure`) with the required evidence. The suspension applies to deadlines only under the captured rule `qualifying_statutory_intervals_only`.

The calculator removes each recorded suspension interval from the captured working intervals. It then counts whole working days under rule 1 above:

- **Full-day suspension.** If an interval covers all of a day's working hours, that day has no countable interval left and is not counted. The deadline moves to the close of the next working day. Example: a 3-working-day period received Monday 10:00 is due Thursday 17:00. If all of Tuesday is suspended, it is due Friday 17:00.
- **Partial-day suspension.** If an interval covers only part of a day's working hours, the day still has a countable interval and still counts as one whole working day. **A whole-working-day deadline does not move.** Example: suspending Wednesday 09:00–09:30 leaves the Friday 17:00 deadline unchanged.
- Hour and minute measures (elapsed, remaining and overdue working seconds) do exclude suspended time, including partial-day intervals.

No new counting rule is applied, and no partial-day suspension is converted into fractional days. If OSS confirms that a partial-day suspension should extend a whole-working-day deadline, that needs a new versioned counting policy. Existing transaction snapshots would not be recalculated. The behavior is covered by the test *records suspensions only for designated authority with qualifying evidence* (`tests/Feature/QueueTest.php`).

## Deployment

Set `ARTA_COUNTING_POLICY_VERSION=office-calendar-operational-v1` in the production backend environment. The code default selects this registered operational policy when the setting is omitted. Keep `ARTA_LOCAL_MOCK_DATA=false` in production. Refresh Laravel's cached configuration during deployment so new transactions capture the policy version. Existing transactions retain their captured policy and deadline. No database migration is required.

## Legal references

- [Republic Act No. 11032](https://elibrary.judiciary.gov.ph/thebookshelf/showdocs/2/83125), especially §9(b)(1).
- [Implementing Rules and Regulations of RA 11032 (JMC 2019-001)](https://elibrary.judiciary.gov.ph/thebookshelf/showdocs/5/96391), especially Rule I §4(s), (yy), (ooo); Rule VII §§2(a)-(c), 3(a)-(f), 4; Rule VIII §§1-4. Text checked against the copy at laws.chanrobles.com; confirm against the official publication.
- [ARTA FAQs](https://arta.gov.ph/frequently-asked-questions/). No additional counting convention is attributed here.

This document describes UniServe software behavior and operational timing. It is not legal advice, an approval record, or a compliance certification.
