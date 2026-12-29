# Companies

## Setting audit trail

Changes to the company settings listed in `kanvas.audited_company_settings` (`config/kanvas.php`) are
written to `activity_log`. Add a key to that list to audit it. Default: `special_days`.

The hook is in `HashTableTrait` (`set`, `deleteHash`, `deleteAllSettings`) through
`isAuditedSetting()` / `auditSettingChange()`, which only `Companies` overrides. `setEncrypted`,
`setAll` and `del` go through them. Writing `companies_settings` with Eloquent or the query builder
is not audited.

| Column | Content |
|---|---|
| `log_name` | `company-setting-change` |
| `subject_type` / `subject_id` | `Kanvas\Companies\Models\Companies` / company id |
| `event` | `created`, `updated`, `deleted` |
| `causer_id` | authenticated user, `NULL` from a queue or command |
| `attribute_changes` | `{"old": {"<key>": ...}, "attributes": {"<key>": ...}}` |
| `properties` | `{"key": "<key>", "encrypted": false}` |

An unchanged value is not logged. When either side is encrypted no value is stored, and saving the same
secret again counts as a change. `activitylog:clean` removes rows older than
`activitylog.clean_after_days`.

Previous values of `special_days` for one company, newest first:

```sql
SELECT id,
       created_at,
       event,
       causer_id,
       JSON_EXTRACT(attribute_changes, '$.old.special_days') AS previous_value,
       JSON_EXTRACT(attribute_changes, '$.attributes.special_days') AS new_value
FROM activity_log
WHERE subject_type = 'Kanvas\\Companies\\Models\\Companies'
  AND subject_id = :companies_id
  AND log_name = 'company-setting-change'
  AND JSON_UNQUOTE(JSON_EXTRACT(properties, '$.key')) = 'special_days'
ORDER BY id DESC;
```
