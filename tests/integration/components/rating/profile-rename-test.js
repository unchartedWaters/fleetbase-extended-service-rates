import { module, test } from 'qunit';
import { render, click, fillIn } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { setupEngineRenderingTest } from 'dummy/tests/helpers/engine';

module('Integration | Component | rating/profile-rename', (hooks) => {
    setupEngineRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.saved = [];
        this.save = async (name) => this.saved.push(name);
    });

    test('a name is renamed in place, and the code stays', async function (assert) {
        await render(hbs`<Rating::ProfileRename @name="Main" @onSave={{this.save}} />`);

        assert.dom('[data-test-rename-input]').doesNotExist();
        await click('[data-test-rename]');
        assert.dom('[data-test-rename-input]').hasValue('Main');

        await fillIn('[data-test-rename-input]', 'Main courier');
        await click('[data-test-rename-save]');

        assert.deepEqual(this.saved, ['Main courier']);
        assert.dom('[data-test-rename-input]').doesNotExist();
    });

    test('a blank name cannot be saved, and cancel keeps the old one', async function (assert) {
        await render(hbs`<Rating::ProfileRename @name="Main" @onSave={{this.save}} />`);
        await click('[data-test-rename]');

        await fillIn('[data-test-rename-input]', '  ');
        assert.dom('[data-test-rename-save]').isDisabled();

        await click('[data-test-rename-cancel]');
        assert.dom('[data-test-rename-input]').doesNotExist();
        assert.deepEqual(this.saved, []);
    });

    test('a refusal is shown and the name stays open', async function (assert) {
        this.save = async () => Promise.reject({ refused: 'forbidden' });
        await render(hbs`<Rating::ProfileRename @name="Main" @onSave={{this.save}} />`);
        await click('[data-test-rename]');
        await fillIn('[data-test-rename-input]', 'Other');
        await click('[data-test-rename-save]');

        assert.dom('[data-test-rename-failure]').exists();
        assert.dom('[data-test-rename-input]').exists();
    });
});
