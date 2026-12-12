import { module, test } from 'qunit';
import { render, click, fillIn, select, find, findAll, triggerEvent } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { setupEngineRenderingTest, fixture } from 'dummy/tests/helpers/engine';

// The profile editor: every element of a profile in forms drawn from the server's field spec,
// money in dollars and percents in percent, each save a new version built on the one opened.
module('Integration | Component | rating/profile-editor', (hooks) => {
    setupEngineRenderingTest(hooks);

    hooks.beforeEach(function () {
        const profile = fixture('profile');
        this.form = fixture('form');
        this.profile = profile;
        this.definition = profile.version.definition;
        this.saved = [];
        this.answer = () => Promise.resolve(fixture('profile'));
        this.save = (payload) => {
            this.saved.push(JSON.parse(JSON.stringify(payload)));

            return this.answer(payload);
        };
        this.newer = [];
        this.openNewer = () => this.newer.push(true);
    });

    // The outdated refusal with the newer version at another number than the editor's own.
    const newerAt = (number) => {
        const refusal = fixture('refused').outdated;
        refusal.newer.number = number;

        return refusal;
    };

    const editor = hbs`<Rating::ProfileEditor @form={{this.form}} @profile={{this.profile}} @definition={{this.definition}} @builtOn={{2}} @onSave={{this.save}} @onOpenNewer={{this.openNewer}} />`;

    test('every section is listed and each shows its elements', async function (assert) {
        await render(editor);

        assert.deepEqual(
            findAll('[data-test-section]').map((element) => element.dataset.testSection),
            ['general', 'products', 'attributes', 'entity_types', 'rate_structures', 'rating_methods', 'fees', 'holiday_lists']
        );
        await click('[data-test-section="fees"]');

        assert.dom('[data-test-fee-group="fees"] [data-test-item]').exists({ count: 3 });
        assert.dom('[data-test-item="fees.2"]').includesText('Peak hours fee');
    });

    test('fees, subtotal fees and manual charges are one page, each kind of fee chosen when adding', async function (assert) {
        await render(editor);
        await click('[data-test-section="fees"]');

        assert.dom('[data-test-fee-group="subtotal_fees"] [data-test-item]').exists();
        assert.dom('[data-test-fee-group="manual_charges"] [data-test-item]').exists();
        assert.deepEqual(
            findAll('[data-test-add-fee-type] option').map((option) => option.value),
            ['fees-peak_hours', 'fees-parcel', 'fees-distance', 'fees-additional', 'subtotal_fees-percentage', 'subtotal_fees-flat', 'manual_charges-amount', 'manual_charges-entered']
        );
        assert.dom('[data-test-field="fees.0.code"]').includesText('Billing code');
        assert.dom('[data-test-field="fees.0.key"]').includesText('Code');
        assert.dom('[data-test-field="fees.0.description"]').includesText('Description');
    });

    test('saved items are collapsed, and an added one is open to fill in', async function (assert) {
        await render(editor);
        await click('[data-test-section="fees"]');

        assert.dom('[data-test-item="fees.0"]').doesNotHaveAttribute('open');
        assert.dom('[data-test-item="fees.0"] summary').includesText('Additional fee');

        await select('[data-test-add-fee-type]', 'fees-distance');
        await click('[data-test-add-fee]');

        assert.dom('[data-test-item="fees.3"]').hasAttribute('open');
        assert.dom('[data-test-item="fees.3"] summary').includesText('Mileage');
        assert.dom('[data-test-item="fees.0"]').doesNotHaveAttribute('open');
    });

    test('optional extras sit under Advanced, which opens when one is set', async function (assert) {
        this.definition.fees[1].effective_from = '2027-01-01';
        await render(editor);
        await click('[data-test-section="fees"]');

        assert.dom('[data-test-advanced="fees.0"] [data-test-field="fees.0.minimum"]').exists();
        assert.dom('[data-test-advanced="fees.0"] [data-test-field="fees.0.charge"]').doesNotExist();
        assert.dom('[data-test-advanced="fees.0"]').doesNotHaveAttribute('open');
        assert.dom('[data-test-advanced="fees.1"]').hasAttribute('open');
    });

    test('a copy starts with its own name and the code made from it', async function (assert) {
        this.definition = JSON.parse(JSON.stringify(this.definition));
        await render(hbs`<Rating::ProfileEditor @form={{this.form}} @definition={{this.definition}} @isNew={{true}} @startName="Copy of Main" />`);

        assert.dom('[data-test-new-name]').hasValue('Copy of Main');
        assert.dom('[data-test-new-key]').hasValue('copy-of-main');
        assert.dom('[data-test-save]').isNotDisabled();
    });

    test('a saved item keeps its code; a new one suggests it from the name until it is typed', async function (assert) {
        await render(editor);
        await click('[data-test-section="fees"]');

        assert.dom('[data-test-field="fees.0.key"] input').isDisabled();
        assert.dom('[data-test-field="fees.0.key"]').includesText("can't change once saved");

        await select('[data-test-add-fee-type]', 'fees-distance');
        await click('[data-test-add-fee]');
        const order = findAll('[data-test-item="fees.3"] [data-test-field]').map((element) => element.dataset.testField);
        assert.true(order.indexOf('fees.3.name') < order.indexOf('fees.3.key'), 'the name comes first');

        await fillIn('[data-test-field="fees.3.name"] input', 'Night pickup!');
        assert.dom('[data-test-field="fees.3.key"] input').isNotDisabled().hasValue('night_pickup');

        await fillIn('[data-test-field="fees.3.key"] input', 'late');
        await fillIn('[data-test-field="fees.3.name"] input', 'Night pickup');
        assert.dom('[data-test-field="fees.3.key"] input').hasValue('late', 'a typed code is kept');
    });

    test('adding a percentage fee adds a subtotal fee with a maximum and a minimum to fill in', async function (assert) {
        await render(editor);
        await click('[data-test-section="fees"]');
        const before = this.definition.subtotal_fees.length;

        await select('[data-test-add-fee-type]', 'subtotal_fees-percentage');
        await click('[data-test-add-fee]');

        assert.dom(`[data-test-item="subtotal_fees.${before}"]`).exists();
        assert.dom(`[data-test-field="subtotal_fees.${before}.maximum"]`).exists();
        assert.dom(`[data-test-field="subtotal_fees.${before}.minimum"]`).exists();
        assert.dom('[data-test-fee-type-help]').includesText('Maximum for a cap');
    });

    test('adding a mileage premium adds a distance fee', async function (assert) {
        await render(editor);
        await click('[data-test-section="fees"]');
        const before = this.definition.fees.length;

        await select('[data-test-add-fee-type]', 'fees-distance');
        await click('[data-test-add-fee]');

        assert.dom(`[data-test-field="fees.${before}.thresholds"]`).exists();
        await click('[data-test-save]');
        assert.strictEqual(this.saved[0].definition.fees[before].kind, 'distance');
    });

    test('money is shown and typed in dollars and saved in cents', async function (assert) {
        await render(editor);
        await click('[data-test-section="fees"]');

        assert.dom('[data-test-field="fees.2.amount"] input').hasValue('22.00');
        await fillIn('[data-test-field="fees.2.amount"] input', '31');
        assert.dom('[data-test-field="fees.2.amount"]').includesText('3100 cents');
        await click('[data-test-save]');

        assert.deepEqual(this.saved[0].definition.fees[2].amount, { value: 3100 });
        assert.strictEqual(this.saved[0].built_on, 2);
        assert.deepEqual(this.saved[0].accept_stale, []);
    });

    test('a percent is typed in percent and saved in basis points', async function (assert) {
        await render(editor);
        await click('[data-test-section="fees"]');

        assert.dom('[data-test-field="subtotal_fees.0.percentage"] input').hasValue('11');
        await fillIn('[data-test-field="subtotal_fees.0.percentage"] input', '0.31');
        assert.dom('[data-test-field="subtotal_fees.0.percentage"]').includesText('31 basis points');
        await click('[data-test-save]');

        assert.strictEqual(this.saved[0].definition.subtotal_fees[0].percentage, 31);
    });

    test('a value that is not a plain amount stops the save', async function (assert) {
        await render(editor);
        await click('[data-test-section="fees"]');
        await fillIn('[data-test-field="fees.2.amount"] input', '22.555');

        assert.dom('[data-test-field="fees.2.amount"]').includesText('Type an amount such as 45 or 45.50');
        assert.dom('[data-test-save]').isDisabled();
    });

    // A profile may leave out an optional flag; its default then applies, so the box shows it.
    test('a flag the profile leaves out shows its default, and is saved only when changed', async function (assert) {
        this.definition = JSON.parse(JSON.stringify(this.definition));
        delete this.definition.fees[2].enabled;
        await render(editor);
        await click('[data-test-section="fees"]');

        assert.dom('[data-test-field="fees.2.enabled"] input[type="checkbox"]').isChecked('enabled by default');
        await click('[data-test-save]');
        assert.false('enabled' in this.saved[0].definition.fees[2], 'nothing is written for an untouched flag');

        await click('[data-test-field="fees.2.enabled"] input[type="checkbox"]');
        assert.dom('[data-test-field="fees.2.enabled"] input[type="checkbox"]').isNotChecked();
        await click('[data-test-save]');
        assert.false(this.saved[1].definition.fees[2].enabled);
    });

    test('elements are added, moved and removed, and the order is saved', async function (assert) {
        await render(editor);
        await click('[data-test-section="fees"]');

        await click('[data-test-item="fees.2"] [data-test-move-up]');
        assert.dom('[data-test-item="fees.1"]').includesText('Peak hours fee');
        await click('[data-test-item="fees.0"] [data-test-remove]');
        await select('[data-test-add-fee-type]', 'fees-additional');
        await click('[data-test-add-fee]');
        await click('[data-test-save]');

        const fees = this.saved[0].definition.fees;
        assert.deepEqual(
            fees.map((fee) => fee.key),
            ['peak', 'heavy', '']
        );
        assert.strictEqual(fees[2].kind, 'additional');
    });

    test('a fee amount is a value, or a column chosen after its rate structure, never typed', async function (assert) {
        await render(editor);
        await click('[data-test-section="fees"]');
        const field = '[data-test-field="fees.0.amount"]';

        assert.dom(`${field} [data-test-choice-kind]`).hasValue('value', 'a saved plain number shows as a value');
        assert.dom(`${field} input`).hasValue('16.00');

        await select(`${field} [data-test-choice-kind]`, 'column');
        assert.dom(`${field} [data-test-choice-table] select`).exists('the table is picked from a list');
        assert.dom(`${field} select[data-test-choice-value] option`).exists({ count: 1 }, 'no columns before a table');

        await select(`${field} [data-test-choice-table] select`, 'rows');
        const columns = findAll(`${field} select[data-test-choice-value] option`).map((option) => option.value);
        assert.deepEqual(columns, ['', 'first', 'second', 'third', 'separate_price'], 'only money columns of that table');

        await select(`${field} select[data-test-choice-value]`, 'second');
        await click('[data-test-save]');
        assert.deepEqual(this.saved[0].definition.fees[0].amount, { column: 'second', rate_structure: 'rows' });
    });

    test('a peak hours fee can charge a percentage instead of an amount', async function (assert) {
        await render(editor);
        await click('[data-test-section="fees"]');
        assert.dom('[data-test-field="fees.2.percentage"]').doesNotExist('a saved fee without a mode is flat');

        await select('[data-test-field="fees.2.charge"] select', 'per_entity');
        await select('[data-test-field="fees.2.mode"] select', 'percentage');
        assert.dom('[data-test-field="fees.2.charge"] select').hasValue('per_order', 'a percentage is charged per order');
        assert.dom('[data-test-field="fees.2.amount"]').doesNotExist();
        await fillIn('[data-test-field="fees.2.percentage"] input', '10');
        await click('[data-test-save]');

        const fee = this.saved[0].definition.fees[2];
        assert.strictEqual(fee.mode, 'percentage');
        assert.strictEqual(fee.charge, 'per_order');
        assert.strictEqual(fee.percentage, 1000);
        assert.strictEqual(fee.amount, null, 'the hidden amount is not sent');
    });

    test('clearing a fee amount leaves it unset, to be set per customer', async function (assert) {
        await render(editor);
        await click('[data-test-section="fees"]');

        await fillIn('[data-test-field="fees.0.amount"] input', '');
        await click('[data-test-save]');

        assert.strictEqual(this.saved[0].definition.fees[0].amount, null);
    });

    test('a variant switch keeps the shared fields and shows the new ones', async function (assert) {
        await render(editor);
        await click('[data-test-section="fees"]');

        await select('[data-test-item="fees.2"] [data-test-variant]', 'parcel');

        assert.dom('[data-test-field="fees.2.key"] input').hasValue('peak');
        assert.dom('[data-test-field="fees.2.window"]').doesNotExist();
        assert.dom('[data-test-field="fees.2.basis"]').exists();
        assert.dom('[data-test-field="fees.2.measure"]').doesNotExist('only for weight');
        await select('[data-test-field="fees.2.basis"] select', 'weight');
        assert.dom('[data-test-field="fees.2.measure"]').exists();
    });

    test("a field the format doesn't know is kept and can be removed", async function (assert) {
        this.definition.products[0].priced = true;
        await render(editor);
        await click('[data-test-section="products"]');

        assert.dom('[data-test-unknown="products.0.priced"]').includesText('priced');
        await click('[data-test-save]');
        assert.true(this.saved[0].definition.products[0].priced, 'kept');

        await click('[data-test-unknown="products.0.priced"] [data-test-remove-unknown]');
        await click('[data-test-save]');
        assert.false('priced' in this.saved[1].definition.products[0], 'removed');
    });

    test('references choose from what the profile holds', async function (assert) {
        await render(editor);
        await click('[data-test-section="rating_methods"]');

        const options = findAll('[data-test-field="rating_methods.0.product"] option').map((option) => option.value);
        assert.true(options.includes('TIERED'));
        assert.true(options.includes('HOURLY'));
        assert.dom('[data-test-field="rating_methods.0.tiers.0.price"] select[data-test-choice-value]').hasValue('first');
    });

    test("the currency and distance unit can't change once the profile exists", async function (assert) {
        await render(editor);

        assert.dom('[data-test-field="currency"] input').isDisabled();
        assert.dom('[data-test-field="distance_unit"] select').isDisabled();
        assert.dom('[data-test-field="scheduling_timezone"] input').isNotDisabled();
    });

    test('a refused save lists every problem and marks each field', async function (assert) {
        this.answer = () => Promise.reject(fixture('refused').invalid);
        await render(editor);
        await click('[data-test-save]');

        assert.dom('[data-test-problem]').exists({ count: 2 });
        assert.dom('[data-test-problems]').includesText('products.1.code');
        assert.dom('[data-test-section="fees"] [data-test-problem-count]').hasText('1');

        await click('[data-test-problem="fees.0.minimum"] button');

        assert.dom('[data-test-field="fees.0.minimum"] [data-test-field-problems]').hasText('The value must be from 0 to 100000000.');
    });

    test('moving an element clears the marks of its section, whose paths no longer fit', async function (assert) {
        this.answer = () => Promise.reject(fixture('refused').invalid);
        await render(editor);
        await click('[data-test-save]');
        await click('[data-test-section="fees"]');

        await click('[data-test-item="fees.1"] [data-test-move-up]');

        assert.dom('[data-test-field-problems]').doesNotExist();
        assert.dom('[data-test-problem]').exists({ count: 1 }, 'the products problem stays');
    });

    test('stale entries are named, and saving anyway sends the ones shown', async function (assert) {
        const stale = fixture('refused').stale;
        this.answer = (payload) => (payload.accept_stale.length ? Promise.resolve(fixture('profile')) : Promise.reject(stale));
        await render(editor);
        await click('[data-test-save]');

        assert.dom('[data-test-stale]').includesText('Customer a 1');
        assert.dom('[data-test-stale]').includesText('There is no fee named heavy.');
        await click('[data-test-save-stale]');

        assert.deepEqual(this.saved[1].accept_stale, [stale.stale[0].uuid]);
        assert.dom('[data-test-stale]').doesNotExist();
    });

    test('a newer version is named, and can be opened or replaced', async function (assert) {
        const outdated = newerAt(5);
        this.answer = (payload) => (payload.built_on === 5 ? Promise.resolve(fixture('profile')) : Promise.reject(outdated));
        await render(editor);
        await click('[data-test-save]');

        assert.dom('[data-test-outdated]').includesText('Version 5');
        assert.dom('[data-test-outdated]').includesText('User a');
        await click('[data-test-open-newer]');
        await click('[data-test-confirm-open-newer]');
        assert.deepEqual(this.newer, [true]);

        await click('[data-test-replace]');
        await click('[data-test-confirm-replace]');
        assert.strictEqual(this.saved[1].built_on, 5);
    });

    test('a new profile takes its key and name, and its currency and unit', async function (assert) {
        this.blank = { currency: 'CAD', distance_unit: 'km', products: [], entity_types: [], rating_methods: [] };
        await render(hbs`<Rating::ProfileEditor @form={{this.form}} @definition={{this.blank}} @isNew={{true}} @onSave={{this.save}} />`);

        await fillIn('[data-test-new-key]', 'courier');
        await fillIn('[data-test-new-name]', 'Courier');
        assert.dom('[data-test-field="currency"] input').isNotDisabled();
        await click('[data-test-save]');

        assert.strictEqual(this.saved[0].key, 'courier');
        assert.strictEqual(this.saved[0].name, 'Courier');
        assert.strictEqual(this.saved[0].definition.currency, 'CAD');
        assert.false('built_on' in this.saved[0]);
    });

    test('the new profile inputs sit under the section title, with a code that follows the name', async function (assert) {
        this.blank = { currency: 'CAD', distance_unit: 'km', products: [], entity_types: [], rating_methods: [] };
        await render(hbs`<Rating::ProfileEditor @form={{this.form}} @definition={{this.blank}} @isNew={{true}} @onSave={{this.save}} />`);

        const title = this.element.querySelector('h2');
        const key = this.element.querySelector('[data-test-new-key]');
        assert.ok(title.compareDocumentPosition(key) & Node.DOCUMENT_POSITION_FOLLOWING, 'the title comes first');
        assert.dom('[data-test-new-key-label]').hasText('Code');

        await fillIn('[data-test-new-name]', 'Starter  Courier (Edmonton)!');
        assert.dom('[data-test-new-key]').hasValue('starter-courier-edmonton');

        await fillIn('[data-test-new-key]', 'mine');
        await fillIn('[data-test-new-name]', 'Something else');
        assert.dom('[data-test-new-key]').hasValue('mine', 'a code typed by hand is kept');
    });

    test("an item's key is labelled Code", async function (assert) {
        await render(editor);
        await click('[data-test-section="fees"]');

        assert.dom('[data-test-field="fees.0.key"]').includesText('Code');
        assert.dom('[data-test-field="fees.0.key"]').doesNotIncludeText('Key');
    });

    test('a product card keeps one title, numbered, whatever is typed', async function (assert) {
        await render(editor);
        await click('[data-test-section="products"]');
        await click('[data-test-add]');
        const index = this.element.querySelectorAll('[data-test-item]').length - 1;
        const card = `[data-test-item="products.${index}"]`;

        assert.dom(`${card} h3`).includesText(`Product ${index + 1}`);
        assert.dom(`${card} h3`).doesNotIncludeText('#');
        await fillIn(`${card} [data-test-field="products.${index}.name"] input`, 'Parcel fee');
        assert.dom(`${card} h3`).includesText(`Product ${index + 1}`);
        assert.dom(`${card} h3`).includesText('Parcel fee');
    });

    test('currency and timezone are picked from a searchable list and an unlisted value is flagged', async function (assert) {
        this.blank = { currency: null, scheduling_timezone: null, distance_unit: 'km', products: [], entity_types: [], rating_methods: [] };
        await render(hbs`<Rating::ProfileEditor @form={{this.form}} @definition={{this.blank}} @isNew={{true}} @onSave={{this.save}} />`);
        await fillIn('[data-test-new-key]', 'courier');
        await fillIn('[data-test-new-name]', 'Courier');

        const codes = findAll('[data-test-field="currency"] datalist option').map((option) => option.value);
        assert.true(codes.includes('CAD') && codes.includes('JPY'), 'currencies are listed');
        assert.dom('[data-test-field="currency"] datalist option[value="CAD"]').hasAttribute('label', /dollar/i);
        assert.true(findAll('[data-test-field="scheduling_timezone"] datalist option').some((option) => option.value === 'America/Edmonton'));

        await fillIn('[data-test-field="currency"] input', 'cad');
        await fillIn('[data-test-field="scheduling_timezone"] input', 'America/Edmonton');
        await fillIn('[data-test-field="currency"] input', 'ZZZ');
        assert.dom('[data-test-input-warning]').exists('an unlisted currency is flagged, not blocked');
        assert.dom('[data-test-save]').isNotDisabled();

        await fillIn('[data-test-field="currency"] input', 'cad');
        await click('[data-test-save]');
        assert.strictEqual(this.saved[0].definition.currency, 'CAD');
        assert.strictEqual(this.saved[0].definition.scheduling_timezone, 'America/Edmonton');
    });

    test('every field and section explains itself', async function (assert) {
        await render(editor);
        const intl = this.owner.lookup('service:intl');
        const missing = [];
        for (const [kindName, kind] of Object.entries(this.form.kinds)) {
            const fields = [...(kind.fields ?? []), ...Object.values(kind.variants ?? {}).flat()].map((field) => field.name);
            const keys = [...fields, ...(kind.discriminator || kind.variants ? [kind.discriminator ?? 'variant'] : [])];
            for (const name of keys) {
                if (!intl.exists(`extended-service-rates.console.help.${kindName}.${name}`) && !intl.exists(`extended-service-rates.console.help.field.${name}`)) {
                    missing.push(`${kindName}.${name}`);
                }
            }
        }
        for (const section of this.form.sections) {
            if (!intl.exists(`extended-service-rates.console.section-help.${section.key}`)) {
                missing.push(`section ${section.key}`);
            }
        }
        assert.deepEqual(missing, []);
        assert.dom('[data-test-field="currency"] [data-test-help]').exists('the currency has a help icon');
        assert.dom('[data-test-section-help]').exists();
    });

    test('a version can be read without editing it', async function (assert) {
        await render(hbs`<Rating::ProfileEditor @form={{this.form}} @profile={{this.profile}} @definition={{this.definition}} @readOnly={{true}} />`);
        await click('[data-test-section="fees"]');

        assert.dom('[data-test-save]').doesNotExist();
        assert.dom('[data-test-add-fee]').doesNotExist();
        assert.dom('[data-test-field="fees.2.amount"] input').isDisabled();
    });

    test('holiday lists are named lists of dates', async function (assert) {
        this.definition.holiday_lists = { canada: ['2026-12-25'] };
        await render(editor);
        await click('[data-test-section="holiday_lists"]');

        assert.dom('[data-test-holiday-list="canada"] textarea').hasValue('2026-12-25');
        await fillIn('[data-test-holiday-list="canada"] textarea', '2026-12-25\n2026-12-26');
        await click('[data-test-save]');

        assert.deepEqual(this.saved[0].definition.holiday_lists, { canada: ['2026-12-25', '2026-12-26'] });
    });

    // Fill from a calendar: the server works out the dates; the editor only merges them in.
    function calendars(context, answer) {
        context.asked = [];
        context.calendars = {
            catalog: () =>
                Promise.resolve({
                    countries: {
                        CA: { name: 'Canada', regions: { ON: 'Ontario', QC: 'Quebec' } },
                        US: { name: 'United States', regions: { CA: 'California', TX: 'Texas' } },
                    },
                    limits: { max_years: 5, first_year: 1900, last_year: 2300 },
                }),
            holidays: (country, region, years) => {
                context.asked.push([country, region, years]);

                return answer(country, region, years);
            },
        };
    }
    const filling = hbs`<Rating::ProfileEditor @form={{this.form}} @profile={{this.profile}} @definition={{this.definition}} @builtOn={{2}} @calendars={{this.calendars}} @onSave={{this.save}} @onOpenNewer={{this.openNewer}} />`;
    const quebec = () =>
        Promise.resolve({
            country: 'CA',
            region: 'QC',
            holidays: [
                { date: '2026-06-24', name: 'Saint-Jean-Baptiste Day', observed: false },
                { date: '2026-12-25', name: 'Christmas Day', observed: false },
            ],
        });

    test('a holiday list is filled from a country and region, merged with its dates', async function (assert) {
        this.definition.holiday_lists = { canada: ['2026-12-25', '2026-12-31'] };
        calendars(this, quebec);
        await render(filling);
        await click('[data-test-section="holiday_lists"]');
        await click('[data-test-holiday-list="canada"] [data-test-fill-open]');

        assert.dom('[data-test-fill-country] option').exists({ count: 3 }, 'a prompt and two countries');
        assert.dom('[data-test-fill-region]').doesNotExist('a region comes after a country');
        await select('[data-test-fill-country]', 'CA');
        assert.dom('[data-test-fill-region] option').exists({ count: 3 }, 'a prompt and two provinces');
        assert.dom('[data-test-fill-find]').isDisabled('a region is needed');
        await select('[data-test-fill-region]', 'QC');
        await fillIn('[data-test-fill-year]', '2026');
        await select('[data-test-fill-years]', '1');
        await click('[data-test-fill-find]');
        await click('[data-test-fill-confirm]');

        assert.deepEqual(this.asked, [['CA', 'QC', [2026]]]);
        assert.dom('[data-test-fill-result]').includesText('Added 1');
        assert.dom('[data-test-fill-result]').includesText('1 was already in the list');
        assert.dom('[data-test-fill-added]').includesText('Saint-Jean-Baptiste Day');
        assert.dom('[data-test-holiday-list="canada"] textarea').hasValue('2026-06-24\n2026-12-25\n2026-12-31');
        await click('[data-test-save]');

        assert.deepEqual(this.saved[0].definition.holiday_lists, { canada: ['2026-06-24', '2026-12-25', '2026-12-31'] });
    });

    test('each found holiday can be left out before it is added, and the list stays editable by hand', async function (assert) {
        this.definition.holiday_lists = { canada: ['2026-12-25'] };
        calendars(this, quebec);
        await render(filling);
        await click('[data-test-section="holiday_lists"]');
        await click('[data-test-holiday-list="canada"] [data-test-fill-open]');
        await select('[data-test-fill-country]', 'CA');
        await select('[data-test-fill-region]', 'QC');
        await click('[data-test-fill-find]');

        assert.dom('[data-test-fill-item]').exists({ count: 2 });
        assert.dom('[data-test-fill-item="2026-12-25"] input').isDisabled('a date already in the list');
        assert.dom('[data-test-fill-item="2026-06-24"] input').isChecked();
        await click('[data-test-fill-item="2026-06-24"] input');
        assert.dom('[data-test-fill-confirm]').isDisabled('nothing is left to add');
        await click('[data-test-fill-item="2026-06-24"] input');
        await click('[data-test-fill-confirm]');
        assert.dom('[data-test-holiday-list="canada"] textarea').hasValue('2026-06-24\n2026-12-25');
        // By hand: one more date, and a line removed.
        await fillIn('[data-test-holiday-list="canada"] textarea', '2026-06-24\n2027-01-04');
        await click('[data-test-save]');

        assert.deepEqual(this.saved[0].definition.holiday_lists, { canada: ['2026-06-24', '2027-01-04'] });
    });

    test('a holiday left out is not added', async function (assert) {
        this.definition.holiday_lists = { canada: [] };
        calendars(this, quebec);
        await render(filling);
        await click('[data-test-section="holiday_lists"]');
        await click('[data-test-holiday-list="canada"] [data-test-fill-open]');
        await select('[data-test-fill-country]', 'CA');
        await select('[data-test-fill-region]', 'QC');
        await click('[data-test-fill-find]');
        await click('[data-test-fill-item="2026-12-25"] input');
        await click('[data-test-fill-confirm]');

        assert.dom('[data-test-holiday-list="canada"] textarea').hasValue('2026-06-24');
        assert.dom('[data-test-fill-result]').includesText('Added 1');
    });

    test('several years are asked for from the first year', async function (assert) {
        this.definition.holiday_lists = { canada: [] };
        calendars(this, quebec);
        await render(filling);
        await click('[data-test-section="holiday_lists"]');
        await click('[data-test-holiday-list="canada"] [data-test-fill-open]');
        await select('[data-test-fill-country]', 'US');
        await select('[data-test-fill-region]', 'TX');
        await fillIn('[data-test-fill-year]', '2027');
        await select('[data-test-fill-years]', '3');
        await click('[data-test-fill-find]');
        await click('[data-test-fill-confirm]');

        assert.deepEqual(this.asked, [['US', 'TX', [2027, 2028, 2029]]]);
    });

    test('a fill that would pass the 400 dates a list can hold changes nothing', async function (assert) {
        this.definition.holiday_lists = {};
        this.definition.holiday_lists.canada = Array.from({ length: 399 }, (_, index) => new Date(Date.UTC(2100, 0, 1 + index)).toISOString().slice(0, 10));
        calendars(this, quebec);
        await render(filling);
        await click('[data-test-section="holiday_lists"]');
        await click('[data-test-holiday-list="canada"] [data-test-fill-open]');
        await select('[data-test-fill-country]', 'CA');
        await select('[data-test-fill-region]', 'QC');
        await click('[data-test-fill-find]');
        await click('[data-test-fill-confirm]');

        assert.dom('[data-test-fill-result]').includesText('400');
        assert.strictEqual(find('[data-test-holiday-list="canada"] textarea').value.split('\n').length, 399);
    });

    test('a refused or failed fill says why and leaves the list as it was', async function (assert) {
        this.definition.holiday_lists = { canada: ['2026-12-25'] };
        calendars(this, () => Promise.reject({ refused: 'error', message: 'offline' }));
        await render(filling);
        await click('[data-test-section="holiday_lists"]');
        await click('[data-test-holiday-list="canada"] [data-test-fill-open]');
        await select('[data-test-fill-country]', 'CA');
        await select('[data-test-fill-region]', 'QC');
        await click('[data-test-fill-find]');

        assert.dom('[data-test-fill-refusal]').exists();
        assert.dom('[data-test-holiday-list="canada"] textarea').hasValue('2026-12-25');
    });

    test('a holiday list is not filled when the profile is only being read, or there are no calendars', async function (assert) {
        this.definition.holiday_lists = { canada: [] };
        await render(editor);
        await click('[data-test-section="holiday_lists"]');

        assert.dom('[data-test-fill-open]').doesNotExist();
        calendars(this, quebec);
        await render(
            hbs`<Rating::ProfileEditor @form={{this.form}} @profile={{this.profile}} @definition={{this.definition}} @builtOn={{2}} @readOnly={{true}} @calendars={{this.calendars}} />`
        );
        await click('[data-test-section="holiday_lists"]');

        assert.dom('[data-test-fill-open]').doesNotExist();
    });

    test('changes are reported, so leaving can ask first', async function (assert) {
        this.dirty = [];
        this.onDirty = (dirty) => this.dirty.push(dirty);
        await render(
            hbs`<Rating::ProfileEditor @form={{this.form}} @profile={{this.profile}} @definition={{this.definition}} @builtOn={{2}} @onSave={{this.save}} @onDirty={{this.onDirty}} />`
        );

        await fillIn('[data-test-field="scheduling_timezone"] input', 'America/Edmonton');
        await click('[data-test-save]');

        assert.deepEqual(this.dirty, [true, false]);
    });

    test("a stored fee's empty fields of another mode or basis aren't called unknown", async function (assert) {
        await render(editor);
        await click('[data-test-section="fees"]');
        assert.dom('[data-test-unknown]').doesNotExist();
    });

    test("text that wasn't saved doesn't follow a moved element onto another", async function (assert) {
        await render(editor);
        await click('[data-test-section="fees"]');
        await fillIn('[data-test-field="fees.0.minimum"] input', '1.234');
        assert.dom('[data-test-save]').isDisabled();

        await click('[data-test-item="fees.0"] [data-test-move-down]');

        assert.dom('[data-test-field="fees.0.minimum"] input').hasValue('');
        assert.dom('[data-test-field="fees.1.minimum"] input').hasValue('');
        assert.dom('[data-test-save]').isNotDisabled();
    });

    test('saving anyway after replacing a newer version still replaces it', async function (assert) {
        const outdated = newerAt(5);
        this.answer = (payload) => {
            if (payload.built_on !== 5) {
                return Promise.reject(outdated);
            }

            return payload.accept_stale.length ? Promise.resolve(fixture('profile')) : Promise.reject(fixture('refused').stale);
        };
        await render(editor);
        await click('[data-test-save]');
        await click('[data-test-replace]');
        await click('[data-test-confirm-replace]');
        await click('[data-test-save-stale]');

        assert.strictEqual(this.saved[2].built_on, 5);
        assert.dom('[data-test-stale]').doesNotExist();
        assert.dom('[data-test-outdated]').doesNotExist();
    });

    test("the newer version's time is shown as a time", async function (assert) {
        this.answer = () => Promise.reject(fixture('refused').outdated);
        await render(editor);
        await click('[data-test-save]');

        assert.dom('[data-test-outdated]').doesNotIncludeText(fixture('refused').outdated.newer.saved_at);
    });

    test("a holiday list can't take a blank name or another list's name", async function (assert) {
        this.definition.holiday_lists = { canada: ['2026-12-25'], alberta: ['2026-08-03'] };
        await render(editor);
        await click('[data-test-section="holiday_lists"]');

        await fillIn('[data-test-holiday-list="canada"] [data-test-list-name]', 'alberta');
        assert.dom('[data-test-list-name-error]').exists();
        assert.dom('[data-test-holiday-list="canada"] [data-test-list-name]').hasValue('canada');
        await fillIn('[data-test-holiday-list="canada"] [data-test-list-name]', ' ');
        await triggerEvent('[data-test-holiday-list="canada"] [data-test-list-name]', 'change');
        await click('[data-test-save]');

        assert.deepEqual(this.saved[0].definition.holiday_lists, { canada: ['2026-12-25'], alberta: ['2026-08-03'] });
    });

    test("a new profile's key and name count as changes", async function (assert) {
        this.dirty = [];
        this.onDirty = (dirty) => this.dirty.push(dirty);
        this.blank = { currency: 'CAD', distance_unit: 'km' };
        await render(hbs`<Rating::ProfileEditor @form={{this.form}} @definition={{this.blank}} @isNew={{true}} @onSave={{this.save}} @onDirty={{this.onDirty}} />`);

        await fillIn('[data-test-new-key]', 'courier');

        assert.deepEqual(this.dirty, [true]);
    });
});
