# ARTA deadline rules, versions, and readiness

## Scope and activation

UniServe uses one deadline calculator with immutable transaction inputs. Statutory rules are code-managed; Citizen's Charter periods, requirements, payment rules, and Working Calendar are institution-supplied snapshot data. This implementation does not declare that UniServe or OSS is fully compliant with RA 11032.

The local testing profile is selected only when the backend is running with `APP_ENV=local` and `ARTA_LOCAL_MOCK_DATA=true`. It is marked `local_testing_only`, uses the same calculator as production, and cannot satisfy official readiness. The setting is checked on the server. Local mock transaction snapshots are rejected outside local mode. `APPOINTMENT_LIFECYCLE_INTEGRATION` is not changed or treated as policy verification.

Production does not implicitly activate the local interpretation. A production counting policy can only be activated by selecting a code-registered version with `ARTA_COUNTING_POLICY_VERSION`. A registry entry must identify its exact version, legal source, institution-confirmation record, and effective date. The entry is accepted only on/after its effective date. The current registry intentionally contains no official receipt-day, after-hours, break, or hours/minutes cap-comparison interpretation; therefore a production transaction cannot receive a newly established deadline until an authorized production policy version is reviewed and registered. Existing captured snapshots remain readable under their original supported version.

## Rules implemented

| Rule | Implementation | Legal basis / boundary |
| --- | --- | --- |
| Prescribed service period | Use the period and unit captured from the service's Citizen's Charter. Never substitute the statutory maximum as a default. A `Working Days` period above the applicable class ceiling is rejected. | RA 11032 sections 6 and 9(b)(1); IRR Rule IV section 2(d), Rule VII section 3(a). |
| Working-day ceilings | Simple: 3 working days; Complex: 7; Highly Technical: 20. The 20-day maximum also applies to covered danger-category activities, unless a shorter agency-determined period applies. No OSS-specific exception is inferred. | RA 11032 section 9(b)(1); IRR Rule VII section 3(a). |
| Start of processing | Use the later of evidenced complete-requirements receipt and applicable payment receipt. Incomplete applications do not start processing; the timer starts after Charter-listed deficiencies are rectified. | RA 11032 section 4(j); IRR Rule I section 4(yy), Rule VII section 2(b). |
| Requirements-free services | Require a separate authenticated, timestamped acceptance event tied to the captured empty checklist. The system does not invent an event time. | IRR Rule VII sections 2(b) and 2(c), read with Rule I section 4(yy). |
| Hours/minutes | The same calculator consumes configured Asia/Manila work intervals. It advances through the captured schedule, skips closed days and holidays, and can continue in a later interval. Prescribed deadline calculation is separate from whether the statutory working-day ceiling can be assessed. | IRR Rule IV section 2(d) allows a Charter maximum expressed in working days, hours, or minutes. It does not itself specify UniServe's conversion of a partial-day interval to the class ceiling. |
| Extensions and suspension | Existing authorization, evidence, notice, and audit workflow remains in place. Unsupported units or suspension facts remain unavailable/review-required rather than receiving an estimated deadline. No authority designation is required for ordinary calculation. | RA 11032 section 9(b)(1); IRR Rule VII sections 3(b), 3(e). |
| Overdue/performance | An item is overdue only when its supported deadline exists and has passed. Completed on-time-rate denominators include only completed records with calculable prescribed deadlines and verified fulfillment. A statutory limit that is not assessed is not counted as compliant. | RA 11032 section 9(b)(1) and relevant IRR provisions; assessment output is kept distinct from prescribed-deadline performance. |

## Versioned local convention for manual testing

The local-only profile `ra11032-local-testing-2026-12-09` is a practical convention for exercising manually configured local mock records. It does not assert that the convention is an official legal interpretation:

1. The date on which complete requirements/payment are received is excluded from a `Working Days` period; count begins on the next applicable scheduled working day. The deadline is the end of the final counted day's available working interval.
2. An after-hours hour/minute receipt begins at the next available scheduled interval.
3. Configured breaks are excluded from hour/minute elapsed processing time in this profile.
4. For a local hour/minute record only, the calculated deadline instant is compared with the end of the class maximum's counted working day. This comparison is explicitly local-test-only; it must not be presented as official statutory compliance.

The profile is immutable and versioned in code. Local calculation version 4 corrects the calendar arithmetic while retaining version 3's local-only receipt-date, after-hours, break, and hour/minute comparison conventions. For a receipt-date-inclusive profile, only intervals that have not ended at the actual receipt timestamp can contribute; an after-hours receipt moves to the next available working interval. Receipt timestamps remain captured separately. This does not choose an official receipt-date convention. Version 3 snapshots remain readable; if the corrected calculation differs from their stored original deadline, monitoring marks the record for review and preserves that stored deadline until an authorized correction. Existing calculation versions retain their previous break treatment (version 1 excludes configured breaks; version 2 includes them). Local versions 3 and 4 exclude configured breaks. These differences are retained for reproducibility and must not be silently harmonized.

Illustration only (not OSS office hours): if a captured mock calendar has Monday-Friday 8:00 AM-5:00 PM hours, a Monday 10:00 AM complete receipt for a one-working-day service has a Tuesday 5:00 PM deadline under the local convention. A Monday 2:00 PM receipt for a three-working-day service has a Thursday 5:00 PM deadline. A Friday after-hours receipt for a 30-minute service begins at the next configured interval; its exact deadline depends on the actual saved hours, breaks, holidays, and exceptions. These are formula examples, not transaction tests or recommended institutional schedules.

## Readiness meanings

- **Regulatory implementation**: code-managed statutory rules and references are present.
- **Counting Policy**: an authorized, versioned calculation interpretation is active. Local testing and official readiness are separate states.
- **Processing Limits**: class-based day limits are independently implemented. For hour/minute periods, a prescribed deadline may be calculable while the limit comparison remains `not_assessed`.
- **Institutional configuration**: current Charter and applicable Working Calendar are available and effective. Local mock values can only be local-test-ready.
- **Service readiness**: checks the service's own classification, prescribed period, Charter linkage, payment rule, effective date, and calendar.
- **Action authority**: supervisor/agency-head readiness applies only to the corresponding action, not ordinary deadline calculation.

## Decisions still requiring institutional/legal confirmation

- Whether the receipt date counts, or a partial receipt day is prorated, for OSS day-based service periods.
- How an electronic complete application submitted outside office hours is assigned to a working-day date.
- Whether configured breaks are excluded from hour/minute Charter periods. RA 11032 section 9(f) requires offices to serve applicants already on premises during lunch and after hours; it is not by itself a complete arithmetic rule for all service periods.
- Whether/how an hour/minute Charter deadline is compared with a 3/7/20 working-day statutory ceiling.
- Any extension calculation for hour/minute periods.
- Whether any actual OSS service is subject to a special statutory exception or an approved multi-stage system.

These points must be supported by an applicable issuance and/or institutionally confirmed service policy before an official production version is registered. No unresolved item is labelled verified by this code. No special exception, multi-stage design, or automatic approval outcome is inferred for ordinary OSS requests.

## History and deployment

Each new visit captures the actual service standard, Charter relationship, calendar versions, calculation version, receipt/payment evidence, and policy snapshot. This change does not recalculate historical deadlines, replace snapshots, or remove discrepancy detection and authorized correction history. Legacy snapshots are not upgraded to the local profile.

For local manual testing, retain the existing saved mock institutional data and enable the local-only mock setting in the local backend environment; then refresh Laravel's cached configuration using the project's normal local procedure. Do not copy this flag to deployment. Before production activation, review/register the official policy version, confirm the actual OSS Charter and calendar, verify any authority-specific workflows, add `ARTA_COUNTING_POLICY_VERSION` for that version, clear cached configuration during the approved deployment, and confirm readiness before accepting ARTA-governed transactions. No Wasmer/Vercel environment was accessed or changed for this implementation.

## Authoritative sources

- [Republic Act No. 11032](https://lawphil.net/statutes/repacts/ra2018/ra_11032_2018.html), especially sections 4(j), 6, 9(b)(1), 9(f), and 10.
- [Implementing Rules and Regulations of RA 11032 (JMC 2019-001)](https://elibrary.judiciary.gov.ph/thebookshelf/showdocs/2/96391), especially Rule I section 4(yy), Rule IV section 2(d), and Rule VII sections 2, 3, and 7.
- [Official ARTA FAQs](https://arta.gov.ph/frequently-asked-questions/). The FAQ endpoint was not accessible during this implementation review; no additional arithmetic interpretation is attributed to it.
- [ARTA References](https://arta.gov.ph/references/) lists the 2025 Citizen's Charter Handbook. Its substantive text was not available for review in this environment, so this implementation does not rely on it to resolve the open arithmetic questions.

This document describes software behavior and review status. It is not legal advice, an institutional approval record, or a compliance certification.
