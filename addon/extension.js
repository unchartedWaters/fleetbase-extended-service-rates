import { MenuItem, ExtensionComponent, ActionButton } from '@fleetbase/ember-core/contracts';

// The console copies this file into its own tree, so it can't import from the engine by a relative path.
// Same value as ROOT in utils/route-names.
const ROOT = 'console.extended-service-rates';

// The console's header item for the admin page. Its id is the extension's name, because the
// header shows an item only to users who can "{id} see extension" (ember-ui smart-nav-menu), and
// the extension's permissions are named extended-service-rates (server/src/Auth/Schemas). The Fleet-Ops
// sidebar item, the order form inputs and the order details card are registered below.
export default {
    setupExtension(app, universe) {
        const menuService = universe.getService('universe/menu-service');

        menuService.registerHeaderMenuItem(
            new MenuItem({
                id: 'extended-service-rates',
                slug: 'extended-service-rates',
                title: 'Extended Service Rates',
                route: 'console.extended-service-rates',
                icon: 'tags',
                priority: 5,
                description: 'Profiles, customer rate lists and overrides, subtotal fees and quote previews.',
                shortcuts: [
                    { id: 'extended-service-rates-profiles', title: 'Profiles', icon: 'tags', route: 'console.extended-service-rates.profiles' },
                    { id: 'extended-service-rates-preview', title: 'Quote preview', icon: 'calculator', route: 'console.extended-service-rates.preview' },
                ],
            })
        );

        // Next to Fleet-Ops' own Service Rates in its Operations sidebar. Its priority is 4 and the
        // sidebar sorts ascending. Fleet-Ops opens a registered item as a component, so this one
        // forwards to the page above.
        menuService.registerMenuItem(
            'engine:fleet-ops',
            new MenuItem({
                id: 'extended-service-rates',
                slug: 'extended-service-rates',
                title: 'Extended Service Rates',
                section: 'operations',
                icon: 'tags',
                priority: 5,
                // Who may change Service Rates may open this page (server/src/Support/Authorizer).
                permission: 'fleet-ops update service-rate',
                component: new ExtensionComponent('@unchartedwaters/extended-service-rates-engine', 'navigation/redirect-to-admin'),
            })
        );

        // A button on Fleet-Ops' Service Rates table (resource-view registry fleet-ops:service-rate:table:actions).
        // Fleet-Ops' own New service rate page has no slot, so the rate page opens as this engine's route.
        universe.getService('universe/resource-view-service')?.registerTableAction?.(
            'fleet-ops',
            'service-rate',
            new ActionButton({ id: 'extended-service-rates', text: 'Per Package rate', icon: 'tags' })
                .withPermission('fleet-ops update service-rate')
                .withHandler(({ owner }) => owner.lookup('service:host-router').transitionTo(ROOT))
        );

        // The inputs on the order form (the component receives @order).
        universe
            .getService('registry')
            .registerRenderableComponent(
                'fleet-ops:component:order:form:details',
                new ExtensionComponent('@unchartedwaters/extended-service-rates-engine', 'order-form/extended-service-rates-inputs')
            );

        // The rating card on the order details page (the component receives @resource, the order).
        universe
            .getService('registry')
            .registerRenderableComponent(
                'fleet-ops:component:order:details:after-details',
                new ExtensionComponent('@unchartedwaters/extended-service-rates-engine', 'order-details/extended-service-rates-rating')
            );
    },
};
