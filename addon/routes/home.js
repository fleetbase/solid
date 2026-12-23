import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { getOwner } from '@ember/application';

const NAMESPACE = { namespace: 'solid/int/v1' };

/**
 * Solid's page: whether the user is signed in to Solid (with their profile and what Fleetbase may
 * do in the pod), and, when they are, the folder on screen.
 *
 * The Solid status is read once and kept while the user moves between folders: it asks the Solid
 * server for the profile and the pod's access, which a folder change does not alter. Refresh and
 * signing out read it again (`refreshPod`, `forgetStatus`).
 */
export default class HomeRoute extends Route {
    @service fetch;

    queryParams = {
        path: { refreshModel: true },
        error: { refreshModel: false },
        success: { refreshModel: false },
    };

    #status = null;

    async model({ path }) {
        if (!this.#status) {
            this.#status = await this.fetch.get('authentication-status', {}, NAMESPACE).catch((error) => ({ authenticated: false, error: error.message }));
        }
        const status = this.#status;
        if (!status.authenticated) {
            return { status, folder: null };
        }

        const folder = await this.fetch.get('data', { path: path ?? '' }, NAMESPACE).catch((error) => ({ error: error.message, path: path ?? '', breadcrumbs: [], contents: [] }));
        return { status, folder };
    }

    /** The window and the context bar name the page "Pod", not the route's own name ("Home"). An older console has no context bar. */
    setupController(controller, model) {
        super.setupController(controller, model);
        let contextBar = null;
        try {
            contextBar = getOwner(this).lookup('service:context-bar');
        } catch {
            contextBar = null;
        }
        if (typeof contextBar?.setCrumbs === 'function') {
            contextBar.setCrumbs([
                { label: 'Solid', route: 'console.solid-protocol' },
                { label: 'Pod', route: 'console.solid-protocol.home' },
            ]);
        }
    }

    /** The table belongs to the page being left; the next render sets up a new one. */
    resetController(controller, isExiting) {
        controller.table = null;
        controller.filter = '';
        if (isExiting) {
            controller.file = null;
            controller.account = null;
            controller.export = null;
            controller.exportState = null;
        }
    }

    /** Read the Solid status again on the next load: after signing in or out, or on Refresh. */
    @action forgetStatus() {
        this.#status = null;
    }

    @action refreshPod() {
        this.#status = null;
        return this.refresh();
    }
}
