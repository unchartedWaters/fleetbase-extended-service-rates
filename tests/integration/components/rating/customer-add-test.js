import { module, test } from 'qunit';
import { render, click, fillIn, triggerKeyEvent } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { setupEngineRenderingTest } from 'dummy/tests/helpers/engine';

module('Integration | Component | rating/customer-add', (hooks) => {
    setupEngineRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.asked = [];
        this.added = [];
        this.search = async (text) => {
            this.asked.push(text);

            return {
                customers: [
                    { uuid: 'c1', name: 'Northwind', where: 'default', profile: null },
                    { uuid: 'c2', name: 'Harbor Labs', where: 'here', profile: 'main' },
                    { uuid: 'c3', name: 'Cedar Florist', where: 'other', profile: 'rush' },
                ],
            };
        };
        this.add = (uuid) => this.added.push(uuid);
    });

    test('a search lists customers with where each is now, and adds one', async function (assert) {
        await render(hbs`<Rating::CustomerAdd @onSearch={{this.search}} @onAdd={{this.add}} />`);

        assert.dom('[data-test-add-result]').doesNotExist();

        await fillIn('[data-test-add-search]', 'a');
        await click('[data-test-add-find]');

        assert.deepEqual(this.asked, ['a']);
        assert.dom('[data-test-add-result="c1"]').includesText('Northwind');
        assert.dom('[data-test-add-result="c1"]').includesText('company default');
        assert.dom('[data-test-add-result="c3"]').includesText('rush');
        assert.dom('[data-test-add-result="c2"] button').isDisabled();
        assert.dom('[data-test-add-result="c2"]').includesText('Already on this profile');

        await click('[data-test-add-result="c1"] button');
        await click('[data-test-add-result="c3"] button');

        assert.deepEqual(this.added, ['c1', 'c3']);
    });

    test('Enter searches, and nothing is found says so', async function (assert) {
        this.search = async () => ({ customers: [] });

        await render(hbs`<Rating::CustomerAdd @onSearch={{this.search}} @onAdd={{this.add}} />`);
        await fillIn('[data-test-add-search]', 'zzz');
        await triggerKeyEvent('[data-test-add-search]', 'keydown', 'Enter');

        assert.dom('[data-test-add-none]').exists();
    });
});
