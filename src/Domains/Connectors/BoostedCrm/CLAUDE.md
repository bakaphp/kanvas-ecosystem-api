# Boosted CRM Connector

Boosted CRM is a Zoho partner. Its webhooks are Zoho CRM functions called with an API key, so the
host is fixed in `Client::FUNCTIONS_URL` and each action names its function:
`SendLeadToBoostedCrmAction::FUNCTION_NAME` (`applypath_to_zoho`) takes one form submission and files
it as an Enquiry in the client's Zoho, where their own logic creates the lead. Kanvas only sends; it
reads nothing back and touches no Zoho record. A client on a Zoho data center other than `.com`
(`.eu`, `.in`, ...) would need the host made a setting.

## Which leads are sent

The workflow rule decides. `Boosted CRM Send Lead` sends every lead it runs for, so the rule on lead
created carries the condition that picks the form, e.g. `lead.get('apply_funnel') == 'apply3'`. The
activity checks nothing itself; a rule with no condition sends every new lead of the company.

## Payload

`DataTransferObject/Enquiry` is their field list. Name, email, phone and address come from the lead's
People; every other field is the form's answer, read from the lead's custom fields. Keys are compared
by letters and digits only (`Do_you_have_a_Co_Applicant_1` fills `Do_you_have_a_co_applicant1`).
Amounts go as numbers, the yes/no answers as booleans, `Date_Of_Birth` as `Y-m-d`. An empty field is
left out.

## Setup per company

1. `integrationCompany` with `boosted_crm` and `api_key` = the `zapikey` value from the URL Boosted
   sends.
2. A workflow rule on lead created running `Boosted CRM Send Lead`, with a condition on a field the
   form sets (above).
3. The form's receiver template keeps that field and the form's answers as lead custom fields.

A submission that creates no lead (for example a receiver that matches an existing one) fires no
lead created rule, so it is not sent.
