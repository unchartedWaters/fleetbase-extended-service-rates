<?php

use Illuminate\Support\Facades\Route;

/*
| The console's endpoints, under /extended-service-rates/int/v1, behind Fleetbase's console session.
| Fleetbase checks no permissions for these controllers, so each action asks Authorizer first.
*/
Route::prefix('extended-service-rates/int/v1')
    ->namespace('Fleetbase\ExtendedServiceRates\Http\Controllers\Internal\v1')
    ->middleware(['fleetbase.protected'])
    ->group(function (Illuminate\Routing\Router $router) {
        $router->get('admin/form', 'ProfileController@form');
        $router->get('admin/holiday-calendars', 'HolidayCalendarController@index');
        $router->get('admin/holiday-calendars/{country}', 'HolidayCalendarController@show');
        $router->get('admin/settings', 'SettingsController@show');
        $router->put('admin/settings', 'SettingsController@update');
        $router->get('admin/order-form-options', 'SettingsController@orderFormOptions');
        $router->post('admin/order-form/service-prices', 'SettingsController@servicePrices');
        $router->get('admin/profiles', 'ProfileController@index');
        $router->post('admin/profiles', 'ProfileController@store');
        $router->get('admin/profiles/{key}', 'ProfileController@show');
        $router->put('admin/profiles/{key}', 'ProfileController@update');
        $router->put('admin/profiles/{key}/name', 'ProfileController@rename');
        $router->put('admin/profiles/{key}/archived', 'ProfileController@archive');
        $router->get('admin/samples', 'ProfileController@samples');
        $router->put('admin/customers/{customer}', 'CustomerController@save');
        $router->get('admin/contacts', 'CustomerController@contacts');
        $router->get('admin/rate-lists', 'CustomerController@index');
        $router->get('admin/rate-lists/{uuid}', 'CustomerController@show');
        $router->put('admin/rate-lists/{uuid}/rows', 'CustomerController@saveRows');
        $router->post('admin/rate-lists/{uuid}/import', 'CustomerController@importRows');
        $router->get('admin/rate-lists/{uuid}/export', 'CustomerController@exportRows');
        $router->get('admin/dated-changes', 'DatedChangeController@index');
        $router->post('admin/dated-changes', 'DatedChangeController@store');
        $router->delete('admin/dated-changes/{uuid}', 'DatedChangeController@destroy');
        $router->get('admin/orders/{order}/manual-charges', 'ManualChargeController@index');
        $router->post('admin/orders/{order}/manual-charges', 'ManualChargeController@store');
        $router->get('admin/orders/{order}/rating', 'OrderRatingController@show');
        $router->post('admin/orders/{order}/rating', 'OrderRatingController@retry');
        $router->delete('admin/manual-charges/{uuid}', 'ManualChargeController@destroy');
        $router->post('admin/preview', 'PreviewController@preview');
    });
