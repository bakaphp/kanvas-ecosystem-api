# Appointments — did the attendee show

An appointment is an Event of the `Appointment` type with a lead or a person on it
(`AppointmentRepository`). Once its local day has ended, `ReconcileAppointmentsAction` decides it: the
attendee came in that day → Event status `Completed`, nobody came → `Missed`. What a missed one sets off
is not decided here: see [`Guild/Appointments`](../../Guild/Appointments/CLAUDE.md).

- **No CRM id in this domain.** Appointments are found by their Event type and attendee, never by a
  third-party id. The system that knows who came in is an `AppointmentOutcomeProvider` a connector
  implements and hands in from its own job; how an Event maps to an appointment over there (a custom
  field the connector writes) is that connector's business. An appointment booked in Kanvas and never
  sent to a CRM is decided like any other, and the provider's write-back is a no-op for it.
- **The attendee is the lead when the Event carries one, else the person** (`attendeeOf()`). An
  `Appointment` Event with neither is not an appointment for this purpose and is left alone.
- **No table of our own.** The outcome is the Event's status; everything else that was done with the
  appointment (attempts, write-back pending, who was emailed and when, outreach sent/skipped and why) is
  one custom field on the Event, `appointment_reconciliation`, read and written only through
  `Support\AppointmentReconciliation`.
- **A decided Event never changes again.** `RecordAppointmentOutcomeAction` writes with one conditional
  update and returns false when the Event was decided since the caller read it. A visit outcome is also
  bound to the version its day was read for (`decidedOn`): moved since, it is not written, and the new
  day's run decides it. A CRM pull that brings a rep's outcome uses the same action (source
  `crm_status`).
- **The day is the latest version's.** The window query matches any version, then keeps the Event only
  when its latest version starts inside the window: an Event moved to another day still has its old
  version, and that one must not decide it.
- **An unread CRM is never a no-show.** A failed visit read, a truncated list, a visit row without an
  id, an attendee whose refresh threw, or one the provider cannot name leaves the Event undecided
  (`check_attempts`++). 48h after its day it is flagged unreconcilable for that day (`unreconcilable_day`); moved to another day by the CRM, it is checked again. Don't "simplify" this into
  missed.
- **Visits match the customer, not the lead** (`ShowroomVisit::isSameVisitorAs`): a visit logged under
  another lead of the same customer counts.
- **Only recent days.** Appointments are decided within 3 days of their day, so turning a company on
  decides nothing old.
- **Opt-in per company:** `appointment_reconciliation` (off by default) gates the whole job.
  `appointment_reconciliation_write_back` (on by default) sets Completed / Missed in the CRM.
  `write_back_pending` is set on the Event *before* its status, so a write the CRM did not take, or a
  run that died after deciding, is sent again each run while the appointment is inside the window. An
  outcome the CRM itself decided is never written back.
