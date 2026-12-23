# VpnHood! Partner Connector — Developer Guide

Developer-facing documentation for this repository. End-user/partner install steps are in
the top-level `README.md`; this document explains the **internals and the upstream API
contract** so the connector can be maintained and extended.

## What this repo is

A single WHMCS **server/provisioning module** (`vpnhoodpartner`) that a partner installs on
**their own WHMCS**. Instead of talking to a VPN access server, it provisions by calling the
partner's upstream provider WHMCS, where the **VpnHood! Partner Hub** addon is installed.

```
Partner's customer ─▶ Partner WHMCS (this module) ─▶ Provider WHMCS (Partner Hub API) ─▶ Access server
                                                       (paid from partner's prepaid credit)
```

The upstream Hub addon lives in the separate **VpnHood.WHMCS** repo
(`modules/addons/vpnhoodpartnerhub/`). This connector is intentionally decoupled and knows
**only** the Hub's HTTP contract (below) — it never touches the access server.

## Layout

```
modules/
  addons/vpnhoodpartnerconfig/
    vpnhoodpartnerconfig.php   global Hub connection settings (URL, key, secret)
                               + the addon page: upstream product sync
    hooks.php                  the daily update check, ticket IP clearing, and the cron's
                               repeat of a Create the Hub did not answer
    vhcontract.json            names the module, its package and its repo for the update panel
  widgets/
    vpnhoodupdates.php         the admin home page's VpnHood! Modules panel
  servers/vpnhoodpartner/
    vpnhoodpartner.php         WHMCS lifecycle hooks + _ConfigOptions + _ClientArea
                               + the Module tab (order ids, reconcile)
    lib/HubClient.php          cURL client for the Hub API (key/secret over HTTPS); records
                               what the Hub supports (X-Vpnhood-Hub-Features)
    lib/HubApiException.php    a failed call: Hub rejection (code, details) vs unknown outcome
    templates/
      clientarea.tpl           shows the delivered access code
      error.tpl
    vhcontract.json            as above, for the provisioning module
    whmcs.json
```

## Connection / configuration

This is a **server module** (`RequiresServer => false`) paired with a companion **addon**,
`vpnhoodpartnerconfig`, that holds the single global Hub connection — mirroring the
`vpnhoodconfig` + MANAGER pattern in the VpnHood.WHMCS repo. The partner configures it once
under **System Settings → Addon Modules → VpnHood Partner Connector Configuration**; there is
no WHMCS "Server" to set up.

`HubClient::fromConfig` reads the addon settings from `tbladdonmodules`:

| Addon setting   | Used as |
|-----------------|---------|
| `HubUrl`        | Hub base URL (bare host or full URL) |
| `ApiKey`        | partner API key → `X-Vpnhood-Key` |
| `ApiSecret`     | partner API secret → `X-Vpnhood-Secret` |
| `SkipTlsVerify` | DEV ONLY: skip TLS certificate verification |

The API path `/modules/addons/vpnhoodpartnerhub/api.php` is appended automatically
(`HubClient::API_PATH`).

The addon also holds `ClearTicketIpAddresses` (yesno, off while unset), which nothing in the
connection reads: while it is on, the addon's `hooks.php` keeps no IP address on tickets. WHMCS
records the client's IP on the message that opens a ticket from the client area and on each
ticket rating, and no WHMCS setting turns that off; `TicketOpen` and `TicketOpenAdmin` clear the
new ticket's, and the daily cron clears the rest (ratings, and tickets stored before). The hub
package carries the same option under its own function names (VpnHood.WHMCS
`includes/hooks/vpnhood-ticket-ip.php`), so an install running both packages loads both. Covered
by the hub repo's `tests/integration/ticket-ip.test.sh`.

Product config option `configoption1` = **Upstream Product** (`downstreamRef`). It is a
**dropdown** populated live from the Hub (`getProducts`), so the partner picks from exactly
the products the provider mapped to their account. `_ConfigOptions` also renders a config-time
**compatibility check** (`vpnhoodpartner_cycleNotice`), caught before any customer orders:

1. **Payment Type** — the partner product's WHMCS Payment Type (`tblproducts.paytype`:
   `free`/`onetime`/`recurring`) must equal the upstream product's `paymentType`. This is
   checked *first* because billing cycles only exist for recurring products — WHMCS stores a
   one-time price in the `monthly` pricing column, which a pure cycle comparison would
   misread as a phantom Monthly cycle.
2. **Billing cycles** (recurring products only) — when both sides are `recurring`, the
   product's enabled Pricing cycles must all be offered by the selected upstream product's
   `availableCycles`; otherwise a warning is shown.
3. **Allow Multiple Quantities** — with this Pricing-tab option WHMCS creates ONE service
   with quantity N (paid N×), but the connector stores exactly one `upstreamOrderId` +
   `accessCode` per service, so it cannot deliver N keys. The notice flags the option
   (comparing against the upstream's `allowMultipleQuantities`, `null` on older Hubs), and
   `_CreateAccount` rejects any service with quantity > 1. The Hub additionally rejects
   `order` calls with `quantity > 1` unless the upstream product allows multiple quantities.

## Product sync (addon page)

`vpnhoodpartnerconfig_output()` renders the addon's own admin page (**Addons → VpnHood
Partner Connector Configuration**). It calls the Hub's existing `getProducts` — **no new Hub
action, so the cross-repo contract is unchanged** — lists every product the provider mapped
to this partner, and creates a local WHMCS product for the ones that do not exist yet.

"Exists" is keyed on `tblproducts.servertype = 'vpnhoodpartner' AND configoption1 =
downstreamRef` — the same pair `_CreateAccount` sends upstream, so the page's status column
answers exactly the question that matters.

Created products (via the `AddProduct` localAPI):

| Field | Value | Why |
|-------|-------|-----|
| `module` / `configoption1` | `vpnhoodpartner` / `downstreamRef` | the mapping the connector needs, preselected |
| `paytype` | upstream `paymentType` | a mismatch is what `vpnhoodpartner_cycleNotice` flags |
| enabled cycles | upstream `availableCycles`, at **0.00** | the Hub says what a product *is*, never what to charge |
| `hidden` | yes | a 0.00 product must not be orderable before the admin prices it |
| `autosetup` | `payment` | provision when the customer's invoice is paid |
| `allowqty` | left off | the connector stores one `upstreamOrderId` + `accessCode` per service and rejects quantity > 1, so mirroring the upstream's setting would create a product whose orders always fail |

WHMCS specifics this relies on (verified on **9.0.3**):

- In `tblpricing`, a cycle column of `-1` means *disabled*; passing **0** through
  `AddProduct`'s `pricing` array is what **enables** a cycle. So the payload enables exactly
  the upstream's cycles and leaves the rest at -1.
- `AddProduct` writes only the currencies it is given, so the payload covers every row in
  `tblcurrencies`.
- `AddProduct` **silently ignores `allowqty`** — which happens to match the intent above, but
  means it can never be set from here.
- There is **no `DeleteProduct` API**. The sync is therefore deliberately **create-only**: it
  never edits or removes an existing product, and re-running it is a no-op.

A POST may only create a ref present in the `getProducts` response *just fetched for that
request* — the form's values are never trusted on their own. The form is CSRF-protected with
a per-admin-session token (same pattern as the Hub addon).

The page also flags products that need attention: a **Payment Type mismatch** against the
upstream, **Needs pricing** (every enabled cycle still 0), and **Hidden**.

Covered by `tests/integration/sync-products.test.sh` in the **VpnHood.WHMCS** repo.

## Lifecycle → Hub action mapping

| WHMCS hook | Hub action | Notes |
|------------|-----------|-------|
| `_CreateAccount` | `order` or `linkOrder`; `orderForBrand` or `linkOrderForBrand` for an explicit brand | sends `billingCycle`, the service id as `customerReference`, its `idempotencyKey`, and the saved brand ID if explicit; stores `upstreamOrderId` + `accessCode` + `accessTokenId` |
| `_Renew` | `renew` | pays one upstream cycle from partner credit, or nothing when a full cycle is already paid (`current`) |
| `_SuspendAccount` | `suspend` | forwards WHMCS's `suspendreason` upstream as `suspendReason` |
| `_UnsuspendAccount` | `unsuspend` | |
| `_TerminateAccount` | `terminate` | then clears the service's key: the next Create is a new purchase |
| `_Refund` (admin button, `_AdminCustomButtonArray`) | `refund` | then sets the service Terminated here and clears the key, with no second Hub call (see *Refund*) |
| `_ClientArea` | — | renders the stored `accessCode` directly; no Hub call on page view |
| `_AdminServicesTabFields` / `…Save` | — | the Module tab: order and key ids; the reconcile panel (below) |

The client area shows the access code delivered at provisioning time — no button, no AJAX,
no re-fetch through the Hub. If the upstream code is ever rotated, the stored value goes
stale until the next full provisioning; there is currently no live re-fetch path from the
connector.

**Renewal is manual upstream.** Recurring Hub products do not auto-renew: the upstream WHMCS
generates a renewal invoice and leaves it Unpaid until `renew` settles it from the partner's
credit. `renew` takes no `nextDueDate` — the upstream derives the new term when the invoice is
paid. It pays one cycle whenever less than a full cycle is left, generating the upstream invoice
itself if WHMCS has not yet; with a full cycle or more still paid it charges nothing and answers
`status: current` (a success), so a partner never holds two cycles. A renewal a customer pays a
full cycle or more ahead therefore extends nothing upstream, and the key would end a cycle before
the term they paid for: keep WHMCS's Invoice Generation lead time (Automation Settings, and its
per-cycle overrides) shorter than the cycle. A lapsed term renews from the day of the renewal. A new key's first term ends a day after its cycle, and the key expires
at the hour its order was placed, so it still runs when an app store renews the subscription
that day. The `_Renew` hook can therefore run at any time, an in-app renewal included.

**Termination is final upstream.** The Hub refuses `suspend`, `unsuspend` and `renew` of an
order whose service has ended (Terminated, Cancelled or Fraud) with `409 service_ended`, so no
sequence of calls brings back a key that was terminated or refunded; the connector shows the
message. The Hub also runs one action per partner account at a time; a call that waits more
than 15 s answers `409 in_progress` (press the button again).

## Refund

The admin-only **Refund** button (`vpnhoodpartner_AdminCustomButtonArray` →
`vpnhoodpartner_Refund`) sends `refund`. Inside the Hub's refund window (7 days after payment by
default; VpnHood sets it) the Hub ends the key and returns what the order cost to the
partner's VpnHood credit, on an Active, Suspended or already Terminated service alike. Only a
key's first purchase is refundable: a renewed key, or one with any later invoice, answers `409
not_refundable`; after the window, `409 refund_window_closed`, and Terminate still ends the key
without returning credit. The Hub's rules and their reasons are in its addon `README.md`
(*Refunds*) and `docs/ARCHITECTURE.md`.

On success the connector finishes **here, without a second Hub call**: the service is set
Terminated (`UpdateClientProduct`) and the same properties Terminate clears are cleared, so
the next Create is a new purchase. A second Hub call (`ModuleTerminate` relaying `terminate`)
was rejected: if it failed, the partner would be credited upstream with the service still
Active here. If the local step fails, the message says to press Refund again: the Hub answers
a repeated refund with `refunded` and returns nothing more, and the local step runs again. The
refund is logged in this WHMCS's activity log with the amount.

There is no feature flag: a Hub that predates refunds answers `404 Unknown action` and changes
nothing, and the connector says the Hub "does not offer refunds yet". The button refunds
VpnHood's side only; the partner refunds their own customer in their own WHMCS.

## Create is safe to repeat (against a Hub with `idempotency-v1`)

A Create whose response is lost — a timeout, a gateway `504` while the Hub still finished —
leaves the service Pending with no order id, although the partner was charged. Pressing
Create again must return that order, not buy a second one; so must two Creates of one service
running at once. Hence:

1. **One key and brand per order, saved before anything is sent.** `vpnhoodpartner_orderIntent()`
   takes a named lock on the service, saves the intent and reads it back. A repeat uses the same
   key and brand even if the product was edited. Keys created by earlier connectors keep the
   implicit default. An explicit replacement, Terminate or Refund clears the intent.
2. **Terminate clears the key**, so a Create after Terminate is an intentional new purchase.
   A Create under a key whose order is already terminated upstream gets `409 key_spent`.
3. **What the Hub supports** comes from its `X-Vpnhood-Hub-Features` header, recorded by
   `HubClient` from every answer that is the Hub's own JSON envelope — errors included, so the
   first answer after an upgrade may teach it. An answer without the header clears it (a Hub
   rolled back, or another Hub at the same address); a timeout or a proxy's error page
   changes nothing. The record (`tblconfiguration.VpnHoodPartnerHubFeatures`) is keyed on the
   endpoint and API key, so changing either forgets it. An older Hub ignores the key and buys
   on every Create — so everything below depends on `idempotency-v1`.
4. **The error message says whether Create again is safe.** After a timeout, a 5xx, a proxy
   page, `in_progress` or `not_delivered`: with `idempotency-v1`, "pressing Create again
   returns it without charging twice"; without it, "do not press Create again — check your
   VpnHood account first". `not_provisioned` / `needs_reconciliation`: VpnHood support is
   finishing the order, a repeat is refused until then.
5. **Reconcile** (Module tab, `vpnhoodpartner_reconcileField`). A keyed Create whose
   `customerReference` already has live orders placed **without** a key — by an older
   connector, whose response may have been lost — is refused with `409 reconcile` listing them.
   The Module tab then lists the candidates with **Link to VpnHood order #** and **Order a new
   key**; the admin picks one, clicks **Save Changes** (`_AdminServicesTabFieldsSave` stores
   `hubLinkOrderId`, or rotates the key and stores `hubConfirmNewPurchase`), then presses
   **Create**, which sends `linkOrder` or `order` with `confirmNewPurchase: true`. Through the
   standard Create, WHMCS activates the service itself. The panel is shown only while the Hub
   advertises `idempotency-v1`: an older Hub has no `linkOrder`, and answers it with `404`
   rather than buying.

## A call the Hub never answered is sent once more

`HubClient::call` sends a failed call again, once, 3 s later (`RETRY_DELAY_SECONDS`), only when
the Hub itself never answered it and the connector can repeat the request (`worthRetry`):

1. **The request never went out**: a name lookup, connect or TLS error, or the 10 s connect
   timeout, before cURL reached pre-transfer (`PRE_REQUEST_ERRORS`). Nothing reached the Hub, so
   any action goes again.
2. **It went out, and a gateway's 5xx page came back** instead of the Hub's JSON (a web server
   restarting behind the proxy, a timeout at the proxy), **or the exchange was cut off** (nothing
   came back, a reset, an answer cut short: `INTERRUPTED_ERRORS`): the Hub may
   have run it, so only an action it answers the same when repeated: reads, `renew`, `refund`,
   `terminate` (`REPEATABLE_ACTIONS`), and `order` / `linkOrder` and their branded
   `orderForBrand` / `linkOrderForBrand` when the request carries the service's
   `idempotencyKey` and the Hub advertises `idempotency-v1` (`KEYED_ACTIONS`). Not `suspend` or
   `unsuspend`: a late repeat could undo the opposite action taken meanwhile.

Never again: the Hub's own error (its JSON envelope, any status), a 4xx page, any other cURL
error (a certificate the client refuses fails the same way every time), an action in neither list. The whole call, retry included, has 60 s
(`CALL_SECONDS`): a payment that provisions on the spot waits for it, so the retry gets what the
first attempt left, and none when less than the connect timeout is left. Each retry is written to
the activity log; when both attempts fail, the error ends with "(tried twice, 3 s apart)", and
`wasSent()` is true if either attempt may have reached the Hub. Test:
`VpnHood.WHMCS/tests/integration/connector-retry.test.sh`, against a fake Hub on the dev box.

## A Create the Hub did not answer is repeated by the cron

When the retry above fails too, the service stays Pending, and the partner's own cron creates it
again until the Hub answers, for 72 hours (`VPNHOODPARTNER_RETRY_HOURS`):

1. **Which failures.** `HubClient::canOrderLater`: those `worthRetry` finds safe to repeat, and the
   Hub's `in_progress` / `initializing` ("not yet"). The brand check before a branded order counts
   too: the order was never sent. Any answer that is a "no" ends the wait, as does success.
2. **What is stored.** `vpnhoodpartner_scheduleRetry` saves the end time once, at the first such
   failure (`hubRetryUntil`, UTC), and the error message, which WHMCS shows in the Module Queue,
   names it. Later failures keep it, so a service has 72 hours in all, and a Create that fails after
   that starts no new wait.
3. **Who does it.** `vpnhoodpartnerconfig_createWaitingServices` (the addon's `hooks.php`,
   `AfterCronJob`) runs `ModuleCreate` for each waiting service that is still Pending and whose
   invoice is not Refunded or Cancelled. Every try sends the service's own `idempotencyKey`, so it
   is one purchase. A try the Hub does not answer ends the run, as each may take up to a minute;
   the services come in random order, so one that always fails cannot hold up the others.
4. **The welcome email.** WHMCS sends it when it creates a service at payment, not after
   `ModuleCreate`, so the hook sends the product's own.
5. **Only where the hook runs.** WHMCS loads `hooks.php` only for addons in its hook list. Without
   it, nothing is stored and the message does not promise a retry. `vpnhoodpartnerconfig_upgrade()`
   puts an addon activated before 1.2.1 on that list.

An in-app purchase never waits here: the `vpnhoodiap` addon removes an order whose Create failed,
and places a new one when the app asks again.

Tests: `tests/unit/retry.test.php` here (`php tests/unit/retry.test.php`), and
`tests/integration/connector-wait.test.sh` in **VpnHood.WHMCS**, on the dev WHMCS.

## Upstream Hub API contract (must match VpnHood.WHMCS)

`POST <hub>/modules/addons/vpnhoodpartnerhub/api.php`, JSON body `{ "action", ... }`,
headers `X-Vpnhood-Key`, `X-Vpnhood-Secret`. Response envelope:
`{ "success": true, "data": {...} }` or `{ "success": false, "error": "...", "code"?: "...", "details"?: {...} }`,
and the header `X-Vpnhood-Hub-Features` (comma-separated; `idempotency-v1`, `brands-v1`) on every response
of a Hub that has them. `HubClient::call` unwraps `data` and throws `HubApiException` on
`success=false` (with `code`, `details`, the HTTP status, and whether the Hub itself answered).

| Action | Request params | `data` returned |
|--------|----------------|-----------------|
| `getBalance` | — | `clientId, balance, currency` |
| `getProducts` | — | `products[] { downstreamRef, name, paymentType, allowMultipleQuantities, billingCycleMonths, availableCycles }` |
| `getBrands` | — | `ownBrandName`, `defaultBrandId`, `brands[] { brandId, name }` (the reseller's grants only) |
| `order` | `downstreamRef`, `billingCycle?`, `quantity?`, `customerReference?`, `idempotencyKey?`, `confirmNewPurchase?` | `replayed`, `keys[] { upstreamOrderId, customerReference, deliveryType, accessTokenId + accessCode \| csv }` |
| `linkOrder` | `idempotencyKey`, `upstreamOrderId`, `downstreamRef`, `billingCycle?`, `customerReference?` | as `order`, plus `linked: true` |
| `orderForBrand` / `linkOrderForBrand` | same as `order` / `linkOrder`, plus explicit `brandId` | same as their corresponding default-brand actions |
| `renew` | `upstreamOrderId` | `status` (`renewed`, or `current` when a full cycle is already paid), `nextDueDate` |
| `suspend` | `upstreamOrderId`, `suspendReason?` | `status` |
| `unsuspend` / `terminate` / `cancel` | `upstreamOrderId` | `status` |
| `refund` | `upstreamOrderId` | `status: "refunded", amount` (the same on a repeat) |
| `getOrder` | `upstreamOrderId` | `status, nextDueDate` |
| `getAccessCode` | `upstreamOrderId` | `deliveryType`, `accessTokenId + accessCode` or `csv` |
| `getTransactions` | — | `transactions[]` |

Before an explicit brand purchase or link, the connector confirms live support with `getBrands`.
It uses the brand-specific action so that a Hub on an older build rejects it before placing an
order, including if a rollback happened after the probe. The default-brand actions retain their
previous behavior for existing products without a brand setting.

`idempotencyKey` (1-64 characters: letters, digits, `.`, `-`, `_`; case-sensitive) buys exactly
one unit, once: `quantity` must be 1, and a repeat with a different product, cycle, brand or
`customerReference` is refused. The error `code`s the connector acts on:

| `code` | HTTP | Meaning |
|--------|------|---------|
| `in_progress` / `initializing` | 409 | a request with this key, or another action on the same account, is still running (`initializing` comes only from Hubs before 1.2.20, during their first-use setup) — retry |
| `reconcile` | 409 | keyless live orders exist under this `customerReference`; `details.candidates[]` = `{ upstreamOrderId, product, billingCycle, status, placedAt }` |
| `key_mismatch` | 409 | the key belongs to a different request (or `linkOrder`: to a different order) |
| `key_spent` | 409 | the key's order is terminated or cancelled; a replacement needs a new key |
| `not_provisioned` / `needs_reconciliation` | 409 | paid, but VpnHood support must finish it; `details.upstreamOrderId`; do not order again |
| `not_delivered` | 409 | provisioned, the key could not be read; repeat the request, or `getAccessCode` |
| `insufficient_credit` | 402 | nothing was charged; top up and repeat (the key is free again) |
| `already_claimed` / `link_rejected` | 409 / 404 | `linkOrder` only: another key has that order, or it is not this purchase |
| `service_ended` | 409 | `suspend`, `unsuspend` or `renew` of an ended order (`details.status`); buy a new key |
| `refund_window_closed` | 409 | `refund` after the window, or refunds turned off; nothing changed |
| `not_refundable` | 409 | `refund` of an order the API does not refund (renewed, a later invoice, not bought through the Hub, …); nothing changed |
| `refund_incomplete` | 409 | `refund` ended the key but could not return the credit; VpnHood support finishes it |
| `renewal_blocked` | 409 | `renew` of a key whose renewal invoice also bills ended keys whose lines cannot safely come off (a payment already on it, a line not tied to a key, or nothing else left to pay); nothing was paid, VpnHood support fixes the invoice |

> `upstreamOrderId` is the upstream WHMCS **order id** and is the handle for every action.
> The Hub resolves it to the underlying service itself, scoped to the calling partner, so an
> order belonging to another partner returns `404`. Note `getAccessCode` does **not** take
> `accessTokenId` — the Hub resolves the token from the partner's own order and never trusts
> an id from the request.

> ⚠️ This table is the integration boundary. If you change it here, change it in the Hub
> repo's addon `README.md` and `docs/ARCHITECTURE.md` in the same release, or partners break.

`paymentType` is the upstream product's WHMCS Payment Type (`free`/`onetime`/`recurring`).
When absent (a Hub build predating the field), the connector must NOT assume a value: it
skips the Payment Type comparison with an "update the Hub" info notice and falls back to the
cycle-only check. `availableCycles` is a list of cycle lengths in months (e.g. `[1, 12]`),
meaningful only when `paymentType` is `recurring`. `billingCycle` is a WHMCS cycle name
(`monthly`…`triennially`); the Hub validates it against the product's `availableCycles` and
rejects an unsupported cycle (HTTP 422) — except for `onetime`/`free` products, where
`billingCycle` is ignored (WHMCS reports such services' cycle as "One Time", not a cycle
name) and the Hub places the order as `onetime`. The connector also warns at config time
from `_ConfigOptions` about both a Payment Type mismatch and, for recurring products, an
unsupported billing cycle.

## Stored service properties

WHMCS keeps them as admin-only product custom fields, created on first save:
- `upstreamOrderId` — required by every lifecycle relay.
- `accessCode` — the code delivered at provisioning time, rendered directly in the client
  area. It is **not** re-fetched from the Hub afterward.
- `accessTokenId` — the upstream token id: the handle that is unambiguous across both
  installs when support has to name a key.
- `isDefaultKey` — `yes` on the client's first key (parity with the Hub's store module).
- `idempotencyKey` — sent with every Create of the service; cleared by Terminate and Refund.
- `hubOrderIntent` — the brand and its accompanying `idempotencyKey`, saved before the first request.
- `hubReconcile`, `hubLinkOrderId`, `hubConfirmNewPurchase` — the reconcile panel's state and
  the admin's choice; cleared by the Create that acts on them.
- `hubRetryUntil` — until when (UTC) the cron creates the service again; cleared by success and by
  a refusal.

(CSV/bulk delivery is not stored by the connector; it delivers a single access code.)

## Extending

- **New lifecycle relay:** add a `vpnhoodpartner_*` hook that calls
  `vpnhoodpartner_relayLifecycle($params, '<action>')`; add the matching action to the Hub.
- **Surface more upstream data in the client area:** prefer storing it at `_CreateAccount`
  time over per-view Hub calls (keeps the client area fast and resilient to Hub downtime).
- **Errors:** always `logModuleCall('vpnhoodpartner', ...)` and return a `VpnHood Partner
  Error: ...` string from lifecycle hooks (WHMCS shows it in the admin/module log).

## Versioning

One number covers the whole repo. Both halves of the connector ship in one zip, are
released together and are only ever tested together, so they always carry the same
version — a partner running mismatched halves is running an untested combination, and
the addon page says so.

`VERSION` at the repo root is the source of truth; `scripts/set-version.sh` copies it
into the two places that ship it. SemVer, optionally with a pre-release tail
(`1.5.0-rc.1`) — but never build metadata (`+sha`), because PHP's `version_compare()`
cannot order it.

- **`modules/addons/vpnhoodpartnerconfig/vpnhoodpartnerconfig.php`** — the `'version'`
  key of `_config()`. This one is **functional**: WHMCS records it in `tbladdonmodules`
  and calls `vpnhoodpartnerconfig_upgrade()` when the file on disk declares a newer one,
  so this number is what triggers a partner's upgrade.
- **`modules/servers/vpnhoodpartner/whmcs.json`** — the `"version"` key. WHMCS has no
  native version display for provisioning modules, so the addon page reads it back
  (`vpnhoodpartnerconfig_versionLine`) and compares it with the addon's own.

Because the addon's number *drives behaviour on a partner's install*, the version has
to be correct in the committed source at the commit it describes. That is why it is a
file in the repo and not something derived from the git tag: a tag cannot carry a
number into the zip. The tag mirrors `VERSION`; it never defines it.

`vpnhoodpartnerconfig_upgrade($vars)` is the only hook that runs on an upgrade. Guard
every migration with `version_compare($vars['version'], 'x.y.z', '<')` and make it
idempotent — partners jump several versions at once, and a failed upgrade is re-run the
next time it is called. **Extracting the zip only adds and overwrites**: when a
release deletes a module file, `unlink()` it there or partners keep running dead code.

WHMCS calls it only when an admin opens **System Settings → Addon Modules**, so until a
partner's admin does, the new code runs against the old data. The hub's addons call theirs from the cron instead (`AfterCronJob`
→ `<module>_runPendingUpgrade()`, VpnHood.WHMCS `docs/ARCHITECTURE.md`, "Versioning &
releases"). That needs `hooks.php` loaded, which is what this addon's first migration is about:
`hooks.php` came in 1.2.1, and WHMCS loads it only for addons in its hook list, written at
activation and rebuilt when an admin presses Save Changes on any addon's Configure form.
`_upgrade()` from before 1.2.10 rebuilds the list the same way (WHMCS's own
`rebuildAddonHookCache()`).

## Releasing

`.github/workflows/release.yml`, run by hand — nothing releases on push.

```powershell
./_publish.ps1              # patch bump, tag, release
./_publish.ps1 minor        # or major / none
./_publish.ps1 -Version 2.0.0-rc.1   # exact number; auto-marked as a pre-release
./_publish.ps1 -Draft       # build and tag, but leave the release unpublished
```

`_publish.ps1` checks your tree matches `origin` (the zip is built from the pushed
branch, so uncommitted work would silently not be in it), dispatches the workflow and
follows it. Or use **Actions → Release → Run workflow**.

**The bump happens in CI, never locally.** The workflow increments `VERSION`, runs
`set-version.sh`, commits, tags `v<version>` and publishes. Two people releasing at
once cannot collide: `concurrency: group: release` serialises the runs, so the second
checks out the branch after the first has pushed its bump and reads the incremented
number. `patch` is the default; `minor`/`major` are a judgement about what changed and
stay a human decision.

The workflow refuses to release if `set-version.sh --check` finds drift, if the PHP
does not lint, or if the tag already exists — a shipped version is immutable, because
partners already have that exact zip.

`./_publish.ps1 -Republish` rebuilds and replaces the release for the version already
in `VERSION`, without bumping — for when the release itself needs re-cutting (bad
upload, changed release metadata) rather than the code. It is allowed **only while
nothing under `modules/` or `VERSION` has changed since that tag**, so the zip it
produces is identical; edits to docs, workflows or `_publish.ps1` never reach the zip
and so never block it. The existing tag is left where it is, and the old release is
deleted and recreated rather than edited.

Shipping *different* code under an unchanged version is the one thing releasing must
never do here, and the reason is WHMCS-specific: the version is the upgrade trigger.
A partner already on that version would never receive the change, because WHMCS
compares the number and would never call `vpnhoodpartnerconfig_upgrade()`. Two installs
would sit on the same version running different code, with nothing to reveal it. Bump.

The only permission it needs is `contents: write`, using the automatic `GITHUB_TOKEN`;
there is no secret to configure. If `main` is ever protected against direct pushes,
that bump commit is what will fail — allow `github-actions[bot]` to bypass, or release
from an unprotected branch.

The asset contains **only** `modules/` (plus a copy of `LICENSE` in each module folder).
Everything in it lands in the partner's WHMCS root, so `docs/`, `scripts/`, `tests/` and
`.github/` are deliberately absent — the workflow fails the build if any path outside
`modules/` gets in. It is published with a `.sha256` alongside.

The archive is **reproducible**: identical payload in, identical checksum out. Entries
are sorted, `-X` drops uid/gid and extra attributes, and every file is stamped with the
date of the last commit that touched `modules/` or `VERSION` — otherwise each file would
carry the runner's checkout time and every rebuild would differ. That is what makes
`-Republish` meaningful rather than just "upload it again".

The release is titled with the bare tag (`v1.0.1`), because the repo sidebar truncates
long release names and the version is the part that has to stay readable.

It is named `vpnhoodpartner.zip`, with no version in the filename, so that

```text
https://github.com/vpnhood/VpnHood.WHMCS.Partner/releases/latest/download/vpnhoodpartner.zip
```

is a permanent link the README can point straight at. The version is in the release
title, in the tag, and inside the zip where WHMCS reads it — the one place it has to be.

The release body is deliberately minimal: what the release is, and its checksum.
Install steps are **not** repeated there. Two copies of the instructions drift, and the
copy on the release page is the one nobody remembers to update; the README is the single
place installing is documented.

## README screenshots

`docs/images/*.png` are captured from a real WHMCS admin session, never mocked up, and
regenerated with:

```powershell
./scripts/capture-screenshots.ps1                      # from the dev WHMCS
./scripts/capture-screenshots.ps1 -Url https://…       # or any other install
```

It installs Playwright into a temp folder on first run (driving the Chrome already on
the machine — no browser download) and reads admin credentials from the secrets file that
`<Vh root>\.user\whmcs\dev.env` names, passing them through the environment so they never touch
the repo. That file names the dev WHMCS too, which this public repo never does. Re-run it
whenever the admin UI these steps describe changes.

Two things the script exists to get right, because doing it by hand is where screenshots
leak:

- **Sensitive values are overwritten in the DOM *before* the screenshot**, not covered
  by a box afterwards — a box can be cropped back off, a substituted value cannot. This
  matters more than it looks: WHMCS's Configure screen is a *single shared form holding
  every addon's settings*, so a naive capture of this module's fields also frames other
  modules' live API keys. Credit balances are replaced with a neutral figure, and
  **Skip TLS Verification** is un-ticked, since publishing it ticked would show partners
  doing the one thing that field warns against.
- **Every shot is an element screenshot scoped to the connector**, never a full page, so
  whatever else the source install happens to have does not appear.

Afterwards it scans what is *visible* in each captured element for credential-shaped
text and reports anything suspicious. Treat that as a safety net, not a substitute for
looking at the images — it has caught a real leak (a credit balance whose label and
figure live in different DOM nodes) that a glance would have missed.

**The script never writes to the WHMCS it captures.** That matters for one shot in
particular: `Create Missing Product(s)` only renders when an upstream product has no
local product yet (`vpnhoodpartnerconfig_renderSyncForm` returns early on "Nothing to
create"), so on a synced install the button is unreachable. Rather than create, delete
or repoint products to force that state — which mutates a shared install and leaves real
data wrong if a run dies half way — the script renders the same markup the module itself
emits for a missing product. **That markup must mirror `vpnhoodpartnerconfig_renderSyncForm()`**;
if the function's output changes, change `renderMissingState()` with it, or the
screenshot will document a UI that no longer exists.

Redaction is deliberately *narrow*. An early version replaced every money-shaped string
on the page and rewrote the sync blurb's "priced **0.00**" into "100.00 USD" — telling
partners the opposite of what the module does. Only the credit-balance line is
neutralised now, and the leak scan checks money only there for the same reason.

The Hub URL placeholder in the script must stay in step with the `Default` of the
`HubUrl` field in `vpnhoodpartnerconfig.php`, or the screenshot will show partners a
value their install does not have.

## Conventions & testing

- PHP 8.0+ (the update widget catches `\Throwable` without a variable); no PHP toolchain is
  configured in this environment, and CI only checks syntax (`php -l`) — verify on a live WHMCS.
- WHMCS module folder names: lowercase letters/numbers, no underscores/spaces.
- End-to-end test needs a partner WHMCS + a provider WHMCS running the Hub: create a product
  mapped to an allowed `downstreamRef`, place a test order as an end customer, confirm the
  key is delivered in the client area, then trigger renew/suspend/terminate and confirm they
  propagate upstream (check the Hub's `mod_vpnhood_partner_log`).
- Idempotent Create, reconcile and both directions of compatibility (this connector against
  the previous Hub release, the previous connector release against this Hub) are covered by
  `tests/integration/connector-idempotency.test.sh` in the **VpnHood.WHMCS** repo.
