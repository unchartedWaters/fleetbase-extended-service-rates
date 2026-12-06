# Contributing

This package prices Fleet-Ops orders from rating profiles: the profile
checks, the rating engine, the tables that store profiles, customers and
rate lists, and the console's Extended Service Rates page. The order form fields and the
order details panel come in later releases.

## Setup

- PHP 8.2. This is the supported version, it matches Fleetbase, and CI runs
  it.
- Node.js 22 or newer (CI runs Node.js 24).
- Composer dependencies: `composer install` in this package.
- Node dependencies: `pnpm install --frozen-lockfile` in this package.

## Layout

- `server/src/Profile`: the profile format. `Schema` holds the type checks,
  `ProfileShapes` the shape of each part, `ProfileReferences` the checks
  between parts (products, rule order, columns, dates). `ProfileValidator`
  runs them. `OverridePaths`, `OverrideValidator` and `ChangeValidator` check
  customer overrides and dated changes; `ProfileResolver` applies them for a
  rating date.
- `server/src/Rating`: the engine. `RatingEngine` checks the request and
  runs `ServiceFee`, `ManualCharges`, `Fees` and `SubtotalFees` in that order.
  Each adds lines to the order's `LineBook`, which merges and caps them.
- `server/src/Support/Exact.php`: exact numbers and rounding.
- `server/tests`: Pest tests. `server/tests/Fixtures/example-profile.json` is
  the example profile; `server/tests/Support` builds profiles and requests.
- `translations/en-us.yaml`: English text for every key the server returns.
- `server/src/{Admin,Store,Http,Models}`: the stored tables and the console's
  endpoints; `addon/`: the Ember engine (the Extended Service Rates page).

## Behavior

- The engine reads nothing and saves nothing. The caller passes the pickup's
  timezone and the driving distance.
- Money is integer cents and percentages integer basis points. Arithmetic is
  exact (`brick/math`); each line is rounded half up once, when it is made.
- Rules run in a fixed order: the service fee, manual charges, fees in the
  profile's order, then subtotal fees in the profile's order. A rule sees only
  the lines made before it, and the profile checks refuse a rule that names a
  later rule's product.
- Lines with the same product, name and unit amount merge into one line.
  A $0 line is dropped. A line or total above 100,000,000 cents, or more than
  10,000 lines, stops rating.
- A value comes from the customer's override, else the latest dated change on
  or before the pickup's local date, else the profile.
- Every check returns translation keys under `extended-service-rates.profile` or
  `extended-service-rates.rating`, never English. A test fails when a key in the
  code has no English text.
- A change to the profile format updates
  [docs/profile-format.md](docs/profile-format.md) and the tests together. A
  change to the request or quote updates
  [docs/rating-engine.md](docs/rating-engine.md);
  `server/tests/DocumentationTest.php` checks its example against the engine.

## Design

UI changes follow [docs/DESIGN.md](docs/DESIGN.md): voice, colours, type,
spacing and the components the engine builds from. Every Tailwind colour
class in `addon/` must be documented by a token in
[docs/design-tokens.json](docs/design-tokens.json);
`python3 .github/workflows/check_design_tokens.py` checks this in CI.

## Tests

Tests come first: a new rule or fix starts with a failing test.

```bash
composer test
```

`composer test` runs php-cs-fixer, PHPStan (level max) and Pest. The parts
can run alone:

```bash
composer test:lint
composer test:types
composer test:unit
```

Front end: `pnpm lint` and `pnpm test:ember`. Ember tests need Chrome.

Codacy also checks function length (50 lines, Lizard) on `server/src`. Run it
locally with:

```bash
python3 -m lizard -L 50 -w server/src
```

PHP lines stay within 120 characters (PHPCS PSR12), and markdown lines
within 80 (markdownlint MD013).

## Rerail rules

`.rerail/` holds rules for [Rerail](https://neralabs.github.io/rerail/), which
steers a coding agent back when it breaks a convention in this guide, such as
integer-cent money, the rate structure naming, or 120-column PHP. Each rule has
a draft with the cases that prove it. See
[`.rerail/README.md`](.rerail/README.md) for how to test, add or change one.
