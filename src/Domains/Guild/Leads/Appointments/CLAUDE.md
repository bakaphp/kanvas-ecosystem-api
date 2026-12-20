# Lead appointment reconciliation

Every CRM appointment gets a `lead_appointments` row (on `crm`) the moment a pull or our own booking
sees it. Once the appointment's day has ended **in the company's timezone**, the hourly
`kanvas-guild:reconcile-lead-appointments` job decides it: a showroom visit that day → `shown`, none →
`missed`. A missed one emails the lead owner (from the company's notify hour, default 8am), and 24h
later the agent asks the customer to reschedule unless someone already acted.

## Rules that are easy to break

- **The row is the source of truth; the Event mirrors it** (`Completed` / `Missed`). The job never
  searches Events: they live on the `event` connection, and a lead ↔ Event `whereHas` across
  connections returns nothing without an error.
- **`TrackLeadAppointmentAction` is the only writer.** Every connector pull calls it for every
  appointment it sees. A pending row follows the CRM (move, cancel, a rep's Completed/Missed); a
  decided row never changes again.
- **An unread CRM is never a no-show.** A failed visit read, a truncated list, or a lead the provider
  cannot name leaves the row `pending` (`check_attempts`++). 48h after its day it becomes
  `unreconcilable`. Don't "simplify" this into missed.
- **Visits match the customer, not the lead** (`ShowroomVisit::isSameVisitorAs`): a visit logged under
  another lead of the same customer counts.
- **The domain never imports the connector.** CRM calls go through `AppointmentOutcomeProvider`,
  mapped by the row's `provider` in `config/lead_appointments.php`. A provider not listed there leaves
  its rows pending.
- **Old outcomes are history.** A row first seen missed more than 3 days after its day (first sync,
  backfill) is marked `outreach = skipped, too_old`: no email, no customer message.
- **Writes outside Kanvas are opt-in per company:** `lead_appointment_reconciliation` (off by default)
  gates the whole job. `lead_appointment_reconciliation_write_back` (on by default) sets Completed /
  Missed in the CRM.

## Rollout per company

1. Deploy, run the migration on `crm`.
2. `php artisan kanvas:vinsolution-track-appointments {app_id} {company_id}`: rows for today's and later
   appointments already mirrored as Events.
3. Set the company setting `lead_appointment_reconciliation` to `1`.

VinSolutions specifics (visit log, outcome PUTs) are in
`Connectors/VinSolution/Appointments/VinSolutionAppointmentOutcomeProvider.php` and
`docs/connectors/vinsolution-appointment-sync.md`.
