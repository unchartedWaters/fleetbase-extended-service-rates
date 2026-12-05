import { module, test } from 'qunit';
import { render, click, fillIn } from '@ember/test-helpers';
import Service from '@ember/service';
import { hbs } from 'ember-cli-htmlbars';
import { setupEngineRenderingTest, fixture } from 'dummy/tests/helpers/engine';

module('Integration | Component | rating/customer-details', (hooks) => {
    setupEngineRenderingTest(hooks);

    test("each override is shown in its unit next to the profile's value", async function (assert) {
        this.customer = fixture('customer');

        await render(hbs`<Rating::CustomerDetails @customer={{this.customer}} />`);

        assert.dom('[data-test-override="subtotal_fees.percent.percentage"] [data-test-value]').hasText('9%');
        assert.dom('[data-test-override="subtotal_fees.percent.percentage"] [data-test-default]').hasText('11%');
        assert.dom('[data-test-override="fees.heavy.minimum"] [data-test-value]').hasText('$5.00');
        assert.dom('[data-test-override="fees.heavy.minimum"] [data-test-default]').hasText('Not set');
    });

    test('an override is named in words, with the code path kept as a tooltip', async function (assert) {
        this.customer = fixture('customer');

        await render(hbs`<Rating::CustomerDetails @customer={{this.customer}} />`);

        assert.dom('[data-test-override="subtotal_fees.percent.percentage"] [data-test-override-name]').hasText('subtotal fees › percent › percentage');
        assert.dom('[data-test-override="subtotal_fees.percent.percentage"] [data-test-override-name]').hasAttribute('title', 'subtotal_fees.percent.percentage');
    });

    test('the page does not talk about loaders', async function (assert) {
        this.customer = fixture('customer');

        await render(hbs`<Rating::CustomerDetails @customer={{this.customer}} />`);

        assert.dom(this.element).doesNotIncludeText('loader');
    });

    test('a customer on the default profile says so and has no profile', async function (assert) {
        this.customer = { ...fixture('customer'), uses_default: true, profile: null, overrides: [], rate_lists: [] };

        await render(hbs`<Rating::CustomerDetails @customer={{this.customer}} />`);

        assert.dom('[data-test-uses-default]').includesText('Default profile');
    });

    test('a dated change in effect is shown with its date', async function (assert) {
        this.customer = fixture('customer');
        this.customer.overrides[1].change = { value: 1300, effective_from: '2026-12-01' };

        await render(hbs`<Rating::CustomerDetails @customer={{this.customer}} />`);

        assert.dom('[data-test-override="subtotal_fees.percent.percentage"] [data-test-change]').hasText('13% from 2026-12-01');
    });

    test('rate lists show their rows, with money in the profile currency', async function (assert) {
        this.customer = fixture('customer');

        await render(hbs`<Rating::CustomerDetails @customer={{this.customer}} />`);

        assert.dom('[data-test-rate-list]').exists({ count: 1 });
        assert.dom('[data-test-rate-list] [data-test-rate-list-label]').hasText('Main');
        assert.dom('[data-test-row]').exists({ count: 2 });
        assert.dom('[data-test-row="R1"]').includesText('R1');
        assert.dom('[data-test-row="R1"] [data-test-column="first"]').hasText('$27.00', 'a money column in dollars');
        assert.dom('[data-test-row="R1"] [data-test-column="code"]').hasText('R1');
    });

    test('a stale customer and a stale row show their problems', async function (assert) {
        this.customer = fixture('customer');
        this.customer.problems = [{ path: 'fees.heavy.minimum', key: 'extended-service-rates.profile.unknown-override', params: { path: 'fees.heavy.minimum' } }];
        this.customer.rate_lists[0].rows[1].problems = [{ path: 'values.first', key: 'extended-service-rates.store.row-missing-value', params: { column: 'first' } }];

        await render(hbs`<Rating::CustomerDetails @customer={{this.customer}} />`);

        assert.dom('[data-test-customer-problems]').includesText('fees.heavy.minimum');
        assert.dom('[data-test-row="R2"] [data-test-problems]').includesText('The row needs a value for first.');
    });

    test('each rate list has a grid for each rate structure, and a rate list is added by name', async function (assert) {
        const calls = [];
        this.owner.register(
            'service:rating-api',
            class extends Service {
                segment(value) {
                    return value;
                }
                async put(path, data) {
                    calls.push({ path, data });

                    return { rows: 0, token: 't' };
                }
            }
        );
        this.customer = fixture('customer');
        this.customer.profile.tables = [{ key: 'rows', row_key: ['code'], columns: [{ key: 'code', name: null, type: 'text', required: true }] }];
        this.changed = 0;
        this.onChanged = () => this.changed++;

        await render(hbs`<Rating::CustomerDetails @customer={{this.customer}} @onChanged={{this.onChanged}} />`);

        assert.dom('[data-test-rate-list] [data-test-grid="rows"]').exists();

        await fillIn('[data-test-new-rate-list]', ' North ');
        await click('[data-test-add-rate-list]');

        assert.deepEqual(calls, [{ path: `admin/rate-lists/${this.customer.uuid}/rows`, data: { rate_list: 'North', table: 'rows', rows: [], replace: true } }]);
        assert.strictEqual(this.changed, 1);
    });

    test("a row's cells are headed by the profile's column names, and a refused new rate list says why", async function (assert) {
        this.owner.register(
            'service:rating-api',
            class extends Service {
                segment(value) {
                    return value;
                }
                async put() {
                    throw { refused: 'forbidden' };
                }
            }
        );
        this.customer = fixture('customer');
        this.customer.profile.tables[0].columns[0].name = 'Route code';

        await render(hbs`<Rating::CustomerDetails @customer={{this.customer}} />`);

        assert.dom('[data-test-row="R1"] [data-test-column="code"]').hasText('R1');
        assert.dom('[data-test-row="R1"]').includesText('Route code');

        await fillIn('[data-test-new-rate-list]', 'North');
        await click('[data-test-add-rate-list]');

        assert.dom('[data-test-rate-list-refusal]').includesText("don't have permission");
    });
});
