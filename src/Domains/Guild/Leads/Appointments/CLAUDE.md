# Lead appointment reconciliation

A CRM's pull already mirrors each appointment as an **Event on the lead**, keyed by a custom field
holding the CRM's appointment id (`VIN_SOLUTION_APPOINTMENT_ID`). Those Events are the work list. Once
an appointment's day has ended **in the company's timezone**, the connector's hourly command
(`kanvas:vinsolution-reconcile-appointments`) decides it: a showroom visit that day → Event status
`Completed`, none → `Missed`. A missed one emails the lead owner (from the company's notify hour,
default 8am), and 24h later the agent asks the customer to reschedule unless someone already acted.

## Rules that are easy to break

- **No table of our own.** The outcome is the Event's status; everything else the job did (attempts,
  owner emailed at, outreach sent/skipped and why) is one custom field on the Event,
  `appointment_reconciliation`, read and written only through `Support\AppointmentReconciliation`.
- **The job finds appointments by the provider's id field** (`appointmentIdField()`), on the Event's own
  connection: `Event::getByCustomFieldBuilderTransactionSafe()` + `whereHas('versions')` for the day
  range, then kept only when the **latest** version starts in the range: an Event moved to another day
  still has its old version, and that one must not decide it. The lead comes from `$event->linkedResource(Lead::class)`, never a lead → Event `whereHas`
  (two connections: it returns nothing without an error).
- **A rep's outcome wins.** The pull takes COMPLETED/MISSED from the CRM onto the Event
  (`RecordAppointmentOutcomeAction`, source `crm_status`); the job only looks at Events not yet
  Completed, Missed or Cancelled. A decided Event never changes again: the action writes with one
  conditional update and returns false when the Event was decided since the caller read it. A visit
  outcome is also bound to the version its day was read for (`decidedOn`): moved since, it is not
  written, and the new day's run decides it.
- **An unread CRM is never a no-show.** A failed visit read, a truncated list, a visit row without an
  id, a failed lead refresh (`PullAppointmentsAction` with `strict: true` throws where a lead sync
  would skip quietly: no session, a body that is not an appointment list, an appointment it could not
  apply), or a lead the provider cannot name leaves the Event undecided
  (`check_attempts`++). 48h after its day it is flagged `unreconcilable`. Don't "simplify" this into
  missed.
- **Visits match the customer, not the lead** (`ShowroomVisit::isSameVisitorAs`): a visit logged under
  another lead of the same customer counts.
- **Only recent days.** Appointments are decided within 3 days of their day and followed up within 7,
  so turning a company on never emails anyone about old appointments.
- **The connector starts it, this folder decides.** The command, the job and every CRM call belong to
  the connector (`Connectors/VinSolution`: `ReconcileAppointmentsCommand`, `Jobs/ReconcileAppointmentsJob`,
  `VinSolutionAppointmentOutcomeProvider`). The job hands its provider to `ReconcileLeadAppointmentsAction`,
  which holds the rules that are the same for any CRM: shown or missed by the local day, the owner email,
  the agent's reschedule. Nothing here imports a connector; a second CRM adds its own provider, job and
  command and reuses these actions.
- **Nothing is stored here.** The Event domain owns the appointment and its status. This folder is only
  what a lead's appointment Event *means* for sales, which needs Lead, Agent and Notification — things
  the Event domain must not import.
- **Writes outside Kanvas are opt-in per company:** `lead_appointment_reconciliation` (off by default)
  gates the whole job. `lead_appointment_reconciliation_write_back` (on by default) sets Completed /
  Missed in the CRM. `write_back_pending` is set on the Event *before* its status, so a write the CRM
  did not take, or a run that died after deciding, is sent again each run while the appointment is
  inside the 3-day window. An outcome the CRM itself decided is never written back.
- **A reschedule message counts as sent only when the provider took it.** A filed message is not a
  delivered one: `AgentReachOutOnChannelAction::refusal()` says why the provider refused, and the next
  channel is tried.

An appointment whose Event the pull could not create is not reconciled.

VinSolutions specifics (visit log, outcome PUTs) are in
`Connectors/VinSolution/Appointments/VinSolutionAppointmentOutcomeProvider.php`.
