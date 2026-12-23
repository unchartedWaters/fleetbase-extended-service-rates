import { module, test } from 'qunit';
import { render, fillIn, click, settled } from '@ember/test-helpers';
import Service from '@ember/service';
import { set } from '@ember/object';
import { hbs } from 'ember-cli-htmlbars';
import { setupEngineRenderingTest } from 'dummy/tests/helpers/engine';

const OPTIONS = {
    enabled: true,
    service_rates: [
        { key: 'std', name: 'Standard' },
        { key: 'exp', name: 'Express' },
    ],
    rows: [{ uuid: 'row-1', label: 'Calgary to Edmonton' }],
    attributes: [
        { key: 'pallets', label: 'Pallets', type: 'number', choices: [], unit: 'pl' },
        {
            key: 'level',
            label: 'Service level',
            type: 'choice',
            choices: [
                { key: 'std', label: 'Standard' },
                { key: 'rush', label: 'Rush' },
            ],
            unit: null,
        },
        { key: 'extra', label: 'Extra handling', type: 'boolean', choices: [], unit: null },
    ],
};

module('Integration | Component | order-form/extended-service-rates-inputs', (hooks) => {
    setupEngineRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.options = OPTIONS;
        this.calls = [];
        this.priceCalls = [];
        this.prices = {};
        const test = this;
        this.owner.register(
            'service:rating-api',
            class extends Service {
                async servicePrices(body) {
                    test.priceCalls.push(body);
                    if (test.priceError) {
                        throw test.priceError;
                    }

                    return { prices: test.prices };
                }

                async orderFormOptions(customer) {
                    test.calls.push(customer);
                    if (test.readError) {
                        const error = test.readError;
                        test.readError = test.readErrorOnce ? null : error;
                        throw error;
                    }

                    return test.options;
                }
            }
        );
        this.order = { meta: {}, customer_uuid: 'c1' };
    });

    test('renders nothing when the extension is disabled', async function (assert) {
        this.options = { enabled: false, service_rates: [], rows: [], attributes: [] };

        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);

        assert.dom('[data-test-esr-inputs]').doesNotExist();
        assert.strictEqual(this.order.meta.extended_service_rates, undefined);
    });

    test('writes the meta on change', async function (assert) {
        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);

        assert.deepEqual(this.calls, ['c1']);
        assert.dom('[data-test-esr-row]').exists();
        assert.deepEqual(this.order.meta.extended_service_rates, { service_rate: null, row: null, attributes: {}, customer: 'c1' }, 'the customer travels before a rate method is chosen');

        await fillIn('[data-test-esr-service-rate]', 'exp');
        await fillIn('[data-test-esr-row]', 'row-1');
        await fillIn('input[data-test-esr-attribute="pallets"]', '3');

        assert.deepEqual(this.order.meta.extended_service_rates, { service_rate: 'exp', row: 'row-1', attributes: { pallets: 3 }, customer: 'c1' });
    });

    test('a new customer or rate method asks Fleet-Ops for its quotes again, because Fleet-Ops does not', async function (assert) {
        const reasons = [];
        this.owner.register(
            'service:order-creation',
            class extends Service {
                on() {}
                off() {}
                requestServiceQuoteRefresh(reason) {
                    reasons.push([reason, this.test.order.meta.extended_service_rates?.customer]);
                }
                test = null;
            }
        );
        this.owner.lookup('service:order-creation').test = this;
        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);
        assert.deepEqual(reasons, [], 'not on first load');

        set(this.order, 'customer_uuid', 'c2');
        await settled();
        await fillIn('[data-test-esr-service-rate]', 'exp');
        await fillIn('[data-test-esr-row]', 'row-1');

        assert.deepEqual(reasons, [
            ['extended-service-rates.inputs.changed', 'c2'],
            ['extended-service-rates.inputs.changed', 'c2'],
        ]);
    });

    test('a company without the extension never has its quotes asked for again', async function (assert) {
        let asked = 0;
        this.owner.register(
            'service:order-creation',
            class extends Service {
                on() {}
                off() {}
                requestServiceQuoteRefresh() {
                    asked++;
                }
            }
        );
        this.options = { enabled: false, service_rates: [], rows: [], attributes: [] };

        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);
        set(this.order, 'customer_uuid', 'c2');
        await settled();

        assert.strictEqual(asked, 0);
    });

    test('the customer goes with the meta, because the quote request carries none of its own', async function (assert) {
        this.order = { meta: {}, customer: { uuid: 'c9' } };
        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);
        await fillIn('[data-test-esr-service-rate]', 'exp');

        assert.strictEqual(this.order.meta.extended_service_rates.customer, 'c9');

        this.order = { meta: {} };
        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);
        await fillIn('[data-test-esr-service-rate]', 'exp');

        assert.false('customer' in this.order.meta.extended_service_rates, 'no customer chosen yet');
    });

    test('shows nothing when there is nothing to choose, and still sends the only rate method', async function (assert) {
        this.options = { enabled: true, service_rates: [{ key: 'std', name: 'Standard' }], rows: [], attributes: [] };

        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);

        assert.dom('[data-test-esr-inputs]').doesNotExist();
        assert.deepEqual(this.order.meta.extended_service_rates, { service_rate: 'std', row: null, attributes: {}, customer: 'c1' });
    });

    test('has a heading and a plain name for the row picker', async function (assert) {
        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);

        assert.dom('[data-test-esr-heading]').hasText('Extended Service Rates');
        assert.dom('label[for="esr-row"]').hasText('Rate list row');
    });

    test('services are drawn together under their own heading and are sent like other attributes', async function (assert) {
        this.options = {
            ...OPTIONS,
            attributes: [...OPTIONS.attributes, { key: 'rush', label: 'Rush handling', type: 'boolean', choices: [], unit: null, service: true }],
        };

        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);

        assert.dom('[data-test-esr-services]').exists();
        assert.dom('[data-test-esr-services] [data-test-esr-attribute="rush"]').exists();
        assert.dom('[data-test-esr-service-price="rush"]').doesNotExist('no price when the server has none');
        assert.dom('[data-test-esr-services] [data-test-esr-attribute="extra"]').doesNotExist();

        await fillIn('[data-test-esr-service-rate]', 'exp');
        await click('[data-test-esr-attribute="rush"]');
        assert.deepEqual(this.order.meta.extended_service_rates.attributes, { rush: true });
    });

    test('a service shows what it adds to this order, asked of the server with the order', async function (assert) {
        this.options = {
            ...OPTIONS,
            attributes: [
                { key: 'rush', label: 'Rush handling', type: 'boolean', choices: [], unit: null, service: true },
                { key: 'sign', label: 'Signature', type: 'boolean', choices: [], unit: null, service: true },
            ],
        };
        this.prices = { rush: { amount: 1776, currency: 'USD' }, sign: null };
        this.order = { meta: {}, customer_uuid: 'c1', scheduled_at: '2027-01-01T10:00', route: { summary: { totalDistance: 5000 } } };

        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);
        await fillIn('[data-test-esr-service-rate]', 'exp');
        await click('[data-test-esr-attribute="sign"]');

        assert.dom('[data-test-esr-service-price="rush"]').hasText('+$17.76');
        assert.dom('[data-test-esr-service-price="sign"]').doesNotExist();
        const last = this.priceCalls[this.priceCalls.length - 1];
        assert.deepEqual(last.meta.extended_service_rates, { service_rate: 'exp', row: null, attributes: { sign: true }, customer: 'c1' });
        assert.strictEqual(last.distance, 5000);
        assert.strictEqual(last.scheduled_at, '2027-01-01T10:00');
        assert.deepEqual(last.payload.entities, []);
    });

    test('a failed price request leaves the services without prices and without an error', async function (assert) {
        this.options = { ...OPTIONS, attributes: [{ key: 'rush', label: 'Rush handling', type: 'boolean', choices: [], unit: null, service: true }] };
        this.priceError = { refused: 'error' };

        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);
        await fillIn('[data-test-esr-service-rate]', 'exp');

        assert.dom('[data-test-esr-service-price]').doesNotExist();
        assert.dom('[data-test-esr-inputs-failure]').doesNotExist();
    });

    test('no prices are asked for when the profile offers no services', async function (assert) {
        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);
        await fillIn('[data-test-esr-service-rate]', 'exp');

        assert.deepEqual(this.priceCalls, []);
    });

    test('without services there is no services heading', async function (assert) {
        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);

        assert.dom('[data-test-esr-services]').doesNotExist();
    });

    test('a choice is a select, a yes or no is a checkbox, a number shows its unit', async function (assert) {
        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);

        assert.dom('select[data-test-esr-attribute="level"] option').exists({ count: 3 }, 'a blank option and two choices');
        assert.dom('input[type="checkbox"][data-test-esr-attribute="extra"]').exists();
        assert.dom('[data-test-esr-attribute-unit="pallets"]').hasText('pl');

        await fillIn('[data-test-esr-service-rate]', 'exp');
        await fillIn('select[data-test-esr-attribute="level"]', 'rush');
        await click('[data-test-esr-attribute="extra"]');
        assert.deepEqual(this.order.meta.extended_service_rates.attributes, { level: 'rush', extra: true });

        await click('[data-test-esr-attribute="extra"]');
        await fillIn('select[data-test-esr-attribute="level"]', '');
        assert.deepEqual(this.order.meta.extended_service_rates.attributes, {}, 'unset values are not sent');
    });

    test('the rate method hint is calm until the user has touched the field', async function (assert) {
        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);

        assert.dom('[data-test-esr-service-rate-required]').exists();
        assert.dom('[data-test-esr-service-rate-required]').doesNotHaveAttribute('role', 'alert');

        await fillIn('[data-test-esr-service-rate]', 'exp');
        await fillIn('[data-test-esr-service-rate]', '');

        assert.dom('[data-test-esr-service-rate-required]').hasAttribute('role', 'alert');
    });

    test('blocks saving until one of several service rates is chosen', async function (assert) {
        const rules = {};
        this.owner.register(
            'service:order-creation',
            class extends Service {
                setOrderValidationRule(key, fn) {
                    rules[key] = fn;
                }
                clearOrderValidationRule(key) {
                    delete rules[key];
                }
            }
        );

        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);

        assert.dom('[data-test-esr-service-rate-required]').exists();
        assert.false(rules['extended-service-rates'](this.order), 'save is blocked');

        await fillIn('[data-test-esr-service-rate]', 'exp');

        assert.dom('[data-test-esr-service-rate-required]').doesNotExist();
        assert.true(rules['extended-service-rates'](this.order), 'save is allowed');
    });

    test('does not warn or block with one rate or with pricing off', async function (assert) {
        this.options = { ...OPTIONS, service_rates: [OPTIONS.service_rates[0]] };
        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);
        assert.dom('[data-test-esr-service-rate-required]').doesNotExist();
    });

    test('a single service rate is chosen and its select is hidden', async function (assert) {
        this.options = { ...OPTIONS, service_rates: [OPTIONS.service_rates[0]], rows: [] };

        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);

        assert.dom('[data-test-esr-service-rate]').doesNotExist();
        assert.dom('[data-test-esr-row]').doesNotExist();
        assert.deepEqual(this.order.meta.extended_service_rates, { service_rate: 'std', row: null, attributes: {}, customer: 'c1' });
    });

    test('clears the meta when the panel becomes disabled', async function (assert) {
        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);
        await fillIn('[data-test-esr-service-rate]', 'std');
        assert.ok(this.order.meta.extended_service_rates);

        this.options = { enabled: false, service_rates: [], rows: [], attributes: [] };
        set(this.order, 'customer_uuid', 'c2');
        await settled();

        assert.deepEqual(this.calls, ['c1', 'c2'], 'the options are asked for again when the customer changes');
        assert.dom('[data-test-esr-inputs]').doesNotExist();
        assert.strictEqual(this.order.meta.extended_service_rates, undefined);
    });

    test('a failed request shows the reason and trying again loads the panel', async function (assert) {
        this.readError = { refused: 'error', message: 'offline' };
        this.readErrorOnce = true;

        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);

        assert.dom('[data-test-esr-inputs-failure]').includesText('offline');
        assert.dom('[data-test-esr-inputs]').doesNotExist();

        await click('[data-test-esr-inputs-reload]');

        assert.dom('[data-test-esr-inputs-failure]').doesNotExist();
        assert.dom('[data-test-esr-inputs]').exists();
    });

    test('a user without permission sees no panel, not an error', async function (assert) {
        this.readError = { refused: 'forbidden' };

        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);

        assert.dom('[data-test-esr-inputs-failure]').doesNotExist();
        assert.dom('[data-test-esr-inputs]').doesNotExist();
    });
});
