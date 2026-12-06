import { module, test } from 'qunit';
import { render, click } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { setupEngineRenderingTest } from 'dummy/tests/helpers/engine';

module('Integration | Component | rating/profile-delete', (hooks) => {
    setupEngineRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.deleted = [];
        this.remove = async () => this.deleted.push(true);
    });

    test('deleting is confirmed first, and says history is kept', async function (assert) {
        await render(hbs`<Rating::ProfileDelete @name="Main" @onDelete={{this.remove}} />`);

        assert.dom('[data-test-delete-confirm]').doesNotExist();
        await click('[data-test-delete]');
        assert.dom('[data-test-delete-confirm]').includesText('Main');
        assert.dom('[data-test-delete-confirm]').includesText('restore');
        assert.deepEqual(this.deleted, []);

        await click('[data-test-delete-yes]');

        assert.deepEqual(this.deleted, [true]);
    });

    test('cancel keeps the profile', async function (assert) {
        await render(hbs`<Rating::ProfileDelete @name="Main" @onDelete={{this.remove}} />`);
        await click('[data-test-delete]');
        await click('[data-test-delete-no]');

        assert.dom('[data-test-delete-confirm]').doesNotExist();
        assert.deepEqual(this.deleted, []);
    });

    test('a refusal is shown in words and the profile stays', async function (assert) {
        this.remove = async () => Promise.reject({ refused: 'invalid', problems: [{ key: 'extended-service-rates.store.profile-in-use', params: { count: 2 } }] });
        await render(hbs`<Rating::ProfileDelete @name="Main" @onDelete={{this.remove}} />`);
        await click('[data-test-delete]');
        await click('[data-test-delete-yes]');

        assert.dom('[data-test-delete-failure]').includesText('2 customers are on this profile');
    });
});
