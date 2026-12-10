import { module, test } from 'qunit';
import { render, click, fillIn } from '@ember/test-helpers';
import Service from '@ember/service';
import { hbs } from 'ember-cli-htmlbars';
import { setupEngineRenderingTest } from 'dummy/tests/helpers/engine';

const FAILED = { status: 'failed', quote: null, problem: { key: 'extended-service-rates.order.rating-error', params: {} }, profile: null };
const LINES = [
    { name: 'Route delivery', code: 'ROUTE', amount: 10000 },
    { name: 'Fuel surcharge', code: 'FUEL', amount: 2550 },
];
const PRICED = { status: 'priced', quote: { uuid: 'q1', amount: 12550, currency: 'USD', lines: LINES }, problem: null, profile: { key: 'std', version: 3 } };

module('Integration | Component | order-details/extended-service-rates-rating', (hooks) => {
    setupEngineRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.answer = { status: 'none', quote: null, problem: null, profile: null };
        this.retryAnswer = PRICED;
        this.calls = [];
        this.chargeCalls = [];
        this.charges = { charges: [], offered: [] };
        const test = this;
        this.owner.register(
            'service:rating-api',
            class extends Service {
                async orderRating(id) {
                    test.calls.push(['get', id]);
                    if (test.readError) {
                        const error = test.readError;
                        test.readError = test.readErrorOnce ? null : error;
                        throw error;
                    }

                    return test.answer;
                }

                async orderCharges(id) {
                    test.chargeCalls.push(['list', id]);

                    return test.charges;
                }

                async addOrderCharge(id, body) {
                    test.chargeCalls.push(['add', id, body]);
                    if (test.addError) {
                        throw test.addError;
                    }

                    return {};
                }

                async removeCharge(uuid) {
                    test.chargeCalls.push(['remove', uuid]);
                }

                async retryOrderRating(id) {
                    test.calls.push(['retry', id]);

                    return test.retryAnswer;
                }
            }
        );
        this.order = { id: 'order_1', uuid: 'uuid-1' };
    });

    test('renders nothing when the order has no rating', async function (assert) {
        await render(hbs`<OrderDetails::ExtendedServiceRatesRating @resource={{this.order}} />`);

        assert.deepEqual(this.calls, [['get', 'uuid-1']]);
        assert.dom('[data-test-esr-rating]').doesNotExist();
    });

    test('a priced order shows the total and the profile', async function (assert) {
        this.answer = PRICED;

        await render(hbs`<OrderDetails::ExtendedServiceRatesRating @resource={{this.order}} />`);

        assert.dom('[data-test-esr-rating-total]').includesText('$125.50');
        assert.dom('[data-test-esr-rating-profile]').includesText('std').includesText('3');
        assert.dom('[data-test-esr-rating-retry]').doesNotExist();
    });

    test('a priced order lists its lines, and an order without lines lists none', async function (assert) {
        this.answer = PRICED;

        await render(hbs`<OrderDetails::ExtendedServiceRatesRating @resource={{this.order}} />`);

        assert.dom('[data-test-esr-rating-line]').exists({ count: 2 });
        assert.dom('[data-test-esr-rating-line="0"]').includesText('Route delivery').includesText('$100.00');
        assert.dom('[data-test-esr-rating-line="1"]').includesText('Fuel surcharge').includesText('$25.50');

        this.answer = { ...PRICED, quote: { ...PRICED.quote, lines: [] } };
        await render(hbs`<OrderDetails::ExtendedServiceRatesRating @resource={{this.order}} />`);
        assert.dom('[data-test-esr-rating-line]').doesNotExist();
        assert.dom('[data-test-esr-rating-total]').exists();
    });

    test('a failed order shows the message and retry prices it again', async function (assert) {
        this.answer = FAILED;

        await render(hbs`<OrderDetails::ExtendedServiceRatesRating @resource={{this.order}} />`);

        assert.dom('[data-test-esr-rating-message]').includesText('could not be priced');
        await click('[data-test-esr-rating-retry]');

        assert.deepEqual(this.calls, [
            ['get', 'uuid-1'],
            ['retry', 'uuid-1'],
        ]);
        assert.dom('[data-test-esr-rating-total]').includesText('$125.50');
        assert.dom('[data-test-esr-rating-retry]').doesNotExist();
    });

    test('a skipped order offers retry only when rating is off or no profile is chosen', async function (assert) {
        this.answer = { status: 'skipped', quote: null, problem: { key: 'extended-service-rates.order-rating.no-profile', params: {} }, profile: null };
        await render(hbs`<OrderDetails::ExtendedServiceRatesRating @resource={{this.order}} />`);
        assert.dom('[data-test-esr-rating-retry]').exists();

        this.answer = { status: 'skipped', quote: null, problem: { key: 'extended-service-rates.order-rating.already-purchased', params: {} }, profile: null };
        await render(hbs`<OrderDetails::ExtendedServiceRatesRating @resource={{this.order}} />`);
        assert.dom('[data-test-esr-rating-message]').exists();
        assert.dom('[data-test-esr-rating-retry]').doesNotExist();
    });

    test('a refused retry shows the refusal', async function (assert) {
        this.answer = FAILED;
        this.retryAnswer = Promise.reject({ refused: 'forbidden' });
        this.retryAnswer.catch(() => {});

        await render(hbs`<OrderDetails::ExtendedServiceRatesRating @resource={{this.order}} />`);
        await click('[data-test-esr-rating-retry]');

        assert.dom('[data-test-esr-rating-refusal]').exists();
        assert.dom('[data-test-esr-rating-retry]').exists();
    });

    test('a failed read shows the reason and reading again recovers', async function (assert) {
        this.readError = { refused: 'error', message: 'offline' };
        this.readErrorOnce = true;
        this.answer = PRICED;

        await render(hbs`<OrderDetails::ExtendedServiceRatesRating @resource={{this.order}} />`);

        assert.dom('[data-test-esr-rating-failure]').includesText('offline');

        await click('[data-test-esr-rating-reload]');

        assert.dom('[data-test-esr-rating-failure]').doesNotExist();
        assert.dom('[data-test-esr-rating-total]').exists();
    });

    test('a user without permission sees no card, not an error', async function (assert) {
        this.readError = { refused: 'forbidden' };

        await render(hbs`<OrderDetails::ExtendedServiceRatesRating @resource={{this.order}} />`);

        assert.dom('[data-test-esr-rating]').doesNotExist();
    });

    module('charges', (hooks) => {
        const HOURLY = { key: 'wait', name: 'Waiting time', quantity: { unit: 'h', step: '0.25', maximum: '24' }, entered: null };
        const ENTERED = { key: 'fee', name: 'Special fee', quantity: null, entered: { minimum: 800, maximum: 15000 } };
        const CHARGE = { uuid: 'c1', charge_key: 'wait', line_name: 'Waiting time', quantity: '1.5', amount: 4500, invoice_uuid: null, state: 'active' };

        hooks.beforeEach(function () {
            this.answer = PRICED;
        });

        test('nothing is offered and nothing added: no charges section', async function (assert) {
            await render(hbs`<OrderDetails::ExtendedServiceRatesRating @resource={{this.order}} />`);

            assert.deepEqual(this.chargeCalls, [['list', 'uuid-1']]);
            assert.dom('[data-test-esr-charges]').doesNotExist();
        });

        test('added charges are listed, and a billed one cannot be removed', async function (assert) {
            this.charges = { charges: [CHARGE, { ...CHARGE, uuid: 'c2', amount: 1000, invoice_uuid: 'inv-1' }, { ...CHARGE, uuid: 'c3', state: 'removed' }], offered: [HOURLY] };

            await render(hbs`<OrderDetails::ExtendedServiceRatesRating @resource={{this.order}} />`);

            assert.dom('[data-test-esr-charge]').exists({ count: 2 });
            assert.dom('[data-test-esr-charge="c1"]').includesText('Waiting time').includesText('$45.00');
            assert.dom('[data-test-esr-charge-remove="c1"]').exists();
            assert.dom('[data-test-esr-charge="c2"]').includesText('$10.00');
            assert.dom('[data-test-esr-charge-billed="c2"]').exists();
            assert.dom('[data-test-esr-charge-remove="c2"]').doesNotExist();
        });

        test('adding a charge with a quantity sends it and reloads the list', async function (assert) {
            this.charges = { charges: [], offered: [HOURLY, ENTERED] };

            await render(hbs`<OrderDetails::ExtendedServiceRatesRating @resource={{this.order}} />`);
            await fillIn('[data-test-esr-charge-choice]', 'wait');
            assert.dom('[data-test-esr-charge-quantity]').exists();
            assert.dom('[data-test-esr-charge-amount]').doesNotExist();
            await fillIn('[data-test-esr-charge-quantity]', '1.5');
            await fillIn('[data-test-esr-charge-note]', 'Gate was locked');
            await click('[data-test-esr-charge-add]');

            assert.deepEqual(this.chargeCalls, [
                ['list', 'uuid-1'],
                ['add', 'uuid-1', { charge_key: 'wait', quantity: '1.5', note: 'Gate was locked' }],
                ['list', 'uuid-1'],
            ]);
        });

        test('an entered charge sends its amount in minor units', async function (assert) {
            this.charges = { charges: [], offered: [HOURLY, ENTERED] };

            await render(hbs`<OrderDetails::ExtendedServiceRatesRating @resource={{this.order}} />`);
            await fillIn('[data-test-esr-charge-choice]', 'fee');
            assert.dom('[data-test-esr-charge-quantity]').doesNotExist();
            await fillIn('[data-test-esr-charge-amount]', '12.50');
            await click('[data-test-esr-charge-add]');

            assert.deepEqual(this.chargeCalls[1], ['add', 'uuid-1', { charge_key: 'fee', amount: 1250 }]);
        });

        test('a refused add shows the refusal and keeps the form', async function (assert) {
            this.charges = { charges: [], offered: [HOURLY] };
            this.addError = { refused: 'error', message: 'Too much' };

            await render(hbs`<OrderDetails::ExtendedServiceRatesRating @resource={{this.order}} />`);
            await fillIn('[data-test-esr-charge-choice]', 'wait');
            await fillIn('[data-test-esr-charge-quantity]', '99');
            await click('[data-test-esr-charge-add]');

            assert.dom('[data-test-esr-charge-refusal]').includesText('Too much');
            assert.dom('[data-test-esr-charge-quantity]').hasValue('99');
        });

        test('removing a charge asks the server and reloads', async function (assert) {
            this.charges = { charges: [CHARGE], offered: [HOURLY] };

            await render(hbs`<OrderDetails::ExtendedServiceRatesRating @resource={{this.order}} />`);
            await click('[data-test-esr-charge-remove="c1"]');

            assert.deepEqual(this.chargeCalls, [
                ['list', 'uuid-1'],
                ['remove', 'c1'],
                ['list', 'uuid-1'],
            ]);
        });

        test('a user who may not manage charges sees no charges section', async function (assert) {
            this.charges = Promise.reject({ refused: 'forbidden' });
            this.charges.catch(() => {});

            await render(hbs`<OrderDetails::ExtendedServiceRatesRating @resource={{this.order}} />`);

            assert.dom('[data-test-esr-charges]').doesNotExist();
            assert.dom('[data-test-esr-rating-total]').exists();
        });
    });
});
