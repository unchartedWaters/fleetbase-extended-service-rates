import { module, test } from 'qunit';
import { render, click } from '@ember/test-helpers';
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
});
