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
- [Implementing Rules and Regulations of RA 11032 (JMC 2019-001)](https://elibrary.judiciary.gov.ph/thebookshelf/showdocs/5/96391), especially Rule IV §2(d)(i), Rule VII §§2(b), 3, and 7.
- [ARTA FAQs](https://arta.gov.ph/frequently-asked-questions/). No additional counting convention is attributed here.

This document describes UniServe software behavior and operational timing. It is not legal advice, an approval record, or a compliance certification.
