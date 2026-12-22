import { MenuItem, ExtensionComponent } from '@fleetbase/ember-core/contracts';
import { getOwner } from '@ember/application';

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

        // The dock's three Solid pages share one route; the sheet open in it (?account, ?export) says which is current.
        const solidPage = () => {
            const router = getOwner(universe)?.lookup('service:router');
            if (!String(router?.currentRouteName ?? '').startsWith('console.solid-protocol')) {
                return null;
            }
            const query = router.currentRoute?.queryParams ?? {};
            return query.account ? 'account' : query.export ? 'export' : 'pod';
        };

        // Header navigation
        menuService.registerHeaderMenuItem('Solid', 'console.solid-protocol', {
            ...brandIcon,
            icon: 'cubes',
            priority: 5,
            description: 'Connect a Solid WebID, browse your pod and export Fleet-Ops records to it as linked data.',
            shortcuts: [
                {
                    title: 'Pod',
                    activeWhen: () => solidPage() === 'pod',
                    description: 'Browse and preview your Solid pod, create folders and delete files. Signed out, sign in with your WebID here.',
                    icon: 'folder-tree',
                    route: 'console.solid-protocol.home',
                    // Each page closes the others' sheets, so the one picked is the one open.
                    queryParams: { account: null, export: null, file: null },
                },
                {
                    title: 'Solid account',
                    activeWhen: () => solidPage() === 'account',
                    description: 'Your WebID, pod and Solid server, what Fleetbase may do in your pod, and signing out.',
                    icon: 'id-card',
                    route: 'console.solid-protocol.home',
                    queryParams: { account: true, export: null, file: null },
                },
                {
                    title: 'Export records',
                    activeWhen: () => solidPage() === 'export',
                    description: 'Write vehicles, drivers, contacts and orders to your pod as linked data.',
                    icon: 'file-export',
                    route: 'console.solid-protocol.home',
                    queryParams: { export: true, account: null, file: null },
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
