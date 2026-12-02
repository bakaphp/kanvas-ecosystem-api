# HubSpot CRM connector

Kanvas Leads are mirrored to HubSpot Contacts. The connector also mirrors lead notes as HubSpot
Notes; it does not create HubSpot Companies or Deals.

## Configure a company

Use the existing `integrationCompany` setup flow for the `hubspot` integration with:

```json
{
  "access_token": "<HubSpot private app access token>",
  "app_secret": "<HubSpot app secret used to sign webhooks>"
}
```

Both values are stored in the company's settings (`hubspot_access_token` and
`hubspot_app_secret`) and are removed when the integration is disconnected. The private app token
needs CRM contact read/write, note read/write, and CRM associations scopes. Never put credentials
in workflow or receiver configuration.

## Configure the webhook

Create a receiver with the `HubSpot CRM Webhook` action for the same app and company. Its URL is the
receiver's normal URL, `https://<Kanvas API host>/v1/receiver/<receiver UUID>`; the existing receiver
checks HubSpot's `X-HubSpot-Signature-v3` and `X-HubSpot-Request-Timestamp` headers before storing or
queuing a call. It verifies HubSpot's v3 HMAC-SHA256 signature over the request method, decoded full
URI, raw body and timestamp, and rejects timestamps more than five minutes old. No shared secret is
needed in the receiver configuration.

Subscribe the HubSpot app to `contact.creation`, `contact.propertyChange`, `contact.deletion`, and
`note.creation`. Contact changes are fetched from the HubSpot API before they are applied. Notes are
fetched with their contact associations. Inbound contact writes disable Kanvas workflows, and notes
carry their HubSpot note id in Kanvas so neither inbound nor outbound notes echo back to HubSpot.

## Workflow actions

Add `HubSpot Push Lead` to the Kanvas Lead created/updated workflow rules and configure it for the
HubSpot integration. Add `HubSpot Push Lead Note` to the created-message rule for lead notes. The
lead action creates or updates the linked HubSpot Contact and sends a HubSpot deletion when a linked
Kanvas lead is deleted. Notes without a linked HubSpot Contact are skipped.

## Integration catalog row

Seed the global integration once (the handler is discovered through the normal integrations
catalog):

```sql
INSERT INTO integrations (name, uuid, apps_id, config, handler, type, actions_id, receivers_id, is_deleted, created_at, updated_at)
VALUES ('hubspot', UUID(), 0, '{"access_token":{"type":"text","required":true},"app_secret":{"type":"text","required":true}}', 'Kanvas\\Connectors\\HubSpot\\Handlers\\HubSpotHandler', 'key', NULL, NULL, 0, NOW(), NOW());
```
