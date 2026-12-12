import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import extension from '@unchartedwaters/extended-service-rates-engine/extension';
import { MenuItem } from '@fleetbase/ember-core/contracts';

module('Unit | extension', (hooks) => {
    setupTest(hooks);

    test("setupExtension registers the header item under the extension's own id", (assert) => {
        const calls = [];
        const menu = {
            registerHeaderMenuItem: (item) => calls.push(['header', item]),
            registerMenuItem: (registry, item) => calls.push(['fleet-ops-menu', registry, item]),
            registerAdminMenuPanel: () => calls.push(['admin-panel']),
            registerSettingsMenuItem: () => calls.push(['settings-item']),
        };
        const registry = { registerRenderableComponent: (name, component) => calls.push(['component', name, component]) };
        const universe = { getService: (name) => ({ 'universe/menu-service': menu, registry })[name] ?? null };

        extension.setupExtension({ lookup: () => null }, universe);

        assert.strictEqual(calls.length, 4, 'the header item, the Fleet-Ops sidebar item, the order form inputs and the order details card');
        const [kind, item] = calls[0];
        assert.strictEqual(kind, 'header');
        assert.true(item instanceof MenuItem);
        // The header shows the item only to users who can "{id} see extension".
        assert.strictEqual(item.id, 'extended-service-rates');
        assert.strictEqual(item.route, 'console.extended-service-rates');
        assert.deepEqual(
            item.shortcuts.map((shortcut) => shortcut.route),
            ['console.extended-service-rates.profiles', 'console.extended-service-rates.preview']
        );
    });

    test('the Fleet-Ops sidebar lists the page in Operations, after Service Rates', (assert) => {
        const calls = [];
        const menu = { registerHeaderMenuItem: () => {}, registerMenuItem: (registry, item) => calls.push([registry, item]) };
        const registry = { registerRenderableComponent: () => {} };
        const universe = { getService: (name) => ({ 'universe/menu-service': menu, registry })[name] ?? null };

        extension.setupExtension({ lookup: () => null }, universe);

        const [registryName, item] = calls[0];
        assert.strictEqual(registryName, 'engine:fleet-ops');
        assert.true(item instanceof MenuItem);
        assert.strictEqual(item.section, 'operations');
        assert.strictEqual(item.title, 'Extended Service Rates');
        // Fleet-Ops ranks Service Rates 4 and sorts ascending.
        assert.true(item.priority > 4);
        // Shown to whoever may change Service Rates, who the server lets in.
        assert.strictEqual(item.permission, 'fleet-ops update service-rate');
        // Fleet-Ops opens registered items as components, so this one forwards to the page.
        assert.strictEqual(item.component.path, 'navigation/redirect-to-admin');
    });

    test('the order form inputs are registered on the order form details registry', (assert) => {
        const calls = [];
        const menu = { registerHeaderMenuItem: () => {}, registerMenuItem: () => {} };
        const registry = { registerRenderableComponent: (name, component) => calls.push([name, component]) };
        const universe = { getService: (name) => (name === 'registry' ? registry : menu) };

        extension.setupExtension({ lookup: () => null }, universe);

        assert.strictEqual(calls[0][0], 'fleet-ops:component:order:form:details');
        assert.strictEqual(calls[0][1].path, 'order-form/extended-service-rates-inputs');
    });

    test('the rating card is registered on the order details after-details registry', (assert) => {
        const calls = [];
        const menu = { registerHeaderMenuItem: () => {}, registerMenuItem: () => {} };
        const registry = { registerRenderableComponent: (name, component) => calls.push([name, component]) };
        const universe = { getService: (name) => (name === 'registry' ? registry : menu) };

        extension.setupExtension({ lookup: () => null }, universe);

        assert.strictEqual(calls[1][0], 'fleet-ops:component:order:details:after-details');
        assert.strictEqual(calls[1][1].path, 'order-details/extended-service-rates-rating');
    });

    test('the Service Rates table gets an Extended Service Rates button that opens the page', (assert) => {
        const calls = [];
        const menu = { registerHeaderMenuItem: () => {}, registerMenuItem: () => {} };
        const registry = { registerRenderableComponent: () => {} };
        const views = { registerTableAction: (...args) => calls.push(args) };
        const universe = { getService: (name) => ({ 'universe/menu-service': menu, registry, 'universe/resource-view-service': views })[name] ?? null };

        extension.setupExtension({ lookup: () => null }, universe);

        const [extensionName, resource, button] = calls[0];
        assert.strictEqual(extensionName, 'fleet-ops');
        assert.strictEqual(resource, 'service-rate');
        const { text, permission, onClick } = button.toObject();
        assert.strictEqual(text, 'Extended Service Rates');
        assert.strictEqual(permission, 'fleet-ops update service-rate');
        const visited = [];
        onClick({ owner: { lookup: (name) => (name === 'service:host-router' ? { transitionTo: (route) => visited.push(route) } : null) } });
        assert.deepEqual(visited, ['console.extended-service-rates']);
    });
});
