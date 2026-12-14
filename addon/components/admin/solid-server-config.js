import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

const NAMESPACE = { namespace: 'solid/int/v1' };

/** Public Solid servers an administrator can pick in one click. */
export const PRESETS = [
    { key: 'solidcommunity', label: 'solidcommunity.net', url: 'https://solidcommunity.net/', issuer: '' },
    { key: 'solidweb', label: 'solidweb.org', url: 'https://solidweb.org/', issuer: '' },
    { key: 'inrupt', label: 'Inrupt PodSpaces', url: 'https://storage.inrupt.com/', issuer: 'https://login.inrupt.com/' },
];

/**
 * Split a Server URL into what the API stores: host, port and HTTPS. A value typed without a
 * scheme is taken as https. Returns null when it is not a usable URL.
 */
export function parseServerUrl(value) {
    const text = (value ?? '').trim();
    if (!text) {
        return null;
    }
    try {
        const url = new URL(/^[a-z][a-z0-9+.-]*:\/\//i.test(text) ? text : `https://${text}`);
        if (!['http:', 'https:'].includes(url.protocol) || !url.hostname) {
            return null;
        }
        const secure = url.protocol === 'https:';
        return { host: url.hostname, port: url.port ? Number(url.port) : secure ? 443 : 80, secure };
    } catch {
        return null;
    }
}

export default class AdminSolidServerConfigComponent extends Component {
    @service fetch;
    @service notifications;
    @tracked url = '';
    @tracked issuer = '';
    @tracked signedInUsers = 0;
    @tracked loadError = null;
    @tracked testResult = null;
    @tracked showAdvanced = false;

    constructor() {
        super(...arguments);
        this.loadServerConfig.perform();
    }

    get presets() {
        const url = this.url.trim();
        const active = PRESETS.find((preset) => preset.url === url);
        return [...PRESETS.map((preset) => ({ ...preset, active: preset === active })), { key: 'self-hosted', label: 'Self-hosted', url: '', issuer: '', active: !active }];
    }

    get parsed() {
        return parseServerUrl(this.url);
    }

    get urlError() {
        return this.url.trim() && !this.parsed ? 'Enter a full address, for example https://solid.example.com/ or http://localhost:3000/.' : null;
    }

    get isInsecure() {
        return this.parsed?.secure === false;
    }

    get signedInUsersText() {
        const count = this.signedInUsers;
        if (count === 0) {
            return 'No users are signed in to Solid yet.';
        }
        return `${count} ${count === 1 ? 'user is' : 'users are'} signed in to Solid. Changing the server signs them out of Solid; they sign in again from Solid, Overview.`;
    }

    get testChecks() {
        return (this.testResult?.checks ?? []).map((check) => ({
            ...check,
            icon: { pass: 'circle-check', warn: 'triangle-exclamation', fail: 'circle-xmark', skipped: 'circle-minus' }[check.status],
            iconClass: { pass: 'text-green-500', warn: 'text-amber-500', fail: 'text-red-500', skipped: 'text-gray-400' }[check.status],
        }));
    }

    payload() {
        const parsed = this.parsed;
        return { server: { host: parsed.host, port: parsed.port, secure: parsed.secure, issuer: this.issuer.trim() } };
    }

    @action pickPreset(preset) {
        this.url = preset.url;
        this.issuer = preset.issuer;
        this.showAdvanced = preset.issuer !== '';
        this.testResult = null;
    }

    @action setUrl(event) {
        this.url = event.target.value;
        this.testResult = null;
    }

    @action setIssuer(event) {
        this.issuer = event.target.value;
        this.testResult = null;
    }

    @action toggleAdvanced() {
        this.showAdvanced = !this.showAdvanced;
    }

    @task *loadServerConfig() {
        try {
            const config = yield this.fetch.get('server-config', {}, NAMESPACE);
            this.url = config.url ?? '';
            this.issuer = config.issuer ?? '';
            this.showAdvanced = Boolean(config.issuer);
            this.signedInUsers = config.signed_in_users ?? 0;
        } catch (error) {
            this.loadError = error.message;
        }
    }

    @task *testConnection() {
        if (!this.parsed) {
            return this.notifications.warning(this.urlError ?? 'Enter the Solid server URL first.');
        }
        try {
            this.testResult = yield this.fetch.post('server-config/test', this.payload(), NAMESPACE);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task *saveServerConfig() {
        if (!this.parsed) {
            return this.notifications.warning(this.urlError ?? 'Enter the Solid server URL first.');
        }
        try {
            yield this.fetch.post('server-config', this.payload(), NAMESPACE);
            yield this.loadServerConfig.perform();
            this.notifications.success('Solid server settings saved.');
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}
