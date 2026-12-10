# Setup

Extended Service Rates prices Fleet-Ops orders from profiles. This release
contains the profile checks, the rating engine, the tables that store
profiles, customers, rate lists, dated changes and manual charges, and the
console's **Extended Service Rates** page: profiles and their versions, the profile editor, subtotal fees
and their dated changes, each customer's overrides (read-only) and rate lists
(rows can be edited, imported and exported), and a quote preview. It also has
console endpoints for an order's manual charges. The order form fields and the
order details panel come in a later release.

The package lives in
[unchartedWaters/fleetbase-extended-service-rates](https://github.com/unchartedWaters/fleetbase-extended-service-rates),
checked out on its own, not inside the Fleetbase repository.

| | Name |
| --- | --- |
| Composer | `unchartedwaters/extended-service-rates-api` |
| npm / Ember engine | `@unchartedwaters/extended-service-rates-engine` |
| PHP namespace | `Fleetbase\ExtendedServiceRates` |
| Translation keys | `extended-service-rates.*` |

## Requirements

- **Fleetbase 0.9.4 or later**, with Fleet-Ops (`@fleetbase/fleetops-engine`
  `>=0.7.4`). PHP `^8.2` with `fleetbase/core-api` `^2.0`. Earlier releases are
  not supported: before 0.9.4 the registry cannot check the Fleet-Ops it needs.
- `brick/math` `^0.12`, for exact arithmetic.
- Node `>= 22` for the Ember engine.
- A current timezone database on production servers, and a current PHP.
  Peak hours fees and the day a dated change starts are judged in a
  timezone such as `America/Edmonton`. If the server's tzdata is out of
  date when daylight saving rules change, those times are an hour off.
  PHP uses its own copy of the database unless it was built to read the
  system's (as Debian and Ubuntu packages are) or has the `timezonedb`
  extension, so update whichever one it reads. `php -r 'echo
  timezone_version_get();'` prints the version in use.

## Install

Fleetbase 0.9 installs an extension from the Extensions registry without
rebuilding the console. The installer adds the Composer package to the
extensions project (`api/extensions`, separate from core's `api/composer.json`),
downloads the extension's prebuilt engine release, refreshes the API caches and
reloads Octane in Docker. The console reads the installed engines at boot and
mounts them. The instance must be registered with the registry (Admin →
Registry Service) and run a worker on the `installer` queue, which Fleetbase's
Docker setup does.

Open Extensions in the console, find Extended Service Rates and choose Install,
or from the Fleetbase directory run the Fleetbase CLI 2:

```bash
flb install @unchartedwaters/extended-service-rates-engine
```

Pass `--path` with the Fleetbase directory, or `--docker`, when you are not in
it. A console refuses a prebuilt engine that needs a module it does not define,
or that was built against another ember-ui or ember-core minor than its own; the
installer then reports why. The registry offers a release only to a console in
the `compat` range of `extension.json`. Reload the console to load the engine.

When the packages are added another way, such as a Composer path repository
(into `api/extensions`) and a linked npm package, the console loads the engine
only if its `fleetbase.config.json` lists
`@unchartedwaters/extended-service-rates-engine` in `EXTENSIONS`, a
comma-separated list of package names, and is built with it. Such a console
mounts the engine itself and ignores a registry release of the same engine.
Rating then appears in the console header, or under its "⋯"
menu when the header is full.

Then, in the Fleetbase API, run the migrations and create the extension's
permissions:

```bash
php artisan migrate --force
php artisan fleetbase:create-permissions
```

`fleetbase:create-permissions` reads `server/src/Auth/Schemas/ExtendedServiceRates.php`
and makes these permissions, which an administrator gives to roles or users
in the console's IAM settings:

| Permission | Allows |
| --- | --- |
| `extended-service-rates see extension` | the Extended Service Rates item in the console header, the profile editor's field list, the holiday calendars (bundled data, no customer's) and the order form's options |
| `extended-service-rates manage rating-profile` | reading and saving profiles, their versions and dated changes; reading customers, their overrides and rate lists, and exporting rows; previewing quotes; reading and saving the rating settings (default profile, **Price orders automatically**); retrying an order's rating |
| `extended-service-rates manage rate-list` | reading profiles, customers' overrides and rate lists; putting a customer on a profile with its overrides; saving, importing and exporting rate list rows; previewing quotes |
| `extended-service-rates manage manual-charge` | adding and removing an order's manual charges, and listing them; it also counts as `see extension` |

Fleet-Ops' own `fleet-ops create service-rate`, `fleet-ops update service-rate`,
`fleet-ops delete service-rate` and `fleet-ops * service-rate` (the last is what its
`ServiceRateManager` policy grants) count as every permission above except
`manage manual-charge`, so whoever may change Service Rates may call every
Extended Service Rates endpoint but that one. Viewing Service Rates alone does not.

The two menu entries check permissions in the console, not on the server. The
console header item shows only to users who hold `extended-service-rates see extension`
(or `extended-service-rates *`), so a user who holds only a `manage` permission, or only
a Service Rates permission, does not see it. The Fleet-Ops Operations sidebar item shows
to users who hold `fleet-ops update service-rate` or `fleet-ops * service-rate`; a user
with only `create` or `delete` can call the endpoints but sees no sidebar item.

Any of the three `manage` permissions also counts as `see extension`, but
`manage manual-charge` alone opens nothing that reads customers: the quote
preview needs `manage rating-profile` or `manage rate-list`. Those two can
list an order's manual charges, as they already read every customer's prices,
but only `manage manual-charge` adds or removes one. `see extension` alone
opens none.

It also makes two policies: `ExtendedServiceRatesManager`, with all of them, and
`ExtendedServiceRatesRateLists`, with the Extended Service Rates page and rate lists.
Administrators have every permission. Drivers, customers and contacts are
refused on every Extended Service Rates endpoint, whatever they hold.

## Rating orders automatically

Open the **Extended Service Rates** page, pick the default profile and tick
**Price orders automatically**. There is one company-wide default profile; a
customer set up with its own profile is an exception and is priced from that
one. Then:

- An order made without a quote is priced from the profile after it is
  created, and the order gets a purchase of the Extended price.
- The order form shows the Extended price in its quote list.
- A quote picked explicitly from a built-in Service Rate always wins: the
  order is not priced again.
- A rating failure never blocks an order. The order's rating status, and
  the reason when it failed, are recorded on the order.

### An order whose quote was bought first

An order whose quote was purchased before it became ready is left alone: the
rating status is `skipped` with the reason `already-purchased`, and no
Extended price is added or bought. This includes a quote picked from a
built-in Service Rate. The Extended Service Rates entry shows in the order
form's quote list only when the company has a default profile and **Price
orders automatically** is ticked; pick that entry to buy the Extended price
before the order is ready.

## Requirements and known limits

- A queue worker must run for order-time rating: the listener is queued, so
  with no worker orders are created but stay unpriced.
- When Ledger is installed, its invoices are enriched with billing codes (each
  invoice item carries `meta.billing_code`).
- Buying again after the invoice was sent or paid is not handled; it needs a
  change in Fleet-Ops and Ledger (an upstream ask).
- The QuickBooks plugin may read the invoice items' meta for the product
  mapping; this has not been verified.

## Loading customers, overrides and rate lists

The Extended Service Rates page shows customers and their overrides, and edits, imports and
exports the rows of their rate lists, and the Customers tab puts a customer on a profile
(including the default one), but it does not set overrides. A loader does, through the console endpoints, signed in
as a user with `extended-service-rates manage rate-list` (and, for the profile,
`manage rating-profile`). Sign in at `POST /int/v1/auth/login` for a bearer
token, then:

| Request | Body | Does |
| --- | --- | --- |
| `POST /extended-service-rates/int/v1/admin/profiles` | `key`, `name`, `definition` | saves a profile; the key is 1 to 64 lowercase letters, digits, `_` or `-`, starting with a letter or digit, and the name 1 to 255 characters |
| `PUT /extended-service-rates/int/v1/admin/profiles/{key}` | `definition`, `built_on` (required: the version number the definition was built on), optional `accept_stale` | saves a new version; a definition equal to the current one saves nothing and returns the current version |
| `PUT /extended-service-rates/int/v1/admin/profiles/{key}/name` | `name` | renames the profile (1 to 255 characters); its key never changes and no version is saved |
| `PUT /extended-service-rates/int/v1/admin/profiles/{key}/archived` | `archived` (boolean) | archives the profile, or restores it with `false`: it leaves the pickers, can't be the default or a customer's profile, and keeps every version; refused for the default profile and for a profile with customers; restoring (`false`) is for an administrator or a user with `extended-service-rates *`, and `GET admin/profiles` lists deleted profiles (`archived`: true) only for them |
| `PUT /extended-service-rates/int/v1/admin/customers/{customer}` | `profile`, optional `overrides`, optional `accept_large_change` | puts a Fleet-Ops customer (the contact's uuid) on the profile with those overrides; leave `overrides` out to keep the stored ones, send `{}` to clear them; refuses a money or percent override ten times away from the global value unless `accept_large_change` is true |
| `POST /extended-service-rates/int/v1/admin/rate-lists/{uuid}/import` | `rate_list`, `table`, `filename`, `content` (the file's bytes, base64), `replace`, optional `token` | saves a rate structure's rows on the customer's rate list, creating the rate list; `{uuid}` is the `uuid` the customer request returned; with `replace` and a `token` (the table's value in the rate list's `tokens`) it is refused with 409 `rows-changed` if the rows changed since, and without one it replaces unchecked |

Every request is idempotent: saving the same customer, rate list or rows again
changes nothing. A rate list exists only once it has a row, so a rate list
with no rows can't be loaded. Fleetbase may throttle the console API (HTTP 429):
wait and retry. A worked loader is `courierstars-fleetbase load` in
[watersAbove/courierstars](https://github.com/watersAbove/courierstars).

### Console endpoints

`GET /extended-service-rates/int/v1/admin/rate-lists?profile={key}&page={n}` lists a
profile's customers, 50 to a page, from page 1, with `total` the number of
customers that match. A `page` past the last gives the last. It takes three
optional query parameters:

| Parameter | Does |
| --- | --- |
| `q` | keeps customers whose name contains the text, in any letter case |
| `stale` | `1` keeps only customers with problems; any other value keeps all |
| `sort` | `name` (the default) or `-name` for the reverse |

`GET /extended-service-rates/int/v1/admin/contacts?profile={key}&q={text}` finds up to 20
Fleet-Ops customers whose name contains the text, for putting one on that profile. Each has its
`uuid` (the contact's, as `PUT admin/customers/{customer}` takes), `name`, `where` (`here`, `default` or
`other`) and `profile` (the key of the profile it is on).

`GET /extended-service-rates/int/v1/admin/samples` lists the sample profiles the new-profile page can start
from: each has a `key`, `name`, `description` and a complete `definition`.

All console routes are under `/extended-service-rates/int/v1`, behind the console
session. Installation administrators and users with `extended-service-rates *` pass
every row below; drivers, customers and contacts are refused everywhere. Either
means `manage rating-profile` or `manage rate-list`.

| Route | Permission |
| --- | --- |
| `GET admin/form`, `GET admin/holiday-calendars[/{country}]` | `see extension` |
| `GET admin/order-form-options` | `see extension` |
| `POST admin/order-form/service-prices` | `see extension` |
| `GET admin/profiles[/{key}]`, `GET admin/rate-lists[/{uuid}]`, `GET admin/rate-lists/{uuid}/export`, `POST admin/preview` | either |
| `GET admin/orders/{order}/manual-charges`, `GET admin/orders/{order}/rating` | either, or `manage manual-charge` |
| `POST admin/profiles`, `PUT admin/profiles/{key}`, `PUT admin/profiles/{key}/name`, `PUT admin/profiles/{key}/archived`, `GET admin/samples`, `GET` and `POST admin/dated-changes`, `DELETE admin/dated-changes/{uuid}`, `GET` and `PUT admin/settings`, `POST admin/orders/{order}/rating` (retry) | `manage rating-profile` |
| `GET admin/contacts`, `PUT admin/customers/{customer}`, `PUT admin/rate-lists/{uuid}/rows`, `POST admin/rate-lists/{uuid}/import` | `manage rate-list` |
| `POST admin/orders/{order}/manual-charges`, `DELETE admin/manual-charges/{uuid}` | `manage manual-charge` |

`GET admin/orders/{order}/manual-charges` lists the order's manual charges,
removed ones too, newest first, each with its `state` (`active` or `removed`),
amount in minor units, line name, note, who added and removed it, and the
`profile_version_uuid` it was priced from. `POST` adds one and answers 201 with
it: the body is `charge_key`, plus `quantity` for a charge with a quantity or
`amount` (a whole number of minor units) for a charge whose amount is entered,
and optionally `timezone` (an IANA name, such as the pickup place's, which the
caller looks up), `line_name` (up to 191 characters, instead of the profile's
name) and `note` (up to 255). The amount is worked out as the engine prices a
manual charge, from the current version of the order's customer's profile, the
customer's overrides and the dated changes in effect on the rating date, and
is stored with the charge. The rating date is the order's pickup time
(`scheduled_at`, else `created_at`) on the clock of the `timezone` sent, or of the
profile's `scheduling_timezone` when none is sent. The
customer is the order's `customer_uuid` when its `customer_type` is a Fleet-Ops
contact. An order placed by a vendor, or by a customer not set up for rating,
takes no charge (422 `order-not-priced`), and an order takes at most 20 charges that are not removed. A `DELETE` removes a charge,
once; it stays in the list. A charge is never edited.

A charge counts in the order's price only when it is on the order when the order is priced, which
is never so for an order already priced: a priced order is bought at once and has its invoice. A
charge added to such an order goes onto its Ledger invoice as a line of its own, on the order's
newest invoice while that is open (`draft`, `sent`, `viewed`, `overdue`), or on a new invoice when
it is `paid`, `void`, `cancelled` or `refunded`, so a settled invoice never changes. The line
carries no tax, and the charge
isn't added to the order's price, so a percentage fee never counts it. The charge keeps the
invoice's uuid (`invoice_uuid`), and a charge on an invoice can't be removed here (422
`charge-billed`): correct the invoice in Ledger. An order with no invoice, or no Ledger, keeps the
charge unbilled, and it is billed in the price if the order is priced later.

Each save of a profile makes a new version, numbered from 1, and a saved version
is never changed. A save that names a `built_on` older than the current version
is refused with `version-outdated`. Every record belongs to one company: a
record that points at another company's record, or at one that does not exist,
is refused, and another company's record reads as not found.

A write that collides with another made at the same moment answers 409
`{"refused": "conflict"}`; a failure the server did not expect answers 500
`{"refused": "error"}`, with the detail in the server log only.

## Invoices and tax

Prices from the engine are before tax, unless the profile has tax lines of
its own. The engine adds none by itself; a profile adds one for each tax, such
as GST and a state tax, as percentage subtotal fees (see Taxes in the
[profile format](profile-format.md)). Fleetbase Ledger writes each quote line,
tax lines too, with a tax rate of 0, so a Ledger invoice for a priced order
starts with a total without any other tax.

If QuickBooks works out the tax and the profile has tax lines too, check in
QuickBooks that the products for the tax lines are not taxable, or the tax may
be charged on the tax.

Tax is worked out in QuickBooks. When invoices sync both ways, QuickBooks is
Primary and QuickBooks works out the tax (the QuickBooks plugin's default
invoice settings), the QuickBooks sync that sends the invoice copies the tax
QuickBooks charges, each line's tax, the new total and the QuickBooks invoice
number onto the Ledger invoice. A draft invoice is sent once it leaves draft.
Whether QuickBooks charges tax on a line depends on the tax codes of the
line's QuickBooks product and customer; see the plugin's setup guide. An
invoice the plugin cannot send, for example outside the US when a line has no
tax code, keeps the total without that tax.

So check that a Ledger invoice shows tax before sending a customer its public
invoice link, and check again after editing it in Ledger, until the next sync
has run. Don't set up a payment gateway in Ledger, or a customer could pay the
total without that tax before the sync.

With invoices sent To QuickBooks only, no tax is copied back, and the Ledger
total stays without that tax. If the plugin is set so that Fleetbase works out the
tax, it sends Ledger's tax of 0, so the invoice gets no tax or fails to sync.

## Publishing

`.github/workflows/deploy.yml` publishes the engine to npm and the package to
the Fleetbase Extensions registry with `flb publish --prebuilt` (Fleetbase CLI
2) when a `v*` tag is pushed. It builds the console of Fleetbase
`v0.9.4` with the engine in it, then uploads the engine tarball, the
Composer api archive and the prebuilt engine release that a 0.9 console mounts
at boot. A release is mounted only by a console with the same ember-ui and
ember-core minor it was built against, so a new Fleetbase minor needs a new
release. It publishes only when the tagged commit is on `fleetbase-0.9` and the
PHP and Ember test workflows it calls (`server.yml`, `ember.yml`) pass.

The registry publish uses trusted publishing, so it needs no stored token: in
the registry's Studio, open the listing's Access tab and add a trusted
publisher for this repository with workflow `deploy.yml`, environment `release`
and refs `refs/tags/v*`. The listing must exist first (run `flb login` and
`flb publish` once by hand). The workflows need these repository secrets:

| Secret | Used by |
| --- | --- |
| `NPM_AUTH_TOKEN` | `deploy.yml`, to publish the engine to npm |
| `CODACY_PROJECT_TOKEN` | `codacy.yml`, to upload Codacy results |

`package.json`, `composer.json` and `extension.json` must have the same
version; `.github/workflows/check_versions.py` checks this in CI.

`.github/dependabot.yml` has Dependabot check the Composer, npm and GitHub
Actions dependencies each week and open a pull request for each update.

## Tests

PHP 8.2 is the supported version. It matches Fleetbase and is the version CI
runs (`.github/workflows/server.yml`).

```bash
composer install
composer test
```

`composer test` runs php-cs-fixer, PHPStan and Pest. `composer test:unit`
runs Pest alone. Ember tests need Chrome:

```bash
pnpm install --frozen-lockfile
pnpm test:ember
```

### New Fleetbase releases

`.github/workflows/fleetbase-compat.yml` builds a full Fleetbase release with
the extension installed and checks that the extension works on it. Every six
hours it looks up the latest `fleetbase/fleetbase` release and builds it only
when it is new: published in the last 14 days and not tested by any run yet,
once its `fleetbase/fleetbase-api` image is on Docker Hub. Otherwise the run
stops after the lookup (`decide.sh`, tested by `test_decide.sh`). It also
builds the latest release when this package is released (a `v*` tag), and by
hand from the Actions tab (**Run workflow**, with an optional Fleetbase tag
such as `v0.8.3`). A failed release is not retried by the schedule; run it
again by hand after a fix. The API image is pinned to the digest Docker Hub
reports for the release when the run looks it up, and only one run goes at a
time.

It installs the extension from its npm tarball, as the registry would: with
Composer into the release's API image, and with pnpm into the release's
console source, built for production. It then runs the release's own
`docker-compose.yml` and `api/deploy.sh` and checks:

- every migration in `server/migrations` ran, every route is registered,
  and the permissions and policies above exist (`check_install.sh`);
- an administrator can save the example profile, an incomplete profile is
  refused, and a quote preview matches the worked example
  (`api_smoke.py`);
- in Chromium, the Extended Service Rates page lists and opens the profile, and the quote
  preview form prices the same quote (`console_smoke.mjs`);
- with that profile as the default, an order created without a quote is
  priced by the queue: it has a purchase rate whose quote has
  `meta.extended_service_rates` and items adding up to the amount, and, with
  Ledger, an invoice whose items have `meta.billing_code` (`api_smoke.py`).

The scripts are in `.github/fleetbase-compat/`. Screenshots and logs are
kept as the run's `fleetbase-<version>-results` artifact for 90 days; a run
with that artifact counts as the release having been tested.
GitHub turns scheduled workflows off after 60 days without commits; turn it
back on from the Actions tab.
