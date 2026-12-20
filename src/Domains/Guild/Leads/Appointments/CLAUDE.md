# Lead appointment reconciliation

A CRM's pull already mirrors each appointment as an **Event on the lead**, keyed by a custom field
holding the CRM's appointment id (`VIN_SOLUTION_APPOINTMENT_ID`). Those Events are the work list. Once
an appointment's day has ended **in the company's timezone**, the hourly
`kanvas-guild:reconcile-lead-appointments` job decides it: a showroom visit that day → Event status
`Completed`, none → `Missed`. A missed one emails the lead owner (from the company's notify hour,
default 8am), and 24h later the agent asks the customer to reschedule unless someone already acted.

## Rules that are easy to break

- **No table of our own.** The outcome is the Event's status; everything else the job did (attempts,
  owner emailed at, outreach sent/skipped and why) is one custom field on the Event,
  `appointment_reconciliation`, read and written only through `Support\AppointmentReconciliation`.
- **The job finds appointments by the provider's id field** (`appointmentIdField()`), on the Event's own
  connection: `Event::getByCustomFieldBuilderTransactionSafe()` + `whereHas('versions')` for the day
  range. The lead comes from `$event->linkedResource(Lead::class)`, never a lead → Event `whereHas`
  (two connections: it returns nothing without an error).
- **A rep's outcome wins.** The pull takes COMPLETED/MISSED from the CRM onto the Event
  (`RecordAppointmentOutcomeAction`, source `crm_status`); the job only looks at Events not yet
  Completed, Missed or Cancelled. A decided Event never changes again.
- **An unread CRM is never a no-show.** A failed visit read, a truncated list, a visit row without an
  id, a failed lead refresh, or a lead the provider cannot name leaves the Event undecided
  (`check_attempts`++). 48h after its day it is flagged `unreconcilable`. Don't "simplify" this into
  missed.
- **Visits match the customer, not the lead** (`ShowroomVisit::isSameVisitorAs`): a visit logged under
  another lead of the same customer counts.
- **Only recent days.** Appointments are decided within 3 days of their day and followed up within 7,
  so turning a company on never emails anyone about old appointments.
- **The domain never imports the connector.** CRM calls go through `AppointmentOutcomeProvider`,
  listed in `config/lead_appointments.php`.
- **Writes outside Kanvas are opt-in per company:** `lead_appointment_reconciliation` (off by default)
  gates the whole job. `lead_appointment_reconciliation_write_back` (on by default) sets Completed /
  Missed in the CRM.

An appointment whose Event the pull could not create is not reconciled.

VinSolutions specifics (visit log, outcome PUTs) are in
`Connectors/VinSolution/Appointments/VinSolutionAppointmentOutcomeProvider.php`.
