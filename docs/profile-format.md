# Profile format

A profile describes everything an organization charges for: its
products, the kinds of shipment it offers, the fees it adds and the charges
staff can add by hand. Its values are the global defaults for every customer
of the organization. A customer can override some of those values, and its
rate lists hold its own prices.

The extension uses Fleet-Ops' own pricing words: service rate, tiers, per
meter, fixed rate, base fee, entity and entity type, parcel fee, peak hours
fee, additional fee and subtotal fee. A profile names no business's products:
every product, rate method and fee is configuration.

This document is the reference for the profile's JSON. The engine that prices
an order from it is described in [Rating engine](rating-engine.md), and a
complete profile is in
[`server/tests/Fixtures/example-profile.json`](../server/tests/Fixtures/example-profile.json).

## How an order is priced

The price of an order is a list of invoice lines, made in this order:

1. The service fee, from the order's rate method, and a line for each entity
   type with its own price.
2. Manual charges added to the order.
3. Fees, in the order the profile lists them.
4. Subtotal fees, in the order the profile lists them.

Each rule sees only the lines made before it. So a fee can depend on the
service fee and on manual charges, a subtotal fee can depend on fees and on
earlier subtotal fees, and nothing depends on a later rule. Every line is billed
as one of the profile's products.

## Conventions

| Kind of value | Written as | Example |
| --- | --- | --- |
| Money | integer minor units of the profile's currency | `2700` is $27.00, ¥2,700 or 2.700 KWD |
| Percent | integer basis points | `1250` is 12.5% |
| Number | JSON number or decimal string | `0.25`, `"0.25"` |
| Integer | JSON integer | `5` |
| Date | `YYYY-MM-DD` | `"2027-04-01"` |
| Time of day | `HH:MM`, 24-hour | `"21:00"` |
| Key | lowercase letters, digits, `_` and `-` | `"parcel_fee"` |
| Product code | letters, digits, `_`, `-` and `.` | `"PARCEL"` |

- Money and percents are never negative.
- A currency's minor unit is its ISO 4217 one: cents for USD and CAD, whole
  yen for JPY (no decimals), and thousandths for KWD, BHD and the other
  three-decimal currencies. Fleetbase's server (moneyphp) reads amounts the
  same way. Fleetbase's own `format-currency` console helper doesn't for some
  codes: it divides BHD, IQD, JOD, KWD, LYD, OMR and TND by 100, not 1,000;
  shows CDF, HUF, LAK, LBP, MNT and MUR undivided, not divided by 100; and
  divides DJF, KMF, PYG, RWF, UGX and XOF by 100 although they have no
  decimals. Check how Fleetbase shows those before billing in them.
- The money limits below are in minor units, so they are much lower in some
  currencies: 100,000,000 is $1,000,000 or ¥100,000,000, but only about
  Rp 1,000,000 in IDR or ₫100,000,000 in VND.
- A number has up to 7 digits before the point and 6 after it, with no
  exponent: `1e3` is refused.
- Keys and product codes are 1 to 64 characters and start with a letter or
  digit. Names and other text are 1 to 255 characters.
- Every object is strict: a field that this document does not list for it is
  refused, so a misspelt field never goes unnoticed.
- Fields marked *optional* below may be left out, and take the default shown.
- Each rule (rate method, fee, subtotal fee, manual charge) has a key that is
  unique in its section of the profile. Overrides and dated changes name a
  value by that key, so they stay with their rule across profile versions.

Arithmetic is exact. Unit conversions, distances, percentages and fractional
quantities are worked out as exact fractions, and compared exactly with
thresholds. Each line's amount is then rounded half up to the minor unit. Units in a
line name are shown with up to 3 decimals, for example `Parcel fee (1.751 kg)`.

## Top level

```json
{
  "currency": "CAD",
  "scheduling_timezone": "America/Edmonton",
  "distance_unit": "km",
  "products": [],
  "attributes": [],
  "entity_types": [],
  "default_entity_type": "standard",
  "rate_structures": [],
  "rating_methods": [],
  "fees": [],
  "subtotal_fees": [],
  "manual_charges": [],
  "holiday_lists": {}
}
```

| Field | Meaning |
| --- | --- |
| `currency` | ISO 4217 code, three capital letters |
| `scheduling_timezone` | IANA name; see below |
| `distance_unit` | `km` or `mi`, for per-meter rate methods |
| `products` | at least one product |
| `attributes` | optional, default `[]` |
| `entity_types` | at least one entity type |
| `default_entity_type` | key of the type for entities with none |
| `rate_structures` | optional, default `[]` |
| `rating_methods` | at least one rate method |
| `fees` | optional, default `[]` |
| `subtotal_fees` | optional, default `[]` |
| `manual_charges` | optional, default `[]` |
| `holiday_lists` | optional, default `{}` |

`scheduling_timezone` only decides which day is "tomorrow" when a dated
change is scheduled. It doesn't time orders: each order is timed in the
timezone of its pickup place's location, which the caller looks up and passes
to the engine. Peak hours and rule dates follow that timezone too.

## Products

```json
{ "code": "PARCEL", "name": "Parcel fee" }
```

Every invoice line carries one product, and the line's billing code is that
product's code, unless a rate method takes it from the rate list row (see [Billing codes from the price
list row](#billing-codes-from-the-rate-list-row)).
Codes are unique. Each rate method, each entity type with its own price,
each fee, subtotal fee and manual charge names its product. Several rules may
share a product.

## Attributes

```json
{
  "key": "signature",
  "name": "Signature on delivery",
  "scope": "order",
  "type": "boolean",
  "required": false
}
```

| Field | Meaning |
| --- | --- |
| `key`, `name` | unique key, and the label shown in forms |
| `scope` | `order` (one value per order) or `entity` (one per entity) |
| `type` | `boolean`, `choice` or `number` |
| `choices` | `choice` only: 1 to 50 `{ "key", "name" }` |
| `unit` | `number` only, optional: the unit shown, for example `h` |
| `maximum` | `number` only, optional, default 1,000,000 |
| `service` | `boolean` only, optional, default `false`: `true` offers the attribute as a service, a checkbox the dispatcher ticks on the order form under "Services". Order attributes only. Its price is still a fee by attribute |
| `required` | optional, default `false`: `true` needs a value on every order |
| `required_for` | optional, default `[]`: rate method keys that need a value |

A required attribute must have a value on every order (or every entity) when
`required` is `true`, or on every order using one of the rate methods in
`required_for`. Set one or the other, not both.
Rating stops with a message when one is missing. A missing boolean that is not
required counts as `false`; a missing choice or number matches nothing. A value
of the wrong kind, an unknown choice, a negative number or one above `maximum`
stops rating.

## Entity types

```json
{ "key": "standard", "name": "Standard" }
```

```json
{
  "key": "oversize",
  "name": "Oversize",
  "own_price": { "column": "oversize_price", "product": "OVERSIZE" }
}
```

An entity is one package in the order's payload. Its type decides how the
service fee prices it.

| Field | Value |
| --- | --- |
| `key` | key |
| `name` | text; names the type's own line when it has `own_price` |
| `own_price` | optional, default `null`; `{ "column": key, "product": code }` |

- Without `own_price`, the entity counts in the rate method's tiers and is
  billed under the rate method's product.
- With `own_price`, on a rate method priced in tiers, the entity is not
  counted in the tiers. It is billed on its own line, at the rate list row's
  value in `column`, under `product`. On a per-meter or fixed-rate service
  rate, `own_price` is not used: the entity is billed under the rate method's
  product.

When any entity type has `own_price`, every rate method priced in tiers must
have a rate structure, and each `own_price.column` must be a money column of that
table. `default_entity_type`
is used for entities that have no type. An entity with a type the profile does
not know stops rating.

Each entity is billed under one product: its *billing product*. Fees that count
entities count those whose billing product is in their `applies_to`, and only
when the order has a line of more than $0 for that product.

## Rate structures

A rate structure is the layout of a customer's rate list rows: typed columns and
the columns that form a row's key.

```json
{
  "key": "routes",
  "columns": [
    { "key": "code", "type": "text", "required": true },
    { "key": "included", "type": "integer", "required": true },
    { "key": "first", "type": "money", "required": true },
    { "key": "extra", "type": "money", "required": false }
  ],
  "row_key": ["code"]
}
```

Column types are `text`, `money`, `integer` and `number`; `required` is
optional, default `false`. A column may also have a `name`, optional, default
`null`: the label shown for it, for example `"First package"`; messages use it
in place of the key. `row_key` lists 1 to 5 columns that are required. A
row must have every required column, and every value must match its column's
type. A blank value in a column that is not required is a missing amount:
rating stops when a rule needs it, with a message naming the customer, rate list,
row and rule.

### Editing rows

A customer's rows are edited in the console, on the customer's screen: each rate list has a grid
for each rate structure, with the table's columns in order. Type in a cell or paste a block copied from
Excel; money is typed in the profile's currency (`12.50`, or `500` in yen), not in minor units.
Saving replaces the table's rows on that rate list with the grid's, using the same checks as any other
save, so one bad row refuses the save and names its row. A save from a grid that another person
has changed since it was opened is refused rather than deleting their rows.

A grid can also take a CSV (comma-separated, UTF-8) or Excel `.xlsx` file of at most 2 MB and
2,000 rows. An `.xlsx` is also refused when its archive has more than 200 entries
or unpacks to more than 20,000,000 bytes. The first row names the columns by key or `name`. A cell that is a formula or a date
is refused, money must be written without a symbol or grouping and with no more decimals than the
currency has, and a file with a problem is refused whole. A file adds and updates rows by their
key, or replaces the table's rows when asked, but never replaces them with nothing. A file with a
non-blank row after line 2,002 is refused, however many blank lines come first. A file that replaces
may send the token of the rows it was based on (the rate list's `tokens`, as a grid save does); if
the rows have changed since, it is refused (`rows-changed`, HTTP 409), and without a token it
replaces as before. The saved rows
can be downloaded as CSV or XLSX and uploaded again unchanged; text that a spreadsheet could run as
a formula is quoted in a CSV and written as plain text in an XLSX.

Saving and uploading need the `manage rate-list` permission; downloading needs it or
`manage rating-profile`.

## Rate methods

Every order has one rate method. It decides the service fee.

```json
{
  "key": "route",
  "name": "Route delivery",
  "product": "ROUTE",
  "rate_structure": "routes",
  "line_name": { "column": "code" },
  "billing_code_column": null,
  "method": "tiers",
  "tiers": [
    { "up_to": { "column": "included" }, "price": { "column": "first" } },
    { "up_to": null, "price": { "column": "extra" } }
  ],
  "minimum": null,
  "enabled": true
}
```

| Field | Meaning |
| --- | --- |
| `key`, `product` | as for every rule |
| `name` | label in the order form's rate method picker and in messages |
| `rate_structure` | optional, default `null`: table whose row the order picks |
| `line_name` | `{ "text": name }`, `{ "column": key }` of a text column, or both |
| `billing_code_column` | optional, default `null`: a text column; see below |
| `method` | `tiers`, `per_meter` or `fixed_rate` |
| `minimum` | optional, default `null`: money, the lowest service fee |
| `enabled` | optional, default `true`; `false` refuses orders using it |

A rate method with a `rate_structure` needs a row from one of the customer's price
lists; one without needs none. A `{ "column": ... }` reference needs a
`rate_structure` that has that column. Only the field for the `method` is allowed:
`tiers`, `per_meter` or `fixed_rate`.

### Billing codes from the rate list row

Each invoice line has a billing code: the code it is billed under, which
Ledger and accounting can map. A line's billing code is its product's code,
except when a rate method names a `billing_code_column`. Then its service
fee lines, including a service fee raised to its minimum, are billed under the
code in that column of the order's rate list row. Each route on a customer's
rate list can then bill under its own code, such as `4010-NORTH`, without a
new product in the profile for each route. The column may be the row's own
key column, such as `code`, or a column of its own.

The line keeps the rate method's `product`. Fees and subtotal fees still find
lines by product (`applies_to`, `requires`, `skipped_for`), so a fuel
surcharge on `ROUTE` covers every route whatever its billing code. Lines of
entity types with their own price, fees, subtotal fees and manual charges are
billed under their product's code.

A billing code is written like a product code (letters, digits, `_`, `-` and
`.`, 1 to 64 characters, starting with a letter or digit), and can't be
another product's code in any case: a route billed as `fuel` would land on the
fuel surcharge's code. It may be the rate method's own product code. A row is
checked when it is saved, against every enabled rate method that reads a
billing code from it: without a usable billing code it is refused. A new
profile version that starts reading billing codes lists the rows without one
as stale, as for any row that no longer fits. If such a row is still used,
rating stops with a message naming the customer, rate list, row and rule, so no
line is billed under the wrong code.

Anyone who may manage rate lists can set a row's billing code.

### Tiers

`tiers` is an ordered list of 1 to 10 tiers. Each has an `up_to` and a `price`
per entity:

- `up_to`: `{ "value": n }`, an integer column `{ "column": key }`, or `null`.
  It counts entities from the start of the order, so tiers of 2, 5 and `null`
  price entities 1 to 2, 3 to 5, and 6 onward. Each `up_to` must be at least
  1 and more than the one before. Only the last tier may be `null`. Limits from
  columns are checked when the order is priced, and only for the tiers the
  order reaches: once every entity has a tier, a later tier's blank or wrong
  limit does not stop rating.
- `price`: `{ "value": amount }` or a money column.

Entities whose type has no `own_price` are counted. When the last tier has a
limit and the order has more entities, rating stops. A tiered rate method
needs at least one entity. Each tier that covers any entities makes a line:
that number of entities × the tier's price, named with `line_name`. A tier may
have a `name`, optional, default `null`, which is added to its line's name:
with `"name": "first package"`, the line is `North - Zone 1 (first package)`.

A `line_name` with both a text and a column shows them as `text: value`, for
example `{ "text": "Route delivery", "column": "code" }` gives
`Route delivery: North - Zone 1`.

Each entity type with its own price makes a line: the number of those entities
× the row's value in its `own_price.column`, under its `own_price.product`,
named with the type's name.

### Per meter

Fleet-Ops calls distance pricing "per meter" whatever its unit. Here the price
is per `distance_unit`, a kilometre or a mile.

```json
{
  "method": "per_meter",
  "per_meter": {
    "rate": 210,
    "base_fee": 1400,
    "minimum_distance": 10,
    "maximum_distance": 1000,
    "rounding": "up"
  }
}
```

| Field | Meaning |
| --- | --- |
| `rate` | money per `distance_unit` |
| `base_fee` | optional, default 0: money added once |
| `minimum_distance` | optional, default 0: number |
| `maximum_distance` | number, at most 20,000 |
| `rounding` | `up` or `nearest` whole unit (half up), or `none` |

The driving distance is converted to the unit. A distance above
`maximum_distance`, before rounding, stops rating, so a bad distance lookup
can't produce an absurd charge, and so does no distance at all (`null`). A
distance of 0, such as an order from and to the same address, is a distance:
it is raised to `minimum_distance` and charged the `base_fee`. The distance is
then rounded and raised to `minimum_distance`. `nearest` can
round a short distance down to 0, leaving only `base_fee`; set a
`minimum_distance` to charge at least that far. The line is
`base_fee + rate × distance`, quantity 1, named with `line_name` and the
distance, for example `Distance (10 km)`.

### Fixed rate

```json
{ "method": "fixed_rate", "fixed_rate": { "amount": { "value": 4500 } } }
```

`amount` is `{ "value": amount }` or a money column. The line has quantity 1.

### Minimum

When the service fee lines (not the entity-type lines) total less than
`minimum`, they are replaced by one line of quantity 1 at the minimum, named
with `line_name`. A service fee of $0, such as a row whose prices are all 0,
stays $0 and makes no line.

## Fees

Fees come after the service fee and manual charges. There are four kinds:
`peak_hours`, `parcel`, `distance` (a mileage premium) and `additional`.

In the console, fees, subtotal fees and manual charges are one Fees page, and
one "Add" chooses the kind of fee to add. The profile still keeps them in three
lists, which the engine charges in the order above. The kinds, and how each is
calculated:

| Kind in the console | Stored as | Calculated as |
| --- | --- | --- |
| Peak hours or holiday | fee `peak_hours` | an amount or a percent |
| Weight or volume | fee `parcel` | an amount, or an amount per unit over |
| Mileage premium | fee `distance` | an amount per distance unit over |
| By attribute | fee `additional` | an amount, a percent, or per unit |
| Fixed charge | subtotal fee, `flat` | a fixed amount |
| Percentage | subtotal fee, `percentage` | a percent of its products' lines |
| Manual charge | manual charge | a set or typed amount, on one order |

A percentage with a cap, "10% up to $100", is a percentage fee with a `maximum`
of $100. A percentage with a floor and a cap, "$10 minimum, 5%, up to $50", is
5% with a `minimum` of $10 and a `maximum` of $50. The percentage is worked out
exactly and rounded once to the currency's minor unit (half up), then the
minimum and maximum apply to that amount.

Fields every fee has:

| Field | Meaning |
| --- | --- |
| `key`, `kind` | unique key among fees, and the kind |
| `name`, `product` | the line name and the product it is billed as |
| `code` | optional, default `null`: the billing code of its lines, see below |
| `description` | optional, default `null`: a note, 1 to 255 characters |
| `applies_to` | 1 or more product codes the fee applies to |
| `charge` | how it is charged; the choices depend on the kind |
| `minimum`, `maximum` | optional, default `null`: money, on the fee's total |
| `effective_from` | optional, default `null`: first date, inclusive |
| `effective_until` | optional, default `null`: last date, inclusive |
| `enabled` | optional, default `true`; `false` turns the fee off |

Peak hours and additional fees also have:

| Field | Meaning |
| --- | --- |
| `mode` | optional, default `flat`; `percentage` charges a percent instead |
| `amount` | flat mode: money, a table column (below), or `null` |
| `percentage` | percentage mode: percent, or `null` |
| `if_missing` | optional, default `stop`; `skip` leaves the fee off |

In `percentage` mode the fee is a percent of the order's lines for its
`applies_to` products, charged once, so `charge` must be `per_order`, `amount`
must be `null`, and `minimum` and `maximum` cap and floor it as for a
percentage subtotal fee. The fee's own conditions (its hours, or its attribute)
decide whether it applies. An additional fee on a package attribute takes the
percent of all the lines for its products, once, when any package matches. In
`flat` mode `percentage` must be `null`.

Subtotal fees and manual charges have `code` and `description` too. A `code` is
written like a product code. When it is `null`, the fee's lines are billed under
the product's code. A `code` may be the fee's own product's code, but never
another product's code. Fees still find lines by product, never by code. A
manual charge's code is read from the profile when the order is priced, even for
a charge added earlier.

A fee's amount is looked up only when the fee matches the order. When it is
`null`, rating stops with a message, or, with `if_missing: "skip"`, the fee is
left off.

An `amount` (on a peak hours fee, an additional fee or a flat subtotal fee) is
a number of minor units, written as the number or as `{ "value": 2200 }`, or a
money column of a rate structure: `{ "column": "second", "rate_structure": "rows" }`.
Both tables and columns are chosen from lists in the console. The column is
read from the order's rate list row, so the order's rate method must use that
table; otherwise rating stops, because there is no row of the table to read. A
blank cell stops rating too. With `if_missing: "skip"` the fee is left off
instead, in both cases. The profile is refused when the table does not exist or
no rate method uses it, or when the column does not exist or is not money.
A profile saved with a plain number keeps working, and overrides and dated
changes take either form. The "Scheduled changes" tab lists only fees whose
amount is a number.

`applies_to` limits the fee to some products. A fee charged per entity counts
only entities billed under one of them (see Entity types). A fee charged per
order applies only when the order already has a line of more than $0 for one of
them.

When the fee's lines total less than `minimum`, or more than `maximum`, they
are replaced by one line of quantity 1 at that limit. A fee whose lines total
$0 makes no line, whatever its `minimum`. `minimum` must not be more than
`maximum`.

### Peak hours fee

```json
{
  "key": "weekend",
  "kind": "peak_hours",
  "name": "Weekend pickup",
  "product": "PEAK",
  "applies_to": ["ROUTE", "DISTANCE"],
  "charge": "per_order",
  "amount": 2200,
  "window": null,
  "weekdays": [6, 7],
  "holidays": null
}
```

| Field | Meaning |
| --- | --- |
| `window` | optional: `{ "from": "21:00", "to": "06:00" }` or `null` |
| `weekdays` | optional: 1 to 7 ISO weekdays, 1 Monday to 7 Sunday, or `null` |
| `holidays` | optional: the name of a holiday list, or `null` |
| `charge` | `per_entity` or `per_order` |

The pickup time must be at or after `from` and before `to`. A window may cross
00:00; `from` and `to` must differ. At least one of the three must be set.

The fee applies when the pickup is inside the `window` (or there is no window)
and, when weekdays or a holiday list is set, the pickup's day is one of the
weekdays or a date in the list. The day is the pickup's own local date: with a
21:00 to 06:00 window and `weekdays: [5]`, a pickup on Friday at 23:00 matches
and one on Saturday at 02:00 does not. Everything is judged in the pickup
place's timezone, so daylight saving is handled.

### Parcel fee

```json
{
  "key": "heavy",
  "kind": "parcel",
  "name": "Heavy parcel",
  "product": "PARCEL",
  "applies_to": ["ROUTE", "DISTANCE"],
  "charge": "per_unit",
  "basis": "weight",
  "measure": "actual",
  "divisor": null,
  "unit": "kg",
  "scope": "entity",
  "thresholds": [{ "over": 30, "amount": 40 }]
}
```

| Field | Meaning |
| --- | --- |
| `basis` | `weight` or `volume` |
| `measure` | weight: `actual`, `dimensional` or `greater`; volume: `null` |
| `divisor` | cm³ per kg, more than 0; `dimensional` and `greater` only |
| `unit` | weight `g`, `oz`, `lb`, `kg`; volume `cm3`, `m3`, `in3`, `ft3` |
| `scope` | `entity` (each entity) or `order` (counted entities together) |
| `thresholds` | 1 to 10 `{ "over", "amount" }`, `over` increasing |
| `charge` | entity: `per_entity`, `per_unit`; order: `per_order`, `per_unit` |
| `if_missing` | optional, default `stop`; `skip` leaves out entities with no measurement |

A parcel fee has no `amount`: its amounts are its thresholds'.

Dimensional weight is length × width × height ÷ `divisor`, with the volume in
cm³ and the result in kg. A divisor written in in³ per lb converts with
1 in³/lb ≈ 36.13 cm³/kg (139 in³/lb ≈ 5022 cm³/kg). `greater` uses the larger
of the actual and the dimensional weight.

A measurement must be strictly over a threshold's `over` to match it.

- `per_entity` (entity scope) and `per_order` (order scope): the highest
  threshold matched applies, and its amount is charged for each matching
  entity, or once.
- `per_unit`: each unit over the first threshold is charged in bands, like
  tiers. With thresholds over 30 at $0.40 and over 50 at $0.60, 55 kg is
  20 kg × $0.40 + 5 kg × $0.60 = $11.00. Each matching entity (entity scope),
  or the order (order scope), makes a line of quantity 1 named with the units
  over, for example `Heavy parcel (25 kg)`.

Weights and dimensions use Fleet-Ops' units (`g`, `oz`, `lb`, `kg`; `mm`, `cm`,
`m`, `in`, `ft`, `yd`). An entity with no weight, or no dimensions when they
are needed, can't be measured. With `if_missing: "stop"` rating stops with a
message naming the entities, so an order is not undercharged, most of all with
`scope: "order"`, where the unmeasured entities would add nothing to the total.
With `if_missing: "skip"` those entities are left out, and the quote notes
them.

### Mileage premium (distance fee)

```json
{
  "key": "mileage",
  "kind": "distance",
  "name": "Mileage premium",
  "product": "DISTANCE",
  "applies_to": ["ROUTE"],
  "charge": "per_unit",
  "thresholds": [{ "over": 50, "amount": 40 }]
}
```

| Field | Meaning |
| --- | --- |
| `charge` | `per_order` or `per_unit` |
| `thresholds` | 1 to 10 `{ "over", "amount" }`, `over` increasing |
| `if_missing` | optional, default `stop`; `skip` leaves the fee off when there is no distance |

It applies when the order already has a line of more than $0 for one of
`applies_to`, and it needs the order's driving distance: rating stops with a
message when there is none (`null`), or, with `if_missing: "skip"`, the fee is
left off, so a failed routing lookup does not block an order the fee may not
apply to. A distance of 0 is a distance and makes no line. The distance is not
rounded, and must be strictly over a threshold's `over` to match it. `over` is
in the profile's `distance_unit`.

- `per_order`: the amount of the highest threshold the distance is over, once.
- `per_unit`: each distance unit over the first threshold is charged in bands,
  like a parcel fee's. With thresholds over 50 at $0.40 and over 100 at $0.60,
  120 km is 50 × $0.40 + 20 × $0.60 = $32.00. It is one line of quantity 1
  named with the units over, for example `Mileage premium (70 km)`.

### Additional fee

```json
{
  "key": "signature",
  "kind": "additional",
  "name": "Signature",
  "product": "ADDITIONAL",
  "applies_to": ["ROUTE"],
  "charge": "per_order",
  "amount": 1600,
  "attribute": "signature",
  "equals": null
}
```

| Field | Meaning |
| --- | --- |
| `attribute` | the key of an attribute |
| `equals` | a choice key for a `choice` attribute; otherwise `null` |
| `charge` | `per_entity`, `per_order` or `per_unit` |

A `boolean` attribute matches when `true`, a `choice` when it is `equals`, and
a `number` when it is more than 0. `per_unit` needs a `number` attribute and
charges the amount for each unit of its value, on a line of quantity 1 named
with the units, for example `Waiting (2.5 h)`.

For an entity attribute, `per_entity` charges each matching entity billed under
one of `applies_to`, `per_order` charges once when any of them matches, and
`per_unit` makes a line for each of them. For an order attribute, `per_order`
and `per_unit` charge once, and `per_entity` charges every entity billed under
one of `applies_to`.

## Subtotal fees

Subtotal fees come last. Each is a percentage of the lines for its chosen
products, or a flat amount.

```json
{
  "key": "fuel",
  "name": "Fuel",
  "product": "FUEL",
  "applies_to": ["ROUTE", "PARCEL"],
  "requires": [],
  "skipped_for": ["DISTANCE"],
  "mode": "percentage",
  "percentage": 1100,
  "charge": "per_order"
}
```

| Field | Meaning |
| --- | --- |
| `key`, `name`, `product` | as for every rule |
| `applies_to` | 1 or more chosen product codes |
| `requires` | optional, default `[]` |
| `skipped_for` | optional, default `[]` |
| `mode` | `percentage` or `flat` |
| `percentage` | percentage mode only: percent, or `null` |
| `amount` | flat mode only: money or a table column, or `null` |
| `charge` | percentage: `per_order`; flat: also `per_line`, `per_entity` |

`if_missing`, `minimum`, `maximum`, `effective_from`, `effective_until` and
`enabled` are optional and work as for fees; `if_missing` looks at `percentage`
or `amount`, by mode.

A subtotal fee applies when all of these hold, judged on the lines before it:

- the order has a line of more than $0 for one of `applies_to`;
- it has a line of more than $0 for every product in `requires`;
- it has no line of more than $0 for any product in `skipped_for`.

Manual charge lines count for all three lists.

- `percentage`: the total of the lines for `applies_to` × the percentage. The
  line's name shows the percentage and the total it is of, for example
  `Fuel (11% of 330.00)`, unless the `minimum` or `maximum` replaced it.
- `flat`, `per_order`: the amount, once.
- `flat`, `per_line`: the amount for each line of more than $0 for
  `applies_to`, as one line with that quantity. Lines are counted after they
  are combined (see Invoice lines).
- `flat`, `per_entity`: the amount for each entity billed under one of
  `applies_to`. Manual charge lines have no entities.

### Taxes

The profile has no tax setting. A tax is a percentage subtotal fee, one for
each tax, so a profile can charge several, each with its own name, billing
code and rate. For example GST of 5% and a state tax of 7%:

```json
[
  {
    "key": "gst",
    "name": "GST",
    "product": "GST",
    "applies_to": ["ROUTE", "PARCEL", "FUEL"],
    "mode": "percentage",
    "percentage": 500,
    "charge": "per_order"
  },
  {
    "key": "state",
    "name": "State sales tax",
    "product": "STATE_TAX",
    "applies_to": ["ROUTE", "PARCEL", "FUEL"],
    "mode": "percentage",
    "percentage": 700,
    "charge": "per_order"
  }
]
```

Each tax is a line of its own, `GST (5% of 330.00)`, and each is rounded half
up on its own. List the taxes after the fees they apply to, as the rule order
requires.

- A tax is charged on the lines for the products in its `applies_to`. A tax
  that lists another tax's product, which must come before it, is charged on
  that tax too. Without it, taxes are each charged on the same lines.
- A tax is charged on no product it doesn't list, so list a new product in
  each tax that should apply to it.
- `percentage` can be overridden for a customer, so `0` leaves a customer
  exempt from that tax. A dated change of `percentage` moves a tax to a new
  rate on a date.
- A tax line is a quote line like any other. It has no marker, so tell it
  from a fee by its product code.

## Product lists and rule order

A fee or subtotal fee only sees lines made before it. So, for every fee and
subtotal fee:

- each product in `applies_to`, `requires` and `skipped_for` must be a known
  product;
- none of them may be the rule's own product, or a product that a later fee or
  subtotal fee is billed as;
- a product may appear in only one of the rule's lists.

A profile, or a customer's override, that breaks one of these is refused.

## Manual charges

A manual charge is added to an order by a person with the "manage manual
charges" permission, or by another system through the API.

```json
{
  "key": "waiting",
  "name": "Waiting time",
  "product": "WAITING",
  "amount": 4200,
  "quantity": { "unit": "h", "step": "0.25", "maximum": "24" }
}
```

| Field | Meaning |
| --- | --- |
| `amount` | money: the charge, or the charge per unit of quantity |
| `entered` | `{ "minimum", "maximum" }`: the amount is typed when added |
| `quantity` | optional, default `null`: `{ "unit", "step", "maximum" }` |
| `offered` | optional, default `true`; `false` hides it unless overridden |
| `effective_from`, `effective_until` | optional dates, as for fees |

Exactly one of `amount` and `entered` is set (the other is left out or `null`).
An entered amount must be within its minimum and maximum, the minimum not more
than the maximum, and takes no quantity. A quantity is a positive multiple of
`step`, up to `maximum`. A charge with a quantity is one line of quantity 1
named with it, for example `Waiting time (1.75 h)`.

The amount is worked out when the charge is added, from the values and dates in
effect on the order's rating date, and stored with the charge. Once added, a
charge bills its stored amount, whatever a later profile version, override or
dated change says. If a later version removes the charge's key, rating stops
until someone removes the charge. An order can have up to 20 manual charges.

## Holiday lists

```json
{ "main": ["2027-01-01", "2027-07-01", "2027-12-25"] }
```

A name (a key) and up to 400 dates. Peak hours fees name a list. The editor can
fill a list from a country's holidays: see [Holiday calendars](holidays.md).

## Invoice lines

Lines that share a product, a billing code, a name and a unit amount are
combined into one line with a quantity: three entities that each get a $12 fee
are one line, 3 × $12, not three lines. A line that differs in any of them,
such as a second tier's price, stays apart. Because a line's amount is always
its quantity × its unit amount, combining never changes the total.

A line whose amount is $0 is left off. A line or an order total above
100,000,000 minor units stops rating (that is $1,000,000 or ¥100,000,000, but
only about 100,000 KWD in a three-decimal currency), and so does a quote of
more than 10,000 lines.

A line name longer than 191 characters, which is as much as a Ledger invoice
line holds, is cut to 190 characters and ends in `…`.

## Customer overrides

Each customer uses one profile, and the profile's values are its defaults. A
customer's overrides change some of those values for that customer only.
Overrides have no dates: a reloaded override takes effect when it is loaded.

Overrides are a JSON object from a *path* to a value:

```json
{
  "rating_methods.distance.per_meter.rate": 160,
  "fees.heavy.thresholds": [{ "over": 30, "amount": 50 }],
  "subtotal_fees.fuel.percentage": 900,
  "manual_charges.visit.offered": true,
  "allowed_rating_methods": ["route"]
}
```

A path is the section of the profile (`rating_methods`, `fees`, `subtotal_fees`
or `manual_charges`), the rule's key and a field, `K` below. A list is replaced
as a whole. `null` is allowed wherever the profile allows it.

| Path | Value |
| --- | --- |
| `rating_methods.K.enabled` | boolean |
| `rating_methods.K.minimum` | money or `null` |
| `rating_methods.K.tiers` | the whole list of tiers |
| `rating_methods.K.per_meter.rate` | money |
| `rating_methods.K.per_meter.base_fee` | money |
| `rating_methods.K.per_meter.minimum_distance` | number |
| `rating_methods.K.per_meter.rounding` | `up`, `nearest` or `none` |
| `rating_methods.K.fixed_rate.amount` | `{ "value": amount }` or a column |
| `fees.K.F` | any field in the fee lists below |
| `subtotal_fees.K.F` | any field in the subtotal fee list below |
| `manual_charges.K.F` | `amount`, `entered`, `quantity`, `offered` |
| `holiday_lists.NAME` | a list of dates, for a list the profile has |
| `allowed_rating_methods` | rate keys the customer may order; `[]` allows none |

Every fee's `applies_to`, `minimum`, `maximum` and `enabled` can be
overridden. So can a peak hours fee's `amount`, `percentage`, `if_missing`,
`window`, `weekdays` and `holidays`, a parcel fee's `thresholds` and `divisor`,
and an additional fee's `amount`, `percentage`, `if_missing` and `equals`. A
fee's `mode` can't be overridden. A subtotal fee's are
`applies_to`, `requires`, `skipped_for`, `percentage`, `amount`, `if_missing`,
`minimum`, `maximum` and `enabled`.

A manual charge's `amount`, `entered` and `quantity` can be replaced, but an
override can't set one the profile leaves `null` or clear one it sets: that
would turn a flat charge into an entered one, or an hourly one into a flat one.

The structure can't be overridden: products, rate methods, entity types,
attributes, rate structures, the kind of each fee, each charge's mode and how it is
charged (including whether a manual charge is flat, entered or by quantity),
the distance unit and maximum distance, and rule dates. An override is
checked when it is loaded: its path must name a rule the profile has and a
value of it that can be overridden, its value must have the right type, and
the profile with every override applied must still pass every check in this
document.

Money is in minor units and percentages in basis points, so `31` meant as
31% is 0.31%. When an override or a dated change is saved, a money or percent value
(an `amount`, `percentage`, `minimum`, `maximum`, `rate` or `base_fee`, or
the amount of a `{ "value": amount }` or an entered charge's limits) ten or more
times above or below the value it replaces is refused as a likely unit slip,
with the key `extended-service-rates.store.large-change`, until it is sent again
marked as intended. An override replaces the customer's own earlier override
of that value, else the profile's; a dated change replaces the live change in
effect before its date, else the profile's value. Values of 0, lists such as
`thresholds` and `tiers`, and values already stored are not checked. The
override checks run first, so a save that has both an invalid override and a
large change is refused for the invalid override.

A customer's rate lists are not overrides: they are the customer's own prices,
rows of the profile's rate structures.

## Dated changes

A dated change gives one of the profile's global values a new value from a
date, so a price can be raised ahead of time and earlier orders keep the old
one.

```json
{
  "path": "subtotal_fees.fuel.percentage",
  "value": 1300,
  "effective_from": "2027-04-01"
}
```

Only these values can change this way, with the override paths above:
amounts, per-distance prices, percentages, base fees, minimum distances, minimums,
maximums, `thresholds` and `tiers` (each a whole list).

The value used on an order is, in this order: the customer's override, if it
has one; else the latest dated change whose `effective_from` is on or before
the order's rating date; else the profile's value. So a scheduled change only
reaches customers without an override for that value; the store lists the
customers with an override at a path, so a screen can show who a change won't
reach. A value can have only one change on a date.

The rating date is the pickup's local date in the pickup place's timezone.
Rule dates (`effective_from` and `effective_until`) are judged on the same
date, so a rule until 2027-03-31 still applies at 23:59 that day.

The profile with a customer's overrides and the dated changes in effect must
still pass every check, for example a minimum not more than a maximum. When it
doesn't, rating stops with a message rather than guessing.

Two changes can each be valid alone and still break a check together: a minimum
raised on one date and a maximum cut on another. So the check runs at every
date a change takes effect, with every change up to that date applied, and a
profile that fails at any of them is refused. This is how changes are checked
together: a change is not checked on its own against the profile's values, so
a step that is invalid alone, such as a minimum raised above today's maximum,
is saved when an earlier-dated change has already raised the maximum. For a
customer the same check also applies that customer's overrides, which beat any
dated value.

A new change must be dated after today in the profile's `scheduling_timezone`
and no later than two years from today. An earlier date is refused with
`extended-service-rates.store.change-too-soon`, a later one with `change-too-far`.

Dated changes are stored apart from the profile, so a loader rerun does not
undo one. `Store/ChangeStore.php` stores, replaces and cancels them (see
below), and `Store/StaleCheck.php` checks
overrides and changes again when a new profile version is saved. The check
above runs in three places, all through `ChangeValidator::timeline`:

- Adding a change is refused with `extended-service-rates.profile.change-timeline-invalid`
  (the date and the value that fails) when the profile fails at a date it passed
  before, and with `extended-service-rates.store.change-breaks-customer` when a
  customer's overrides do.
- Saving a customer's overrides is refused with
  `extended-service-rates.store.override-breaks-change` (customer and date) when the
  live changes then break the customer's profile at a date that passed before.
- A new profile version lists, as stale, the changes the profile fails at, and
  the customers whose overrides fail with the changes.

A date that already failed before a write, because of a stale entry, is not
held against it, so a stale entry never blocks new ones. Rating applies the
same changes and still stops, as above, for data stored some other way.

## Limits

| What | Limit |
| --- | --- |
| Products, fees and subtotal fees | 50 each |
| Rate methods, entity types, attributes, manual charges | 20 each |
| Rate structures, holiday lists | 10 each |
| Columns in a rate structure | 30 |
| Tiers or thresholds in one rule | 10 |
| Choices in one attribute | 50 |
| Dates in one holiday list | 400 |
| Overrides for one customer | 200 paths |
| Dated changes for one profile | 1,000 |
| Entities in one order | 1,000 |
| Manual charges on one order | 20 |
| An entity's weight or a dimension | 1,000,000 in its unit |
| A per-meter rate method's maximum distance | 20,000 in the distance unit |
| Text | 255 characters |
| Profile | 64 KB as saved, in UTF-8 JSON |
| Money in the profile | up to 100,000,000 minor units |
| Percent | up to 100,000 basis points (1,000%) |
| A line or an order total | up to 100,000,000 minor units |
| Lines in one quote | 10,000 |
| A line name | 191 characters |

## Errors

The profile checks return every problem they find, each with the path of the
value in the JSON being checked (for example `fees.2.thresholds.0.over`), a
translation key and its parameters. The English text for each key is in
[`translations/en-us.yaml`](../translations/en-us.yaml), under
`extended-service-rates.profile`. An `expected` parameter is a type, with its text
under `extended-service-rates.types`, and a `kind` parameter is what was looked up
(a rate method, a column), with its text under `extended-service-rates.kinds`.

Rating errors and notes use keys under `extended-service-rates.rating`. They name
rules, charges and rate methods by their names, columns by their `name` (with
the key as `column_key`), entities by the label the caller gives or else their
position, and the customer, rate list and row by the labels the caller gives. Money
is given as an amount in the currency's own decimals, such as `150.00` in USD
or `15000` in JPY, with a `currency` parameter, not in minor units. A path in a rating error uses rule keys, as overrides do (for example
`fees.heavy.minimum`).
