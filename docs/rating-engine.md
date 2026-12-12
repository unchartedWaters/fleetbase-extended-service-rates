# Rating engine

The engine prices one order from a profile. It is a plain PHP class:
it reads nothing from the database, calls no service and saves nothing. The
caller gathers everything the order is priced from, and the same request
always gives the same lines. The profile's JSON is described in
[Profile format](profile-format.md).

## Example

The example profile in
[`server/tests/Fixtures/example-profile.json`](../server/tests/Fixtures/example-profile.json)
has a per-meter rate method, `distance`. This prices a 7 km order with one
42 kg entity, picked up in Toronto on a Wednesday:

```php
use Fleetbase\ExtendedServiceRates\Rating\EntityInput;
use Fleetbase\ExtendedServiceRates\Rating\RatingEngine;
use Fleetbase\ExtendedServiceRates\Rating\RatingFailed;
use Fleetbase\ExtendedServiceRates\Rating\RatingRequest;

$request = new RatingRequest(
    profile: $profile,
    serviceRate: 'distance',
    pickupAt: new DateTimeImmutable('2027-03-03T15:00:00Z'),
    timezone: 'America/Toronto',
    entities: [new EntityInput(weight: 42, weightUnit: 'kg')],
    distanceMeters: 7000,
);

try {
    $quote = (new RatingEngine())->price($request);
} catch (RatingFailed $failed) {
    // $failed->key and $failed->params say why the order has no price.
}
```

`$quote->toArray()` gives:

<!-- example-quote -->

```json
{
  "currency": "USD",
  "total": 4033,
  "lines": [
    {
      "product": "DISTANCE",
      "billing_code": "DISTANCE",
      "name": "Distance (10 km)",
      "quantity": 1,
      "unit_amount": 3500,
      "amount": 3500,
      "sources": ["service_rate:distance"]
    },
    {
      "product": "PARCEL",
      "billing_code": "PARCEL",
      "name": "Parcel fee (12 kg)",
      "quantity": 1,
      "unit_amount": 480,
      "amount": 480,
      "sources": ["fee:heavy"]
    },
    {
      "product": "PERCENT",
      "billing_code": "PERCENT",
      "name": "Percentage subtotal fee (11% of 4.80)",
      "quantity": 1,
      "unit_amount": 53,
      "amount": 53,
      "sources": ["subtotal_fee:percent"]
    }
  ],
  "notes": [],
  "meta": {
    "timezone": "America/Toronto",
    "rating_date": "2027-03-03",
    "service_rate": "distance",
    "overrides": [],
    "changes": []
  }
}
```

The 7 km is raised to the rate method's 10 km minimum: 10 × $2.10 plus the $14.00
base fee is $35.00. The parcel fee charges $0.40 for each of the 12 kg over
30 kg. The percentage subtotal fee is 11% of the lines for the products it
names, which leave out distance, so it is 11% of the parcel fee's $4.80:
$0.528, rounded half up to $0.53. The flat subtotal fees don't apply: one is
skipped for distance orders, and the other requires the additional fee.

## The request

`RatingRequest` takes named arguments:

| Argument | Meaning |
| --- | --- |
| `profile` | the profile as saved, decoded from JSON |
| `serviceRate` | the key of the rate method the order uses |
| `pickupAt` | the pickup time, in any timezone |
| `timezone` | the pickup place's IANA timezone, such as `America/Toronto`; `EST` or `+05:00` stops rating |
| `entities` | a list of `EntityInput`, in the order's order |
| `attributes` | the order's attribute values, by attribute key |
| `row` | the chosen rate list row, by column key, or `null` |
| `distanceMeters` | the driving distance in meters (0 is a distance), or `null` |
| `manualCharges` | a list of `ManualChargeInput` |
| `overrides` | the customer's overrides, by path |
| `datedChanges` | dated changes: `path`, `value`, `effective_from` |
| `labels` | `customer`, `rate_list` and `row` names, all three used in messages |

An `EntityInput` has a `type` (an entity type key, or `null` for the
profile's default), `weight` with `weightUnit`, `length`, `width` and
`height` with `dimensionsUnit`, its entity `attributes`, and an optional
`label`, such as its tracking number, that messages name it by (without one,
or with a blank one, it is named by its position, from 1). Measurements may
be integers, floats or numeric strings, with up to 7 digits before the point
and 6 after it. A string is read exactly as written, so `"0.1"` is one tenth.
A float is read as the shortest decimal that is the same float, so `0.1` is
also one tenth, and a float that needs more than 6 decimals, such as
`30.000000000000004`, stops rating rather than being cut. Weight units are
`g`, `oz`, `lb` and `kg`; length units are `mm`, `cm`, `m`, `in`, `ft` and
`yd`.

A `ManualChargeInput` comes in two shapes:

- `ManualChargeInput::new($key, quantity: ..., amount: ...)` is a charge being
  added: a `quantity` for a charge with quantity limits, an `amount` in minor
  units for an entered charge. It is priced and checked against the profile's limits.
- `ManualChargeInput::added($key, $product, $name, $amount)` is a charge
  already on the order, with the product, line name and amount stored when it
  was added. It bills exactly those, so a later profile change does not
  reprice or rename it. The profile must still have the charge's key and the
  product.

The caller looks up the timezone and the distance. Both depend on the
pickup place and the routing provider, and keeping them out of the engine
keeps the engine free of side effects. The pickup's local date in that
timezone is the *rating date*: it decides rule dates, dated changes, the
weekday and holidays.

## Checks before rating

In this order, the engine:

1. checks the profile and fills in its defaults;
2. checks the overrides against the profile, and each dated change on its
   own;
3. checks the timezone;
4. applies the overrides and the dated changes in effect on the rating date,
   and checks the result again;
5. finds the rate method, which must be enabled and, when the customer has
   `allowed_rating_methods`, one of them;
6. checks the row against the rate method's rate structure;
7. checks the order's attributes and entities.

The first problem stops rating with a `RatingFailed`. When the overrides or
a dated change are refused, its `path` parameter names the first one at fault:
the override's path, or the path the dated change sets.
When the profile is refused only after they are applied, `path` names the
value by rule key, for example `fees.heavy.minimum`.

## The quote

`Quote` has the profile's `currency`, the `lines` in the order the rules made
them, `notes`, and `meta`. `total()` is the sum of the line amounts.

Each `QuoteLine` has a `product` code, a `name`, a `billingCode`, a
`quantity`, a `unitAmount` in minor units, and `sources`: the rules that made
it, such as `fee:heavy`. A line's `amount()` is always quantity × unit amount,
so an invoice can show the line as it is.

The billing code is the code the line is billed under. It is the product's
code, except on the service fee lines of a rate method with a
`billing_code_column`, which take the route's own code from the rate list row
(see [Profile format](profile-format.md#billing-codes-from-the-rate-list-row)).
Fees match lines by product, never by billing code.

`notes` lists what the engine could not check without stopping, such as
entities with no weight for a weight fee with `if_missing: "skip"`: one note
per fee, listing the entities. Each note has a translation `key` and its
`params`.

`meta` records what the order was priced with: the `timezone`, the
`rating_date`, the `service_rate`, the `overrides` given, and `changes`,
the `effective_from` date of each dated change used, by path. Saved with the
quote, it lets a price be explained later.

## Errors

`RatingFailed` has a `key` under `extended-service-rates.rating` and `params`
that name what was wrong. A rule, charge, rate method or attribute is named
by its `name`, with `rule_key` beside it where the key is needed. Errors
raised while reading the order also carry the `customer`, `rate_list` and `row`
labels, and the messages use them. The English text for each key is in
[`translations/en-us.yaml`](../translations/en-us.yaml), with `{name}`
standing for each parameter.

The profile checks can also be run alone, to show every problem before a
profile is saved:

```php
use Fleetbase\ExtendedServiceRates\Profile\ChangeValidator;
use Fleetbase\ExtendedServiceRates\Profile\OverrideValidator;
use Fleetbase\ExtendedServiceRates\Profile\ProfileValidator;

$problems = (new ProfileValidator())->check($profile);
$problems = (new OverrideValidator())->check($profile, $overrides);
$problems = (new ChangeValidator())->check($profile, $changes);
```

Each `Problem` has the `path` of the value, a translation `key` under
`extended-service-rates.profile` and its `params`. An `expected` parameter is a type
code with its text under `extended-service-rates.types`, and a `kind` parameter a
code with its text under `extended-service-rates.kinds`: show that text, not the
code.

## Money

Amounts are integers in the minor unit of the profile's currency (cents for
USD, whole yen for JPY, thousandths for KWD; see the profile format's
Conventions) and percentages are integer basis points. The engine never
assumes two decimals: it works in exact fractions and rounds each line half
up to one minor unit, once, when the line is made. Lines are never rounded
again, and the total is their sum, so the invoice adds up.
