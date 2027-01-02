# VinSolutions co-buyer reconciliation proposal

The participant and submitted message remain local when history records `missing_contact_id`.
No reconciliation runs today. A separate approval would be required for the following process:

1. When an existing workflow links a contact, find skipped submissions for that participant in the same app, company and lead. Confirm consent, current participant role and the latest submitted form. Stop for manual review if the link is ambiguous or the lead has another co-buyer.
2. Lock the submission and check prior completion and the remote association. Never create a contact or another local participant. Apply only missing steps, recording contact and association completion separately. Resolve uncertain writes by read-back before any retry.
3. Expire stale work, limit retries and refer conflicts to an authorized operator. Record only controlled outcomes and counts, never contact identifiers or form data.
