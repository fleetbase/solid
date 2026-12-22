import { MenuItem, ExtensionComponent } from '@fleetbase/ember-core/contracts';

/*
 * The console's extensions generator copies this file into the host app, where the engine is not
 * loaded yet: it may only import host-available modules (`@fleetbase/ember-core/*`, `@fleetbase/ember-ui/*`).
 */
export default {
    setupExtension(app, universe) {
        const menuService = universe.getService('universe/menu-service');
        const brandIcon = {
            iconComponent: new ExtensionComponent('@fleetbase/solid-engine', 'solid-brand-icon'),
            iconComponentOptions: { width: 19, height: 19 },
        };

        // Header navigation
        menuService.registerHeaderMenuItem('Solid', 'console.solid-protocol', {
            ...brandIcon,
            icon: 'cubes',
            priority: 5,
            description: 'Connect a Solid WebID, browse your pod and export Fleet-Ops records to it as linked data.',
            shortcuts: [
                {
                    title: 'Solid Overview',
                    description: 'Sign in with your WebID, and see your pod, its server and what Fleetbase may do in it.',
                    icon: 'id-card',
                    route: 'console.solid-protocol.home',
                },
                {
                    title: 'Pod Data',
                    description: 'Browse and preview your Solid pod, create and delete folders and files, and export Fleet-Ops records into it.',
                    icon: 'folder-tree',
                    route: 'console.solid-protocol.data',
                },
            ],
        });

        // System admin (EX2): the Solid server everyone signs in to, at /admin/solid?view=server.
        menuService.registerAdminMenuPanel(
            'Solid',
            [
                new MenuItem({
                    title: 'Solid server',
                    slug: 'server',
                    kind: 'settings',
                    priority: 10,
                    icon: 'server',
                    description: 'The Solid server users sign in to and keep their pods on',
                    keywords: ['solid', 'pod', 'webid', 'oidc', 'issuer', 'identity provider', 'linked data', 'connection test'],
                    component: new ExtensionComponent('@fleetbase/solid-engine', 'admin/solid-server-config'),
                }),
            ],
            { slug: 'solid', icon: 'cubes', priority: 40 }
        );
    },
};
