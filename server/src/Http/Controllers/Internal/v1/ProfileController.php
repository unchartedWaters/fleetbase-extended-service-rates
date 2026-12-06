<?php

namespace Fleetbase\ExtendedServiceRates\Http\Controllers\Internal\v1;

use Fleetbase\ExtendedServiceRates\Admin\AdminRefused;
use Fleetbase\ExtendedServiceRates\Admin\ProfileForm;
use Fleetbase\ExtendedServiceRates\Admin\Profiles;
use Fleetbase\ExtendedServiceRates\Admin\Samples;
use Fleetbase\ExtendedServiceRates\Support\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The admin page's profiles and the profile editor.
 */
class ProfileController extends ConsoleController
{
    public function form(Request $request): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::SEE);
        if ($refused !== null) {
            return $refused;
        }

        return new JsonResponse(ProfileForm::spec());
    }

    public function index(Request $request): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::PROFILES, Authorizer::RATE_LISTS);
        if ($refused !== null) {
            return $refused;
        }

        return $this->respond(fn () => ['profiles' => $this->profiles()->list(Authorizer::isAdministrator($request))]);
    }

    public function show(Request $request, string $key): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::PROFILES, Authorizer::RATE_LISTS);
        if ($refused !== null) {
            return $refused;
        }
        $version = $request->query('version');

        return $this->respond(fn () => $this->profiles()->show(
            $key,
            is_string($version) && ctype_digit($version) ? (int) $version : null,
        ));
    }

    public function store(Request $request): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::PROFILES);
        if ($refused !== null) {
            return $refused;
        }

        return $this->respond(fn () => $this->profiles()->create(
            self::text($request, 'key'),
            self::text($request, 'name'),
            self::object($request, 'definition'),
            $this->user(),
        ), 201);
    }

    public function rename(Request $request, string $key): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::PROFILES);
        if ($refused !== null) {
            return $refused;
        }

        return $this->respond(fn () => $this->profiles()->rename($key, self::text($request, 'name')));
    }

    public function archive(Request $request, string $key): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::PROFILES);
        if ($refused !== null) {
            return $refused;
        }
        $archived = $request->input('archived');
        // Anyone who manages profiles may delete one; getting it back is for an administrator.
        if ($archived === false && Authorizer::isAdministrator($request) === false) {
            return new JsonResponse(['refused' => 'forbidden'], 403);
        }

        return $this->respond(fn () => $this->profiles()->archive(
            $key,
            is_bool($archived) ? $archived : throw AdminRefused::invalid('field-invalid', [], 'archived'),
        ));
    }

    public function samples(Request $request): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::PROFILES);
        if ($refused !== null) {
            return $refused;
        }

        return new JsonResponse(['samples' => Samples::all()]);
    }

    /**
     * built_on is the version the editor opened and is required, so a save never overwrites a newer
     * version blindly. accept_stale lists the stale entries the person was shown and accepted.
     */
    public function update(Request $request, string $key): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::PROFILES);
        if ($refused !== null) {
            return $refused;
        }

        return $this->respond(function () use ($request, $key): array {
            $builtOn = self::builtOn($request);
            $accept  = $request->input('accept_stale', []);
            if (is_array($accept) === false) {
                throw AdminRefused::invalid('field-invalid', [], 'accept_stale');
            }

            return $this->profiles()->save(
                $key,
                self::object($request, 'definition'),
                $builtOn,
                array_values(array_filter($accept, 'is_string')),
                $this->user(),
            );
        });
    }

    public static function builtOn(Request $request): int
    {
        $builtOn = $request->input('built_on');
        if ($builtOn === null) {
            throw AdminRefused::invalid('field-required', [], 'built_on');
        }

        return is_int($builtOn) ? $builtOn : throw AdminRefused::invalid('field-invalid', [], 'built_on');
    }

    private function profiles(): Profiles
    {
        return new Profiles($this->company());
    }
}
