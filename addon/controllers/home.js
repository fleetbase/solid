import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { tracked } from '@glimmer/tracking';
import { task } from 'ember-concurrency';

const NAMESPACE = { namespace: 'solid/int/v1' };

/** What Fleetbase may do in the pod, as the overview lists it. */
const PERMISSION_ROWS = [
    { key: 'read', label: 'Read folders and files', missing: 'Fleetbase cannot read your pod, so the pod browser stays empty.' },
    { key: 'write', label: 'Create folders and write records', missing: 'Fleetbase cannot write to your pod root, so exports and new folders fail there.' },
    { key: 'write', label: 'Delete folders and files', missing: 'Fleetbase cannot delete in your pod root.' },
];

export default class HomeController extends Controller {
    @service fetch;
    @service notifications;
    @service hostRouter;

    queryParams = ['error', 'success'];
    error = null;
    success = null;

    /** A failed sign-in's message, kept on the page after it leaves the URL. */
    @tracked signInError = null;

    get status() {
        return this.model ?? {};
    }

    get isAuthenticated() {
        return this.status.authenticated === true;
    }

    get profile() {
        return this.status.profile ?? {};
    }

    /** The profile name, else the pod's folder name ("fleetbase" for …/fleetbase/). */
    get displayName() {
        if (this.profile.name) {
            return this.profile.name;
        }
        const segments = (this.profile.pod_url ?? '').split('/').filter(Boolean);
        return segments.length > 2 ? decodeURIComponent(segments[segments.length - 1]) : 'Solid user';
    }

    get initial() {
        return this.displayName.charAt(0).toUpperCase();
    }

    get connectedAt() {
        const value = this.status.connected_at;
        if (!value) {
            return null;
        }
        const date = new Date(value);
        return Number.isNaN(date.getTime()) ? null : date.toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
    }

    /** Null when the server reports no access modes (no WAC-Allow): the card is then hidden. */
    get permissions() {
        const permissions = this.status.permissions;
        if (!permissions?.known) {
            return null;
        }
        return PERMISSION_ROWS.map((row) => ({ ...row, allowed: permissions[row.key] === true }));
    }

    /**
     * Messages from the sign-in redirect (`?error=` / `?success=`) are shown once and then
     * removed from the URL, so a reload does not show them again. A failed sign-in stays on
     * the page, beside the button that retries it.
     */
    @action showRedirectMessages() {
        if (this.error) {
            this.signInError = this.error;
        } else if (this.success === 'authenticated') {
            this.notifications.success('Signed in to Solid.');
        }

        if (this.error || this.success) {
            this.hostRouter.transitionTo('console.solid-protocol.home', { queryParams: { error: null, success: null } });
        }
    }

    @task *authenticate() {
        this.signInError = null;
        try {
            const { authenticationUrl, identifier } = yield this.fetch.get('request-authentication', {}, NAMESPACE);
            window.location.href = `${authenticationUrl}/${identifier}`;
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task *logout() {
        try {
            yield this.fetch.post('logout', {}, NAMESPACE);
            this.notifications.success('Signed out of Solid.');
            this.hostRouter.refresh();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action async copy(value, label) {
        try {
            await navigator.clipboard.writeText(value);
            this.notifications.success(`${label} copied.`);
        } catch {
            this.notifications.warning(`Your browser blocked copying. Select the ${label} and copy it by hand.`);
        }
    }

    @action openData() {
        this.hostRouter.transitionTo('console.solid-protocol.data');
    }

    @action exportRecords() {
        this.hostRouter.transitionTo('console.solid-protocol.data', { queryParams: { export: true } });
    }

    @action refresh() {
        this.hostRouter.refresh();
    }
}
