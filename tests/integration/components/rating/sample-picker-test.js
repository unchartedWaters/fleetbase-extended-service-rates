import { module, test } from 'qunit';
import { render, select } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { setupEngineRenderingTest } from 'dummy/tests/helpers/engine';

module('Integration | Component | rating/sample-picker', (hooks) => {
    setupEngineRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.samples = [
            { key: 'courier', name: 'Distance courier', description: 'Charges by distance with a fuel surcharge.', definition: { currency: 'USD' } },
            { key: 'flat', name: 'Flat rate', description: 'One price per order.', definition: { currency: 'USD' } },
        ];
        this.picked = [];
        this.pick = (sample) => this.picked.push(sample?.key ?? null);
    });

    test('starts blank, and a sample is described and handed back when chosen', async function (assert) {
        await render(hbs`<Rating::SamplePicker @samples={{this.samples}} @onPick={{this.pick}} />`);

        assert.dom('[data-test-sample-select]').hasValue('');
        assert.dom('[data-test-sample-description]').doesNotExist();

        await select('[data-test-sample-select]', 'courier');
        assert.dom('[data-test-sample-description]').includesText('fuel surcharge');

        await select('[data-test-sample-select]', '');
        assert.deepEqual(this.picked, ['courier', null]);
    });

    test('nothing is shown when there are no samples', async function (assert) {
        this.samples = [];
        await render(hbs`<Rating::SamplePicker @samples={{this.samples}} @onPick={{this.pick}} />`);

        assert.dom('[data-test-sample-picker]').doesNotExist();
    });
});
