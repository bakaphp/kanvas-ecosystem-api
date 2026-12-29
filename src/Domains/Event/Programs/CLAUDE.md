# Event Programs

A program groups events a person takes together (a set, a specialization, a certificate track). It
is complete with all of its events, or with `required_count` of them.

## Three tables

| Table | What it is | Who writes it |
|---|---|---|
| `event_programs` | The program | CRUD (`createEventProgram` …) and connectors |
| `event_program_events` | Its events, in order (`position`) | `Program::syncEvents()` only |
| `event_program_people` | One row per person and program: `registered_count`, `completes_on` | `RebuildProgramProgressAction` only |

`event_program_people` is derived. Nothing edits a row by hand, and no code increments one: every
change recomputes the whole program from registrations, so it cannot drift.

## The rule, in one place

`ProgramProgressRepository::registeredEvents()` is the only definition of "this person has this
event". A registration counts when:

- it is not deleted, and neither is its version or its event;
- its participant type has `counts_as_attendance = 1` (off for interested, cancelled and the like);
- neither the version's status nor the event's is the cancelled one (`EventStatus::cancelledKey()`,
  matched on slug, else name; a tenant whose status is named in another language sets the slug).

It is keyed on `people_id`, not the participant: a merged person owns several participant rows.
Two editions of one event count once, with the earliest end date.

Kanvas records no attendance, so a registration is the evidence. That is why the row holds
`completes_on` (the day the last required event ends) and not a completed flag: a person
registered for every event completes the program on that day, with no write needed when it comes.
"Completed" is `completes_on <= today` (`ProgramProgress::isCompleted()`).

A program's `start_date` / `end_date` are information only. They do not limit which registrations
count.

## What triggers a rebuild

`ProgramProgressSourceObserver` is attached to `EventVersionParticipant`, `EventVersion`, `Event`,
`Participant`, `ParticipantType` and `EventStatus` (a rename can make a status the cancelled one),
and `MergePeopleAction` calls `queueForPeople()` once the merge is done. Each one only names the
programs that went stale. A registration is looked up by version id, the one it has and the one it
left, never through its `eventVersion` relation, which can still hold the old one.

`RebuildProgramProgressJob` does the work on the `default` queue, unique per program and delayed
30 seconds so a burst of registrations is one run. It is dispatched after the `event` connection
commits: the unique lock is checked at dispatch, so a job queued inside a transaction could be
swallowed by a pending one that then runs before the commit.

**One rebuild of a program at a time, whoever asks.** `RebuildProgramProgressAction` holds a
per-program cache lock, so the job, the command and an import never write alongside each other; the
later one waits (`LOCK_WAIT_SECONDS`), then reads again, so an older snapshot cannot be written
last. The job's `$timeout` stays below `LOCK_SECONDS` so a run cannot outlive its lock. The action
does nothing for a deleted program: a queued job restores its model without the soft-delete scope,
and would otherwise revive the rows the delete flagged.

A model that starts to affect the rule needs the observer and its columns in `WATCHED`.

**Bulk paths.** Queueing follows `ReportRefreshSuppressor`: inside `ReportRefreshSuppressor::while()`
nothing is queued, and the caller owes one `ProgramProgressService::rebuildCompany()` at the end
(`kanvas:intras-import` does this). `kanvas:events:rebuild-program-progress {app_id} {--company=}`
recomputes on demand.

## Rows that stop applying are flagged, not deleted

A person who drops every event of a program keeps the row with `is_deleted = 1` and gets it back if
they register again; deleting a program flags its rows in one statement. The reporting layer cannot
remove a flat row in an incremental refresh, so it needs a row to overwrite with the flag. Read
through Eloquent (`ProgramProgress::query()`, `People::programProgress()`) and the flagged rows are
already hidden.

## Reports

`Program` and `Event` carry `ReportSourceObserver` (an event's name and deletion show in every
row of its programs), and the rebuild dispatches a refresh for the progress rows it changed. `UpdateProgramAction` saves before and after `syncEvents()` on purpose: each
`saved` reports the events the program has at that moment, and the ones it lost are as stale as the
ones it gained.

## Not built

Notices ("you are missing X to complete the program") are not in this domain yet.
