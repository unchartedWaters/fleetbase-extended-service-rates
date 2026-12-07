import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';
import PreviewRoute from '@unchartedwaters/extended-service-rates-engine/routes/preview';
import ProfilesIndexRoute from '@unchartedwaters/extended-service-rates-engine/routes/profiles/index';
import NewProfileRoute from '@unchartedwaters/extended-service-rates-engine/routes/new-profile';
import { fixture } from 'dummy/tests/helpers/engine';

// The routes load what each screen shows through the rating API.
module('Unit | Route | console routes', (hooks) => {
    setupTest(hooks);

    function api(owner, answers) {
        const asked = [];
        class ApiStub extends Service {
            segment(value) {
                return encodeURIComponent(value);
            }
            get(path, query) {
                asked.push([path, query]);
                const answer = answers[path];

                return answer === undefined ? Promise.reject({ refused: 'not-found' }) : Promise.resolve(JSON.parse(JSON.stringify(answer)));
            }
            settings() {
                return this.get('admin/settings');
            }
            form() {
                return Promise.resolve(fixture('form'));
            }
        }
        owner.register('service:rating-api', ApiStub);

        return asked;
    }

    test('the preview shows the first profile and its first customers by default', async function (assert) {
        api(this.owner, {
            'admin/profiles': fixture('profiles'),
            'admin/profiles/main': fixture('profile'),
            'admin/rate-lists': fixture('customers'),
        });
        this.owner.register('route:test-preview', PreviewRoute);

        const model = await this.owner.lookup('route:test-preview').model({ profile: null, customer: null });

        assert.strictEqual(model.key, 'main');
        assert.strictEqual(model.customers.length, 2);
        assert.strictEqual(model.customer, null);
    });

    test('the preview opens on the default profile, not the first one by name', async function (assert) {
        const profiles = { profiles: [{ ...fixture('profiles').profiles[0], key: 'aaa', name: 'AAA' }, ...fixture('profiles').profiles] };
        const asked = api(this.owner, {
            'admin/profiles': profiles,
            'admin/settings': { default_profile: 'main' },
            'admin/profiles/main': fixture('profile'),
            'admin/rate-lists': fixture('customers'),
        });
        this.owner.register('route:test-preview', PreviewRoute);

        const model = await this.owner.lookup('route:test-preview').model({ profile: null, customer: null });

        assert.strictEqual(model.key, 'main');
        assert.deepEqual(
            asked.map(([path]) => path).filter((path) => path.startsWith('admin/profiles/')),
            ['admin/profiles/main']
        );
    });

    test('a customer asked for beyond the first page is added to the choices', async function (assert) {
        const customer = { ...fixture('customer'), uuid: 'later', name: 'Later customer' };
        api(this.owner, {
            'admin/profiles': fixture('profiles'),
            'admin/profiles/main': fixture('profile'),
            'admin/rate-lists': { ...fixture('customers'), total: 80 },
            'admin/rate-lists/later': customer,
        });
        this.owner.register('route:test-preview', PreviewRoute);

        const model = await this.owner.lookup('route:test-preview').model({ profile: 'main', customer: 'later' });

        assert.deepEqual(model.customers[0], { uuid: 'later', name: 'Later customer' });
        assert.strictEqual(model.customer, 'later');
    });

    test('with no profiles the preview has nothing to price', async function (assert) {
        api(this.owner, { 'admin/profiles': { profiles: [] } });
        this.owner.register('route:test-preview', PreviewRoute);

        const model = await this.owner.lookup('route:test-preview').model({ profile: null, customer: null });

        assert.strictEqual(model.key, null);
    });

    test("the profiles page lists the company's profiles", async function (assert) {
        api(this.owner, { 'admin/profiles': fixture('profiles'), 'admin/settings': { default_profile: 'main', order_rating_enabled: false, profiles: [{ key: 'main', name: 'Main' }] } });
        this.owner.register('route:test-profiles', ProfilesIndexRoute);

        const model = await this.owner.lookup('route:test-profiles').model();

        assert.deepEqual(
            model.profiles.map((profile) => profile.key),
            ['main']
        );
        assert.strictEqual(model.settings.default_profile, 'main');
    });

    test('deleted profiles are kept apart from the profiles page and the preview', async function (assert) {
        const list = { profiles: [{ ...fixture('profiles').profiles[0] }, { ...fixture('profiles').profiles[0], key: 'old', archived: true }] };
        api(this.owner, {
            'admin/profiles': list,
            'admin/profiles/main': fixture('profile'),
            'admin/rate-lists': fixture('customers'),
            'admin/settings': { default_profile: 'main', order_rating_enabled: false, profiles: [] },
        });
        this.owner.register('route:test-profiles', ProfilesIndexRoute);
        this.owner.register('route:test-preview', PreviewRoute);

        const page = await this.owner.lookup('route:test-profiles').model();
        const preview = await this.owner.lookup('route:test-preview').model({});

        assert.deepEqual(
            page.profiles.map((profile) => profile.key),
            ['main']
        );
        assert.deepEqual(
            page.removed.map((profile) => profile.key),
            ['old']
        );
        assert.deepEqual(
            preview.profiles.map((profile) => profile.key),
            ['main']
        );
    });

    test('a new profile starts with every section empty and its general fields blank', async function (assert) {
        api(this.owner, { 'admin/samples': { samples: [{ key: 'courier' }] } });
        this.owner.register('route:test-new-profile', NewProfileRoute);

        const { definition, samples } = await this.owner.lookup('route:test-new-profile').model();

        assert.deepEqual(samples, [{ key: 'courier' }], "the server's samples are offered");

        assert.deepEqual(definition.products, []);
        assert.deepEqual(definition.fees, []);
        assert.deepEqual(definition.holiday_lists, {});
        assert.strictEqual(definition.currency, null);
        assert.strictEqual(definition.distance_unit, 'km', 'a new profile measures in km');
        assert.strictEqual(definition.default_entity_type, null);
    });
});
