# Appointments — what sales does about a miss

The Event domain decides whether an appointment's attendee showed
([`Event/Appointments`](../../Event/Appointments/CLAUDE.md)). This folder is what follows a `Missed`
one, which needs Lead, People, Agent and Notification. It stores nothing: every step reads and stamps
the Event's `appointment_reconciliation` field, so a run that dies halfway is finished by the next one
and nothing happens twice.

- **`FollowUpMissedAppointmentsAction`** runs after the reconcile, from the same connector job: the
  email once the company's notify hour has passed (`appointment_reconciliation_notify_hour`, default
  8), and 24h after that the agent's reschedule message.
- **Who is emailed depends on the attendee.** A lead's miss goes to its owner (else its user). A person
  has no owner, so theirs goes to the users holding the `MissedAppointmentReport` role in that company,
  and to the company's owner while nobody holds it. The role is created with new apps; an existing app
  gets it with `kanvas:create-role MissedAppointmentReport {app_id}`.
- **The agent writes on a lead.** Its channels, its open/closed state and the reach-out action are all
  the lead's. An appointment made with a person is written about through their most recent open lead
  (`RescheduleMissedAppointmentAction::leadFor`), and skipped as `no_open_lead` without one; the email
  then says nothing about a reschedule.
- **The message is skipped, with the reason on the Event,** when the lead is closed or gone, the person
  is do-not-contact, AI is off, the customer already has a later appointment (or this one was moved
  later), or anyone but the agent wrote since the email. The lead is pulled from its CRM first; a pull
  that keeps failing gives up after 48h.
- **A message counts as sent only when the provider took it.** A filed message is not a delivered one:
  `AgentReachOutOnChannelAction::refusal()` says why the provider refused, and the next channel is
  tried.
- **Only recent misses.** Followed up within 7 days of the appointment, so turning a company on never
  writes to anyone about old ones.
- **Nothing here imports a connector.** A second CRM adds its own provider, job and command, and its
  job calls the same two actions.
