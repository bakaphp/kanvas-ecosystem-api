# Domex (iPlus API) — domestic order fulfillment

Domestic Dominican Republic shipping with Domex for Cabinet, on the iPlus platform API. Plan, decisions and open questions live in `.planning/cabinet/features/domex-courier/` (design.md, tasks.md, preguntas-domex.md).

## How an order moves

Same delivery order type as DHL (Souk, "Delivery orders"): `confirmed` -> `ready-for-dispatch` (staff, package packed) -> `dispatched` (set by the booking) -> `delivered` or `returned` (set by the poller). `DomexHandler::setup()` stores the credentials, checks them with a token, creates the delivery order type and the shared status notice rule; connecting installs the booking rule.

- **Price**: the admin picks a Domex service and its price in the tier offer before the purchase. `Providers/DomexShippingProvider` quotes every configured service at 0 DOP only so the offer can pick it; Domex is registered as an unpriced provider, so `ValidateShippingTierOfferAction` only accepts it in a `fixed` offer. What Domex bills arrives later in its prefactura (per pound + ITBIS).
- **Booking** runs on Souk's shared skeleton: `Booking/DomexShippingCarrier` + `Activities/CreateDomexShipmentActivity` on `to_status == ready-for-dispatch`. `POST /Logistica/Ordenes` with `numero` = the order number (Domex shows it as the tracking), `fleteID` = the tier service, `enviaID` = the API username, the province code from `resources/provinces.php`; the answer's `Referencia` (`WR…`) is the guide and `tracking_client_id`, and the keys needed later (`companiaID`, `oficinaID`, `transaccionID`, `documentoID`) go to the `domex_order_keys` custom field. The label (`GET /Sistema/ImpresionURL`, base64 PDF) is attached as `domex-label` and never blocks the dispatch.
- **Tracking** is polled hourly by `kanvas:domex-poll-tracking` on Souk's shared tracking loop: `GET /Courier/PaquetesEstatus` per guide, codes mapped by `Enums/DomexStatusEnum` (from Domex's status sheet). `CDE`/`Entregado` delivers, `ORT` returns, the rest only feed `order_shipping_events`.
- **Invoicing and the pickup request are manual in Enviamex.** Domex's flow is create -> invoice -> request pickup (one pickup can carry several guides); the API documents no endpoint for either, so a guide stays `ORD` until Cabinet invoices and asks for the pickup in the portal.

## Foot-guns

- **Province by code, city and sector by name.** `recibeProvinciaID` takes the code from Domex's ERP province sheet; `recibeCiudadID` and `recibeSectorID` take the names from its territorial distribution sheet (TEST, 2026-12-28). A name in `recibeProvinciaID` throws the whole address into the wrong slots. The sector comes from the order address's `county`, sent only when it differs from the city and the province: the store repeats the city there when no sector is chosen, and Shopify's sync stores the province.
- **`fleteID` is the Domex product code**, as named in its status sheet (`P02-001445` Enviamex national). The Postman sample's `4` books air freight at a much higher balance.
- **Lookup is by tracking, not by number.** `GET /Logistica/CheckPointTrack?CompaniaID=01&ClienteID=<username>&Tracking=<order number>` finds an order right after it is created; `GET /Logistica/Ordenes?Numero=` and `/Courier/Trackings` answer `[]` for an existing order. An unknown tracking answers 200 with malformed JSON, read as not found.
- **Never send a partial or reshaped order in a `PUT /Logistica/Ordenes`.** A test PUT with the full body overwrote the recipient on an order; how to annul an order (ANULADO) is still open with Domex, so a cancel after booking only flags the order for manual review and emails the owner (`Activities/FlagCancelledDomexShipmentActivity`, on Souk's shared `FlagCancelledShipmentActivity`, like DHL); staff annul the guide in Enviamex.
- **`PaquetesEstatus` dates are local.** `Fecha` comes without offset and `ZonaHoraria` beside it, even with `FechaFormato=UTC`.
- **`base_url` and `token_url` must be https on `iplus.tech`**: a company admin types them on connect, so `Domex::viaRequest` refuses any other host instead of letting the server call it.
- **The token is a `password` grant** (client id/secret + username/password) and is cached by a hash of the credentials, never by company id. The public docs at developer.iplus.tech cover the whole iPlus platform: endpoints listed there may not be enabled for Domex, and pages carry field names only.
- **No client is cached in a static**: `Client` is built per call from company settings (Octane).
