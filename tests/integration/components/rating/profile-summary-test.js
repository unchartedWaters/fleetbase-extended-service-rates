import { module, test } from 'qunit';
import { render, click } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { setupEngineRenderingTest, fixture } from 'dummy/tests/helpers/engine';

module('Integration | Component | rating/profile-summary', (hooks) => {
    setupEngineRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.form = fixture('form');
        this.definition = fixture('profile').version.definition;
    });

    test('each section shows how many it holds and their names', async function (assert) {
        await render(hbs`<Rating::ProfileSummary @form={{this.form}} @definition={{this.definition}} />`);

        assert.dom('[data-test-summary-general]').includesText('USD');
        assert.dom('[data-test-summary-section="fees"] [data-test-summary-count]').hasText(String(this.definition.fees.length));
        assert.dom('[data-test-summary-section="fees"]').includesText('Additional fee');
        assert.dom('[data-test-summary-section="fees"] h3').includesText('Fees');
        assert.dom('[data-test-summary-section="fees"] [data-test-summary-item]').exists({ count: this.definition.fees.length });
        assert.dom('[data-test-summary-section="products"] [data-test-summary-item]').exists({ count: this.definition.products.length });
    });

    test('a disabled item says so', async function (assert) {
        this.definition = JSON.parse(JSON.stringify(this.definition));
        this.definition.fees[0].enabled = false;

        await render(hbs`<Rating::ProfileSummary @form={{this.form}} @definition={{this.definition}} />`);

        assert.dom('[data-test-summary-section="fees"] [data-test-summary-item]:first-child').includesText('Off');
    });

    test('every field is one click away', async function (assert) {
        await render(hbs`<Rating::ProfileSummary @form={{this.form}} @definition={{this.definition}}><p data-test-all>All the fields</p></Rating::ProfileSummary>`);

        assert.dom('[data-test-all]').doesNotExist();
        await click('[data-test-show-all]');
        assert.dom('[data-test-all]').exists();
        await click('[data-test-show-all]');
        assert.dom('[data-test-all]').doesNotExist();
    });
});
