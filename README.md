# VpnHood! Partner Connector (WHMCS)

[![Latest release](https://img.shields.io/github/v/release/vpnhood/VpnHood.WHMCS.Partner?label=download&sort=semver)](https://github.com/vpnhood/VpnHood.WHMCS.Partner/releases/latest)

Resell **VpnHood** VPN keys from **your own WHMCS** at **your own prices**, without
running any VPN infrastructure and without writing any code.

When your customer buys a VPN product on your WHMCS, this module places an order on
your account with **VpnHood** (the **VpnHood! Partner Hub**), pays for it from your
**prepaid credit balance** there, receives the access key, and delivers it to your
customer — automatically.

```
Your customer ─▶ Your WHMCS (this module) ─▶ VpnHood! Partner Hub
                                             (paid from your prepaid credit)
```

You never run any VPN infrastructure and never handle VpnHood's payment — you simply
keep your prepaid credit topped up with VpnHood.

Want to go further than reselling — your own branded apps and in-app purchases on
Google Play and the App Store? See the **[White-Label Guide](docs/WHITE-LABEL.md)**.

## What you need from VpnHood

VpnHood will give you:

1. **Hub URL** – the address of the VpnHood! Partner Hub.
2. **API Key** and **API Secret** – your partner credentials.
3. One or more **products** mapped to your account — you pick these from a dropdown when
   setting up your own products (no need to copy any reference by hand).
4. A **prepaid credit balance** on your VpnHood account.

## Installation

1. Download **[vpnhoodpartner.zip](https://github.com/vpnhood/VpnHood.WHMCS.Partner/releases/latest/download/vpnhoodpartner.zip)**
   — always the latest release.
2. Upload the zip to the **root of your WHMCS installation** and extract it there. It contains a
   single `modules/` folder (`servers/vpnhoodpartner/`, `addons/vpnhoodpartnerconfig/` and the
   update panel's `widgets/vpnhoodupdates.php`) that merges into your existing one. Your WHMCS
   needs PHP 8.0 or later.
3. **Delete the zip file** after extracting it.
4. In WHMCS Admin go to **System Settings → Addon Modules** and click **Activate** on
   **VpnHood Partner Connector Configuration**.

   ![The connector listed in System Settings → Addon Modules, with its Activate and Configure buttons](docs/images/01-addon-modules-row.png)

5. Click **Configure** and fill in:
   - **Hub URL**: already filled in with `https://account.vpnhood.com/`. Leave it as it is
     unless VpnHood gave you a different address.
   - **API Key**: your partner API Key.
   - **API Secret**: your partner API Secret.

   ![The connector's settings: Hub URL pre-filled, API Key and API Secret fields](docs/images/02-configure-settings.png)

   Leave **Skip TLS Verification** un-ticked — it is for development against a
   self-signed Hub and must never be enabled on a live store.

   **Clear Ticket IP Addresses** is off, as WHMCS has it: WHMCS keeps the IP address of a client
   who opens a support ticket and shows it on the ticket. Tick it to keep none; the IP addresses
   already on your tickets are cleared overnight.

   Under **Access Control**, tick the admin roles that may use the connector (at least
   **Full Administrator**), then **Save Changes**. Without it the connector's page never appears
   under **Addons**.

## Updating

Download the new zip and repeat steps 1–3. Extracting over the top replaces the module files and
leaves your settings, products and services untouched.

Then open **System Settings → Addon Modules** once, after every update. WHMCS records the new
version, and applies any upgrade the release needs, only when an admin opens that page. The
connector's scheduled work may depend on it: the daily update check, and trying a failed order
again.

**You will be told when an update exists.** The connector checks GitHub once a day and shows
the result in a **VpnHood! Modules** panel on your WHMCS admin home page and on the connector's
configuration page: the installed version of every VpnHood package, whether a newer release is
available (with a link to it), and a warning if a package was only partly extracted or if two
VpnHood packages on the install do not fit each other. It never installs anything by itself —
updating is always the steps above. The check needs outbound HTTPS to `api.github.com`; where
that is blocked the panel simply says the check failed.

## Product setup

### The quick way: sync the products VpnHood offers you

Go to **Addons → VpnHood Partner Connector Configuration**. The page lists every product
VpnHood mapped to your account and shows which ones already exist in your WHMCS. Pick a
product group, click **Create Missing Product(s)**, and each missing one is created for you —
already assigned to the connector module with the right **Upstream Product** selected and the
same billing cycles the upstream product offers.

![The connector addon page listing upstream products and whether each exists in your WHMCS](docs/images/03-addon-page.png)

The page also shows your **credit balance** with VpnHood and an **Installed VpnHood packages**
table, with **Check now** to look for a newer release at once.

New products are created **hidden** and priced **0.00**, because only you decide your retail
price. For each one:

1. Set your price on the **Pricing** tab.
2. Un-tick **Hidden** on the **Details** tab so customers can order it.

The sync only ever **adds**. Products you already have are never modified, re-priced, or
removed, so it is safe to re-run whenever VpnHood offers you something new.

### Brands: whose apps a product's codes work in

A premium code works only in the apps of its brand. Your provider grants your reseller account
the brands you can sell, including the provider's default brand when granted. The same brand
can be granted to several resellers. Choose a **Brand** on each product's **Module Settings** tab.
Existing products with a blank setting continue to use the provider's default when your account
is eligible for it.

On the sync page, the **Brand** buttons choose which brand's products the page lists and
creates. The same upstream product can exist once for each granted brand. New products created
for a named brand include the brand in their name. Sync leaves existing products as configured.

### Or create a product by hand

1. Go to **System Settings → Products/Services** and create a product at *your* price.
2. **Module Settings** tab:
   - **Module Name**: `VpnHood! Partner Connector` (`vpnhoodpartner`).
   - **Upstream Product**: pick from the dropdown — it lists exactly the products VpnHood
     mapped to your account (each label shows its available billing cycles).
   - **Brand**: a brand your reseller account can sell. For in-app purchases, choose the named
     brand that matches the app's **Brand ID** (see *Brands* above).
   - Choose **Automatically setup the product as soon as the first payment is received**, as
     the sync does. Otherwise a paid order waits for you to accept it by hand, or credit is
     spent on orders nobody has paid for.
3. Set your own pricing on the **Pricing** tab, matching the upstream product's cycle(s).
   If you enable a billing cycle the upstream product does not offer, the Module Settings
   tab shows a warning, and an order on that cycle fails when it is set up, after your
   customer has paid.

![A product's Module Settings tab: Module Name, the Upstream Product dropdown, and the compatibility check](docs/images/04-product-module-settings.png)

The green notice under **Upstream Product** is the compatibility check. It confirms your
product's Payment Type and billing cycles match the upstream product, and turns into a
warning when they do not — so you find out here rather than when a customer's order fails.

## How it works

| Event in your WHMCS | What the connector does upstream |
|---------------------|----------------------------------|
| Order placed / activated | `order` → provisions a key, returns the premium code |
| Renewal | `renew` → keeps the upstream key's expiry in sync |
| Suspend | `suspend` → suspends the upstream key |
| Unsuspend | `unsuspend` → reactivates the upstream key |
| Terminate / Cancel | `terminate` → expires the upstream key (no credit is returned) |
| **Refund** (admin button) | `refund` → expires the upstream key and returns its price to your VpnHood credit, inside the refund window |

The delivered premium code is shown to your customer in their **client area** for the
service. Each key also carries VpnHood's own **order id** (`upstreamOrderId`, the handle
every lifecycle call sends) and **key id** (`accessTokenId`); both are shown on the
service's admin page under **Module Settings**. Those are the ids VpnHood recognises —
your own service and order ids mean nothing to them. VpnHood's side shows your service id
as **your reference** next to its order id, so either side can find the other.

### An order VpnHood did not answer is tried again by itself

If your WHMCS cannot reach VpnHood when a customer pays, or the answer gets lost, the service
stays **Pending** and the connector tries again each time your WHMCS cron runs (every 5 minutes on
most installs), for **72 hours**. As soon as VpnHood answers, the service becomes Active and your
customer gets the product's welcome email. You are charged once, however many tries it takes. The
error in **Utilities → Module Queue** says until when it goes on.

It stops earlier when VpnHood refuses the order (for example, your credit is too low), when you
cancel the order, or when its invoice is refunded or cancelled. After 72 hours it is yours again:
press **Create**, or refund your customer.

### Pressing Create again is safe

Every service sends VpnHood the same one-time purchase key each time it is created. If a
Create fails with a timeout or a gateway error while VpnHood still completed the order, press
**Create** again: you get the same key back and are charged once. The error message says so
("pressing Create again returns it without charging twice"). Two Creates of one service at the
same moment also end in one purchase.

The message tells you when *not* to press Create:

- **"VpnHood support is finishing order #N"** — the order is paid but VpnHood must finish it.
  A repeat is refused until then; afterwards, Create returns the finished key.
- **"Do not press Create again — check your VpnHood account first"** — shown only if the Hub
  you are connected to does not support safe retries (an older Hub). A repeat there buys a
  second key.

After you **Terminate** a service, its purchase key is retired: creating it again buys a new
key, as it should.

### Refunds and switching a key off

To undo a sale, open the service and press **Refund**. Inside VpnHood's refund window (7 days
after VpnHood was paid for that key, unless VpnHood has set another), the key ends at once, what it cost you returns to your VpnHood credit, and the service is marked Terminated. It
works on a suspended or already terminated service too, and pressing it twice returns the
credit once. It refunds VpnHood's side only: refund your own customer in your WHMCS as usual.

- Only a key's **first purchase** can be refunded. A renewed key, or one that already has a
  renewal invoice, cannot; Refund says so and changes nothing.
- **After the window** Refund says so and changes nothing. **Terminate** still ends the key,
  but its credit is not returned.
- **Suspend** switches a key off and **Unsuspend** turns it back on, for example while a
  chargeback is open. Once a key is terminated or refunded it stays ended: suspend, unsuspend
  and renew are refused.
- You need no management code (mcode.vpnhood.com) for these keys: Suspend, Terminate and Refund
  act on them directly, at any time.

### After updating from an older connector

A service whose Create failed under an older connector may already have a VpnHood order. The
first Create after the update then stops and asks you to decide instead of buying again. Open
the service's **Module Settings**: the **VpnHood reconcile** panel lists VpnHood's orders under
this service's reference. Either type the right one into **Link to VpnHood order #**, or tick
**Order a new key instead**; click **Save Changes**, then press **Create**. Linking returns
that order's key without a charge; ordering a new key buys one.

## Troubleshooting

- **"Connection to VpnHood Partner Hub failed"** – your server could not open a connection to
  VpnHood. A short network fault passes by itself: the connector tries again for 72 hours. If it
  keeps failing, check the **Hub URL** in the addon configuration and that your server reaches it
  over HTTPS. "Resolving timed out" in the message points to your server's DNS, "Connection timed
  out" to its network.
- **"Invalid API credentials" / "suspended"** – verify your API Key/Secret and that your
  partner account is active with VpnHood.
- **"Insufficient credit"** – top up your prepaid balance with VpnHood. Nothing was charged;
  press Create again afterwards. If it says **"to renew"**, press **Renew** instead: Create
  would only return the existing key, and the key would still end with its current term.
- **"Order not found for this partner"** – the id sent as `upstreamOrderId` was not VpnHood's
  order id. Use the **VpnHood order id** shown on the service's admin page: never your own
  WHMCS service or order id, and never the number in a client-area URL — those are different
  sequences, and the same number is live upstream for another customer. When in doubt quote
  the **VpnHood key id** instead; it cannot collide.
- **"does not offer refunds yet"** – the VpnHood Partner Hub you are connected to predates
  refunds; nothing was changed. Ask VpnHood support to refund the order.
- **"The refund window of order #N closed"** / **"Only a key's first purchase is refundable"**
  – nothing was changed; Terminate the service to end the key (no credit is returned), or
  contact VpnHood support.
- **"an ended key cannot be suspended / unsuspended / renewed"** – the key was terminated or
  refunded upstream; sell a new key instead.
- A failed action is recorded in WHMCS's **Activity Log**, and an automatic one also in
  **Utilities → Module Queue**. The **Module Log** (search `vpnhoodpartner`) has each call's
  full details, but only while module debug logging is on.

## License

LGPL-2.1 — see [LICENSE](LICENSE).
