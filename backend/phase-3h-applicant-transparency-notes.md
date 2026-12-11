# Phase 3H: Applicant Transparency

## Implemented

- Public service information is projected from the existing service catalog. Citizen’s Charter standards appear only when the existing verification marker, reference, effective date, classification, and processing period pass validation. Procedures and fees are rendered when present; omitted data is not filled in by the portal.
- Appointment and queue responses use explicit applicant projections, including nested attachment reviews, task data, schedule history, service history, feedback, requirements, and pickup progress. Email verification and ownership checks remain in place.
- Applicant tracking shows a service-processing deadline only when the established timing record calculates reliably. A pending extension does not replace the original deadline. Once the required notice evidence makes an extension effective, the updated deadline and a notice with the reason are communicated.
- Appointment review targets are labelled separately from service-processing deadlines. Appointment references and Visit IDs remain intact across confirmation and follow-up lookup.

## Institutional items still requiring authoritative confirmation

- The centralized institutional counting policy remains unverified. The portal therefore relies only on existing reliable timing records and says “Not available” when one cannot be established.
- OSS must confirm the official service requirements, procedure steps, fee statements, and Citizen’s Charter references and effective dates for each service. The portal displays only service catalog entries already marked verified; this implementation does not independently validate their institutional authority.
- OSS/legal reviewers must confirm the institution’s interpretation of prescribed processing periods, including the start event, treatment of incomplete submissions or payments, office closures and calendar exceptions, and any service-specific extension and notice requirements. No new policy is encoded here.
- The wording and channel for extension, disapproval, and applicant action notices should receive institutional approval. Effective extension notices are emitted only after the existing notice-evidence workflow records effectiveness.

`appointment_lifecycle_integration` remains disabled. The centralized counting policy remains unverified. Synthetic policy fixtures are used only by tests.
