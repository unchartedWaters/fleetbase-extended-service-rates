import { module, test } from 'qunit';
import { render, click } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { setupEngineRenderingTest, fixture } from 'dummy/tests/helpers/engine';

module('Integration | Component | rating/profiles-list', (hooks) => {
    setupEngineRenderingTest(hooks);

    test('each profile shows its version, who saved it and its customers', async function (assert) {
        this.profiles = fixture('profiles').profiles;
        this.opened = [];
        this.open = (key) => this.opened.push(key);

        await render(hbs`<Rating::ProfilesList @profiles={{this.profiles}} @onOpen={{this.open}} />`);

        assert.dom('[data-test-profile="main"]').includesText('Main');
        assert.dom('[data-test-profile="main"]').includesText('USD');
        assert.dom('[data-test-profile="main"] [data-test-version]').hasText('2');
        assert.dom('[data-test-profile="main"] [data-test-saved-by]').hasText('User a');
        assert.dom('[data-test-profile="main"] [data-test-customers]').hasText('2');

        await click('[data-test-profile="main"] [data-test-open]');

        assert.deepEqual(this.opened, ['main']);
    });

    test('the default profile is marked', async function (assert) {
        this.profiles = fixture('profiles').profiles;

        await render(hbs`<Rating::ProfilesList @profiles={{this.profiles}} @defaultKey="main" />`);

        assert.dom('[data-test-profile="main"] [data-test-default-badge]').hasText('Default');
        assert.dom('[data-test-default-badge]').exists({ count: 1 });
    });

    test('with no profiles it says how to start', async function (assert) {
        this.profiles = [];

        await render(hbs`<Rating::ProfilesList @profiles={{this.profiles}} />`);

        assert.dom('[data-test-empty]').hasText('No profiles yet. Create one to start rating orders.');
    });

    test('the page says prices are before tax, which a QuickBooks sync adds to Ledger invoices', async function (assert) {
        for (const profiles of [fixture('profiles').profiles, []]) {
            this.profiles = profiles;

            await render(hbs`<Rating::ProfilesList @profiles={{this.profiles}} />`);

            assert.dom('[data-test-tax-notice]').includesText('Prices here are before tax');
            assert.dom('[data-test-tax-notice]').includesText('invoices sync both ways, QuickBooks is Primary and works out the tax');
            assert.dom('[data-test-tax-notice]').includesText('the next QuickBooks sync copies the tax QuickBooks charges');
            assert.dom('[data-test-tax-notice]').includesText('Check that a Ledger invoice shows tax before sending a customer its public link');
            assert.dom('[data-test-tax-notice]').includesText('payment gateway');
            assert.dom('[data-test-tax-notice]').doesNotIncludeText('show totals without tax');
        }
    });

    test('deleted profiles are kept apart, and one can be restored', async function (assert) {
        this.profiles = fixture('profiles').profiles;
        this.removed = [{ ...this.profiles[0], key: 'old', name: 'Old rates', archived: true }];
        this.restored = [];
        this.restore = (key) => this.restored.push(key);

        await render(hbs`<Rating::ProfilesList @profiles={{this.profiles}} @removed={{this.removed}} @onRestore={{this.restore}} />`);

        assert.dom('[data-test-profile="old"]').doesNotExist();
        assert.dom('[data-test-removed]').includesText('1');
        assert.dom('[data-test-removed-profile="old"]').includesText('Old rates');

        await click('[data-test-removed-profile="old"] [data-test-restore]');

        assert.deepEqual(this.restored, ['old']);
    });

    test('nothing is said about deleted profiles when there are none', async function (assert) {
        this.profiles = fixture('profiles').profiles;
        this.none = [];

        await render(hbs`<Rating::ProfilesList @profiles={{this.profiles}} @removed={{this.none}} />`);

        assert.dom('[data-test-removed]').doesNotExist();
    });
});
