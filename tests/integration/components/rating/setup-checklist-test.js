import { module, test } from 'qunit';
import { render } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { setupEngineRenderingTest } from 'dummy/tests/helpers/engine';

module('Integration | Component | rating/setup-checklist', (hooks) => {
    setupEngineRenderingTest(hooks);

    const render3 = (context, profiles, settings) => {
        context.profiles = profiles;
        context.settings = settings;

        return render(hbs`<Rating::SetupChecklist @profiles={{this.profiles}} @settings={{this.settings}} />`);
    };

    test('a company with nothing set up sees all three steps open', async function (assert) {
        await render3(this, [], { default_profile: null, order_rating_enabled: false });

        assert.dom('[data-test-step]').exists({ count: 3 });
        assert.dom('[data-test-step][data-done="true"]').doesNotExist();
    });

    test('each step is ticked as it is done', async function (assert) {
        await render3(this, [{ key: 'main' }], { default_profile: 'main', order_rating_enabled: false });

        assert.dom('[data-test-step="profile"]').hasAttribute('data-done', 'true');
        assert.dom('[data-test-step="default"]').hasAttribute('data-done', 'true');
        assert.dom('[data-test-step="pricing"]').hasAttribute('data-done', 'false');
    });

    test('automatic pricing without a default profile is not done', async function (assert) {
        await render3(this, [{ key: 'main' }], { default_profile: null, order_rating_enabled: true });

        assert.dom('[data-test-step="pricing"]').hasAttribute('data-done', 'false');
    });

    test('nothing is shown once everything is set up', async function (assert) {
        await render3(this, [{ key: 'main' }], { default_profile: 'main', order_rating_enabled: true });

        assert.dom('[data-test-checklist]').doesNotExist();
    });
});
