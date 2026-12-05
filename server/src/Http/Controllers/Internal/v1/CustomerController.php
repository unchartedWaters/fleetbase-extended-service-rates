<?php

namespace Fleetbase\ExtendedServiceRates\Http\Controllers\Internal\v1;

use Fleetbase\ExtendedServiceRates\Admin\AdminRefused;
use Fleetbase\ExtendedServiceRates\Admin\Customers;
use Fleetbase\ExtendedServiceRates\Admin\RateListGrid;
use Fleetbase\ExtendedServiceRates\Support\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The admin page's customers, with their overrides, rate lists and rows, and the rate structure grid's save,
 * import and export.
 */
class CustomerController extends ConsoleController
{
    public function index(Request $request): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::PROFILES, Authorizer::RATE_LISTS);
        if ($refused !== null) {
            return $refused;
        }
        $page = $request->query('page');

        return $this->respond(fn () => (new Customers($this->company()))->list(
            self::query($request, 'profile'),
            is_string($page) && ctype_digit($page) ? (int) $page : 1,
            Customers::PER_PAGE,
            self::query($request, 'q'),
            $request->query('stale') === '1',
            self::query($request, 'sort'),
        ));
    }

    /**
     * Fleet-Ops customers whose name contains q, to put one on a profile (profile is that profile's key).
     */
    public function contacts(Request $request): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::RATE_LISTS);
        if ($refused !== null) {
            return $refused;
        }

        return $this->respond(fn () => ['customers' => (new Customers($this->company()))->find(
            self::query($request, 'profile'),
            self::query($request, 'q'),
        )]);
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::PROFILES, Authorizer::RATE_LISTS);
        if ($refused !== null) {
            return $refused;
        }

        return $this->respond(fn () => (new Customers($this->company()))->show($uuid));
    }

    /**
     * Puts a Fleet-Ops customer on a profile with its overrides. overrides is an object of path to
     * value; leave it out to keep the stored ones.
     */
    public function save(Request $request, string $customer): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::RATE_LISTS);
        if ($refused !== null) {
            return $refused;
        }

        return $this->respond(fn () => (new Customers($this->company()))->save(
            $customer,
            self::profileKey($request),
            $request->has('overrides') ? self::object($request, 'overrides') : null,
            $request->boolean('accept_large_change'),
        ));
    }

    public function saveRows(Request $request, string $uuid): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::RATE_LISTS);
        if ($refused !== null) {
            return $refused;
        }
        $token = $request->input('token');

        return $this->respond(fn () => (new RateListGrid($this->company()))->save(
            $uuid,
            self::text($request, 'rate_list'),
            self::text($request, 'table'),
            self::list($request, 'rows'),
            $request->boolean('replace'),
            is_string($token) ? $token : null,
        ));
    }

    public function importRows(Request $request, string $uuid): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::RATE_LISTS);
        if ($refused !== null) {
            return $refused;
        }
        $token = $request->input('token');

        return $this->respond(fn () => (new RateListGrid($this->company()))->import(
            $uuid,
            self::text($request, 'rate_list'),
            self::text($request, 'table'),
            self::text($request, 'filename'),
            self::text($request, 'content'),
            $request->boolean('replace'),
            is_string($token) ? $token : null,
        ));
    }

    public function exportRows(Request $request, string $uuid): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::PROFILES, Authorizer::RATE_LISTS);
        if ($refused !== null) {
            return $refused;
        }

        return $this->respond(fn () => (new RateListGrid($this->company()))->export(
            $uuid,
            self::query($request, 'rate_list'),
            self::query($request, 'table'),
            self::query($request, 'format'),
        ));
    }

    /** The profile to put a customer on; none (or blank) puts it on the company default. */
    private static function profileKey(Request $request): ?string
    {
        $value = $request->input('profile');
        if ($value === null || $value === '') {
            return null;
        }

        return is_string($value) ? $value : throw AdminRefused::invalid('field-invalid', [], 'profile');
    }

    /**
     * @return list<array<mixed>>
     */
    private static function list(Request $request, string $field): array
    {
        $value = $request->input($field);
        if (is_array($value) === false || array_is_list($value) === false) {
            throw AdminRefused::invalid('field-invalid', [], $field);
        }
        $rows = [];
        foreach ($value as $row) {
            if (is_array($row) === false) {
                throw AdminRefused::invalid('field-invalid', [], $field);
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private static function query(Request $request, string $field): string
    {
        $value = $request->query($field);

        return is_string($value) ? $value : '';
    }
}
