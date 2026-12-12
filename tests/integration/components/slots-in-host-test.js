import { module, test } from 'qunit';
import { render } from '@ember/test-helpers';
import Service from '@ember/service';
import { hbs } from 'ember-cli-htmlbars';
import { setupRenderingTest } from 'dummy/tests/helpers';

// Fleet-Ops renders these two components in its own pages, so they get the host's container: none of
// the engine's services, helpers or components. This test registers nothing of the engine's (unlike
// setupEngineRenderingTest) and gives the host only a `fetch`, which is what the console has.
module('Integration | Component | slots rendered in the host', (hooks) => {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        // The console resolves each slot component from the engine and renders the class; these two are all that is registered.
        for (const name of ['order-form/extended-service-rates-inputs', 'order-details/extended-service-rates-rating']) {
            this.owner.register(`component:${name}`, window.require(`@unchartedwaters/extended-service-rates-engine/components/${name}`).default);
        }
        this.paths = [];
        const test = this;
        this.owner.register(
            'service:fetch',
            class extends Service {
                async get(path) {
                    test.paths.push(path);
                    if (test.failure) {
                        throw test.failure;
                    }

                    return path.endsWith('/rating')
                        ? { status: 'priced', quote: { uuid: 'q1', amount: 12550, currency: 'USD' }, problem: null, profile: { key: 'std', version: 3 } }
                        : test.options;
                }
            }
        );
        this.order = { meta: {} };
        this.resource = { uuid: 'u1' };
        this.options = {
            enabled: true,
            rating_methods: [
                { key: 'std', name: 'Standard' },
                { key: 'exp', name: 'Express' },
            ],
            rows: [],
            attributes: [],
        };
    });

    test('the order form inputs load and show the service rates', async function (assert) {
        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);

        assert.deepEqual(this.paths, ['admin/order-form-options']);
        assert.dom('[data-test-esr-service-rate] option').exists({ count: 3 });
        assert.dom('[data-test-esr-service-rate-required]').exists();
    });

    test('the order form inputs show a failed request in words', async function (assert) {
        this.failure = { refused: 'error', message: 'offline' };

        await render(hbs`<OrderForm::ExtendedServiceRatesInputs @order={{this.order}} />`);

        assert.dom('[data-test-esr-inputs-failure]').includesText('offline');
    });

    test('the order rating card shows the total', async function (assert) {
        await render(hbs`<OrderDetails::ExtendedServiceRatesRating @resource={{this.resource}} />`);

        assert.dom('[data-test-esr-rating-total]').includesText('$125.50');
    });
});
