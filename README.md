# Fleetbase Extended Service Rates

Extended Service Rates is a [Fleetbase](https://www.fleetbase.io) extension that
prices Fleet-Ops orders from profiles. A profile describes a
business's products, rate methods, fees, subtotal fees and manual charges as
configuration. Each customer can have their own rate lists and overrides, and
any global value can change on a date set ahead of time.

The extension names no business's products. Every product, rate method and fee
is configuration, so the same code prices a courier, a moving company or a
rental business.

## Requirements

- **Fleetbase 0.9.4 or later**, which checks the Fleet-Ops it needs against the
  console. 0.9.0 to 0.9.3 and 0.8.x are not supported.
- PHP `^8.2`
- Node `>= 22`

See [docs/SETUP.md](docs/SETUP.md#requirements) for more detail.

## Quick start

Fleetbase 0.9 installs an extension from the Extensions registry without
rebuilding the console: the API installs the Composer package, and the console
mounts the extension's prebuilt engine at boot. Open Extensions in the console
and choose Install, or from the Fleetbase directory run the Fleetbase CLI 2:

```bash
flb install @unchartedwaters/extended-service-rates-engine
```

The installer only adds the packages. From the Fleetbase API directory, run
`php artisan migrate --force` and `php artisan fleetbase:create-permissions`
(both are part of Fleetbase's `api/deploy.sh`), then reload the console.

An administrator then gives the `extended-service-rates` permissions to roles or
users in the console's IAM settings. Extended Service Rates appears in the console header,
or under its "⋯" menu when the header is full, to users with `extended-service-rates see extension`. Users who
can update Service Rates also find it in the Fleet-Ops Operations sidebar.

The rest of setup, including the permissions, is in
[docs/SETUP.md](docs/SETUP.md).

## Documentation

- [Profile format](docs/profile-format.md): the profile's JSON, how each rule
  prices an order, overrides, dated changes, limits and errors.
- [Rating engine](docs/rating-engine.md): how to call the engine and read
  its quote, with an example.
- [Holiday calendars](docs/holidays.md): filling holiday lists by country and
  state or province, and adding a country.
- [Overview](docs/overview.md): what this release contains, and how it fits with
  Fleetbase's Service Rates.
- [Setup](docs/SETUP.md): requirements, install and publishing.
- [Contributing](CONTRIBUTING.md): development setup, tests and conventions.

## License

AGPL-3.0-or-later. See [LICENSE.md](LICENSE.md).
