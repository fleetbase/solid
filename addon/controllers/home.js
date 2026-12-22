import Controller from '@ember/controller';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { getOwner } from '@ember/application';
import { next } from '@ember/runloop';
import { tracked } from '@glimmer/tracking';
import { task } from 'ember-concurrency';
import { shellState } from '@fleetbase/ember-ui/services/shell';
import { kindLabel, formatBytes, formatModified, displayPath } from '../utils/pod-item';

const NAMESPACE = { namespace: 'solid/int/v1' };

/** What can be exported to the pod, and how each choice is described. */
export const EXPORT_TYPES = [
    { key: 'vehicles', label: 'Vehicles', description: 'Name, make, model, year, VIN, plate number and status.' },
    { key: 'drivers', label: 'Drivers', description: 'Name, email, phone, licence number and status.' },
    { key: 'contacts', label: 'Contacts', description: 'Name, email, phone and contact type.' },
    { key: 'orders', label: 'Orders', description: 'Tracking number, status, type and scheduled time.' },
];

const plural = (count, one, many) => `${count} ${count === 1 ? one : many}`;

/**
 * The export dialog's state: which kinds are chosen, how many records each has, and the
 * result once the export has run. The dialog stays open on the result, so the user sees
 * what was written and what failed.
 */
export class ExportState {
    @tracked counts = null;
    /** The kinds this user may export (`solid export pod` and the Fleet-Ops list permission for each); null until counted. */
    @tracked allowed = null;
    @tracked countError = null;
    @tracked selected = [];
    @tracked result = null;

    constructor(folderPath) {
        this.folderPath = folderPath;
    }

    get folderLabel() {
        return displayPath(this.folderPath);
    }

    get kinds() {
        return EXPORT_TYPES.map((type) => {
            const count = this.counts?.[type.key];
            const denied = Array.isArray(this.allowed) && !this.allowed.includes(type.key);
            const empty = count === 0;
            return {
                ...type,
                count,
                empty,
                denied,
                disabled: denied || empty,
                countLabel: denied || count === undefined ? '' : empty ? 'None yet' : `${count} in this organization`,
                description: denied
                    ? `You can’t list ${type.label.toLowerCase()} in Fleet-Ops, so you can’t export them.`
                    : empty
                      ? `Add ${type.label.toLowerCase()} in Fleet-Ops to export them.`
                      : type.description,
                checked: this.selected.includes(type.key),
            };
        });
    }

    get total() {
        return this.selected.reduce((sum, key) => sum + (this.counts?.[key] ?? 0), 0);
    }

    /** The folders the export will write, one line per chosen kind. */
    get layout() {
        return this.kinds.filter((kind) => kind.checked).map((kind) => ({ folder: `${kind.key}/`, documents: kind.count === undefined ? '' : plural(kind.count, 'document', 'documents') }));
    }

    /** Whether this user may export nothing at all. */
    get nothingAllowed() {
        return Array.isArray(this.allowed) && this.allowed.length === 0;
    }

    get isCounting() {
        return this.counts === null;
    }

    get canExport() {
        return !this.isCounting && this.total > 0;
    }

    toggle(key) {
        this.selected = this.selected.includes(key) ? this.selected.filter((selected) => selected !== key) : [...this.selected, key];
    }

    get acceptText() {
        if (this.result) {
            return `Open ${this.folderPath ? this.folderLabel.split(' / ').pop() : 'pod root'}`;
        }
        return this.counts ? `Export ${plural(this.total, 'record', 'records')}` : 'Export';
    }

    /** One row per chosen kind once the export has run. */
    get resultRows() {
        if (!this.result) {
            return [];
        }
        const { exported = {}, failed = {}, failed_reasons: reasons = {}, skipped = {}, errors = {} } = this.result;

        return EXPORT_TYPES.filter((type) => type.key in exported || type.key in errors).map((type) => {
            const written = exported[type.key] ?? 0;
            const notWritten = failed[type.key] ?? 0;
            const lines = [];

            if (errors[type.key]) {
                lines.push(`Not exported: ${errors[type.key]}`);
            } else if (written > 0) {
                lines.push(`${plural(written, 'document', 'documents')} written to ${type.key}/`);
            } else if (notWritten === 0) {
                lines.push(`None in this organization yet.`);
            }
            if (notWritten > 0) {
                lines.push(`${plural(notWritten, 'record', 'records')} could not be written. ${reasons[type.key] ?? ''}`.trim());
            }
            if (skipped[type.key]) {
                lines.push(`${skipped[type.key]} more were not exported: one export writes up to 1,000 of each kind. Export again into another folder for the rest.`);
            }

            return { label: type.label, lines, ok: !errors[type.key] && notWritten === 0 };
        });
    }

    get resultTitle() {
        const { total = 0 } = this.result ?? {};
        const attempted = total + Object.values(this.result?.failed ?? {}).reduce((sum, count) => sum + count, 0);
        return attempted > total ? `Exported ${total} of ${attempted} records` : `Exported ${plural(total, 'record', 'records')}`;
    }
}

/** What Fleetbase may do in the pod, as the Solid account sheet lists it. */
const PERMISSION_ROWS = [
    { key: 'read', label: 'Read folders and files', missing: 'Fleetbase cannot read your pod, so the pod stays empty.' },
    { key: 'write', label: 'Create folders and write records', missing: 'Fleetbase cannot write to your pod root, so exports and new folders fail there.' },
    { key: 'write', label: 'Delete folders and files', missing: 'Fleetbase cannot delete in your pod root.' },
];

/**
 * Solid's one page (option A): signed out, how to connect; signed in, the pod. Who the user is and
 * what Fleetbase may do sit in the Solid account sheet (`?account`); a file (`?file`) and the export
 * (`?export`) open in sheets too.
 */
export default class HomeController extends Controller {
    @service hostRouter;
    @service fetch;
    @service notifications;
    @service modalsManager;
    @tracked path = '';
    @tracked file = null;
    @tracked export = null;
    @tracked account = null;
    /** Messages from the sign-in redirect, shown once and then removed from the URL. */
    @tracked error = null;
    @tracked success = null;
    /** A failed sign-in's message, kept on the page after it leaves the URL. */
    @tracked signInError = null;
    @tracked table;
    @tracked filter = '';
    /** The export sheet's state while it is open. */
    @tracked exportState = null;

    /** Delete, on the selection bar while rows are checked (canvas). */
    bulkActions = [{ label: 'Delete', icon: 'trash', inline: true, fn: () => this.deleteSelected() }];

    get isCanvas() {
        return shellState.isCanvas;
    }

    get status() {
        return this.model?.status ?? {};
    }

    get isAuthenticated() {
        return this.status.authenticated === true;
    }

    /** The folder on screen: `{ path, breadcrumbs, contents }`, or `{ error }`. */
    get folder() {
        return this.model?.folder ?? {};
    }

    get hasError() {
        return Boolean(this.folder.error);
    }

    get profile() {
        return this.status.profile ?? {};
    }

    /** The profile name, else the pod's folder name ("fleetbase" for …/fleetbase/), else the pod's host. */
    get displayName() {
        if (this.profile.name) {
            return this.profile.name;
        }
        try {
            const url = new URL(this.profile.pod_url);
            const segments = url.pathname.split('/').filter(Boolean);
            return segments.length ? decodeURIComponent(segments[segments.length - 1]) : url.hostname.split('.')[0];
        } catch {
            return 'Solid user';
        }
    }

    get initial() {
        return this.displayName.charAt(0).toUpperCase();
    }

    /** The Solid server's host, for the account chip. */
    get serverHost() {
        try {
            return new URL(this.status.server).host;
        } catch {
            return this.status.server ?? '';
        }
    }

    get connectedAt() {
        const value = this.status.connected_at;
        if (!value) {
            return null;
        }
        const date = new Date(value);
        return Number.isNaN(date.getTime()) ? null : date.toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
    }

    /** Null when the server reports no access modes (no WAC-Allow): the section is then left out. */
    get permissions() {
        const permissions = this.status.permissions;
        if (!permissions?.known) {
            return null;
        }
        return PERMISSION_ROWS.map((row) => ({ ...row, allowed: permissions[row.key] === true }));
    }

    get homeRoute() {
        return getOwner(this).lookup('route:home');
    }
    queryParams = ['path', 'file', 'export', 'account', 'error', 'success'];

    columns = [
        {
            label: 'Name',
            valuePath: 'name',
            width: '42%',
            cellComponent: 'table/cell/pod-content-name',
            onClick: this.open,
        },
        { label: 'Kind', valuePath: 'kind', width: '22%' },
        { label: 'Size', valuePath: 'sizeLabel', width: '10%' },
        { label: 'Modified', valuePath: 'modifiedLabel', width: '20%' },
        {
            label: '',
            cellComponent: 'table/cell/dropdown',
            ddButtonText: false,
            ddButtonIcon: 'ellipsis-h',
            ddButtonIconPrefix: 'fas',
            ddMenuLabel: 'Actions',
            cellClassNames: 'overflow-visible',
            wrapperClass: 'flex items-center justify-end mx-2',
            width: '6%',
            actions: [
                { label: 'Open', icon: 'eye', fn: this.open },
                { label: 'Copy link', icon: 'link', fn: (item) => this.copyLink(item) },
                { separator: true },
                { label: 'Delete', icon: 'trash', class: '!text-red-600 dark:!text-red-400', iconClass: 'text-red-600 dark:text-red-400', fn: this.deleteItem },
            ],
            sortable: false,
            filterable: false,
            resizable: false,
            searchable: false,
        },
    ];

    get allRows() {
        return (this.folder.contents ?? []).map((item) => ({
            ...item,
            kind: kindLabel(item),
            sizeLabel: item.type === 'folder' ? '—' : formatBytes(item.size),
            modifiedLabel: formatModified(item.modified_at),
            isActive: item.path === this.file,
        }));
    }

    get rows() {
        const filter = this.filter.trim().toLowerCase();
        return filter ? this.allRows.filter((row) => row.name.toLowerCase().includes(filter)) : this.allRows;
    }

    get summary() {
        const items = this.allRows;
        const bytes = items.reduce((sum, item) => sum + (item.type === 'file' && typeof item.size === 'number' ? item.size : 0), 0);
        return `${plural(items.length, 'item', 'items')}${bytes > 0 ? ` · ${formatBytes(bytes)}` : ''}`;
    }

    get breadcrumbs() {
        const crumbs = this.folder.breadcrumbs ?? [];
        return crumbs.map((crumb, index) => ({ ...crumb, isLast: index === crumbs.length - 1 }));
    }

    get folderName() {
        const crumbs = this.folder.breadcrumbs ?? [];
        return crumbs.length ? crumbs[crumbs.length - 1].name : 'pod root';
    }

    /**
     * The table is recreated each time the page renders, and the old one is destroyed when
     * the user leaves; reading `selectedRows` from a destroyed table throws, so it is checked.
     */
    get selected() {
        const table = this.table;
        if (!table || table.isDestroying || table.isDestroyed) {
            return [];
        }
        return table.selectedRows ?? [];
    }

    @action setFilter(event) {
        this.filter = event.target.value;
    }

    @action clearFilter() {
        this.filter = '';
    }

    @action goTo(path) {
        this.hostRouter.transitionTo('console.solid-protocol.home', { queryParams: { path: path || null, file: null } });
    }

    @action open(item) {
        if (item.type === 'folder') {
            return this.goTo(item.path);
        }
        this.file = item.path;
    }

    @action closePreview() {
        this.file = null;
    }

    /** Reads the folder and the Solid status again. */
    @action reload() {
        return this.homeRoute.refreshPod();
    }

    @action openAccount() {
        this.account = true;
    }

    @action closeAccount() {
        this.account = null;
    }

    /**
     * Messages from the sign-in redirect (`?error=` / `?success=`) are shown once and then removed
     * from the URL, so a reload does not show them again. A failed sign-in stays on the page,
     * beside the button that retries it.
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
            this.exportState = null;
            this.notifications.success('Signed out of Solid.');
            yield this.homeRoute.refreshPod();
            // After the reload, so the refresh does not put the sheets' query params back.
            this.account = null;
            this.file = null;
            this.export = null;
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

    @action async copyLink(item) {
        try {
            await navigator.clipboard.writeText(item.url);
            this.notifications.success(`Link to "${item.name}" copied.`);
        } catch {
            this.notifications.warning(`Your browser blocked copying. The link is ${item.url}`);
        }
    }

    /** Opened from the overview's "Export Fleet-Ops records" with `?export=true`. */
    /**
     * The export sheet follows `?export`: the dock's Export records opens it, and it stays in the URL while
     * the sheet is open, so picking another Solid page (which clears it) closes the sheet.
     */
    @action openRequestedExport() {
        // After this render: it has already read what opening or closing the sheet changes.
        next(() => {
            if (this.isDestroying || this.isDestroyed) {
                return;
            }
            if (this.export && !this.exportState) {
                this.exportRecords();
            } else if (!this.export && this.exportState && !this.runExport.isRunning) {
                this.exportState = null;
            }
        });
    }

    @action createFolder() {
        this.modalsManager.show('modals/create-solid-folder', {
            title: 'New folder',
            acceptButtonText: 'Create folder',
            acceptButtonIcon: 'folder-plus',
            location: displayPath(this.path),
            folderName: '',
            confirm: async (modal) => {
                const name = (modal.getOption('folderName') ?? '').trim();
                if (!name) {
                    return this.notifications.warning('Enter a name for the folder.');
                }

                modal.startLoading();
                try {
                    await this.fetch.post('data/folder', { name, path: this.path ?? '' }, NAMESPACE);
                    this.notifications.success(`Folder "${name}" created.`);
                    this.hostRouter.refresh();
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                } finally {
                    modal.stopLoading();
                }
            },
        });
    }

    /** Opens the export sheet for the folder on screen, with each kind counted (only those this user may export). */
    @action exportRecords() {
        const state = new ExportState(this.path ?? '');
        this.exportState = state;
        if (!this.export) {
            this.export = true;
        }

        this.fetch
            .get('data/counts', {}, NAMESPACE)
            .then(({ counts, allowed }) => {
                state.allowed = Array.isArray(allowed) ? allowed : null;
                state.counts = counts ?? {};
                state.selected = EXPORT_TYPES.filter((type) => (counts?.[type.key] ?? 0) > 0 && (state.allowed?.includes(type.key) ?? true)).map((type) => type.key);
            })
            .catch((error) => {
                state.countError = error.message;
                state.counts = {};
            });
    }

    @action closeExport() {
        this.exportState = null;
        this.export = null;
    }

    /** After an export: the folder it went into, with the sheet closed. */
    @action openExportedFolder() {
        const path = this.exportState?.folderPath ?? '';
        this.exportState = null;
        this.export = null;
        this.goTo(path);
    }

    /** Runs the export; the sheet stays open on the result, so the user sees what was written and what failed. */
    @task *runExport() {
        const state = this.exportState;
        if (!state || state.selected.length === 0) {
            return this.notifications.warning('Choose at least one kind of record to export.');
        }
        try {
            state.result = yield this.fetch.post('data/import', { resource_types: state.selected, path: state.folderPath }, NAMESPACE);
            this.hostRouter.refresh();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action deleteItem(item) {
        this.confirmDelete([item]);
    }

    @action deleteSelected() {
        this.confirmDelete(this.selected);
    }

    confirmDelete(items) {
        if (items.length === 0) {
            return;
        }

        const one = items.length === 1 ? items[0] : null;
        const hasFolder = items.some((item) => item.type === 'folder');

        this.modalsManager.confirm({
            title: one ? `Delete "${one.name}"?` : `Delete ${items.length} items?`,
            body: `${hasFolder ? 'Folders are deleted with everything inside them. ' : ''}This removes ${one ? 'it' : 'them'} from your Solid pod and cannot be undone.`,
            acceptButtonText: 'Delete',
            acceptButtonType: 'danger',
            confirm: async (modal) => {
                modal.startLoading();
                try {
                    const { deleted } = await this.fetch.post('data/delete', { paths: items.map((item) => item.path) }, NAMESPACE);
                    const inside = deleted - items.length;
                    const what = one ? `"${one.name}"` : `${items.length} items`;
                    this.notifications.success(`Deleted ${what}${inside > 0 ? `, with ${plural(inside, 'item', 'items')} inside` : ''}.`);
                    modal.done();
                    // After the refresh, which would otherwise restore `file` from the URL.
                    await this.hostRouter.refresh();
                    if (items.some((item) => item.path === this.file || this.file?.startsWith(item.path.endsWith('/') ? item.path : `${item.path}/`))) {
                        this.file = null;
                    }
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }
}

export { formatBytes };
