import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { restartableTask } from 'ember-concurrency';
import highlightTurtle, { TOKEN_CLASSES } from '../../utils/highlight-turtle';
import { kindLabel, isTurtle, formatBytes, formatModified } from '../../utils/pod-item';

/**
 * The document beside the pod list: its details, actions and a preview. Text is shown up to
 * 256 KB (the API's limit); Turtle is highlighted.
 */
export default class SolidFilePreviewComponent extends Component {
    @service fetch;
    @service notifications;
    @tracked file = null;
    @tracked error = null;

    get name() {
        return this.file?.name ?? (this.args.path ?? '').split('/').pop();
    }

    get details() {
        const file = this.file;
        if (!file) {
            return [];
        }
        return [
            { label: 'Kind', value: kindLabel({ ...file, type: 'file' }) },
            { label: 'Size', value: formatBytes(file.size) },
            { label: 'Modified', value: formatModified(file.modified_at) },
            { label: 'Location', value: file.url, mono: true },
        ];
    }

    get tokens() {
        const content = this.file?.content;
        if (typeof content !== 'string') {
            return null;
        }
        const tokens = isTurtle(this.file) ? highlightTurtle(content) : [{ text: content, kind: 'plain' }];
        return tokens.map((token) => ({ ...token, class: TOKEN_CLASSES[token.kind] }));
    }

    @restartableTask *load() {
        this.file = null;
        this.error = null;
        if (!this.args.path) {
            return;
        }
        try {
            this.file = yield this.fetch.get('data/file', { path: this.args.path }, { namespace: 'solid/int/v1' });
        } catch (error) {
            this.error = error.message;
        }
    }

    @action async copyLink() {
        try {
            await navigator.clipboard.writeText(this.file.url);
            this.notifications.success('Link copied.');
        } catch {
            this.notifications.warning(`Your browser blocked copying. The link is ${this.file.url}`);
        }
    }

    @action openOnServer() {
        window.open(this.file.url, '_blank', 'noopener');
    }

    @action delete() {
        this.args.onDelete?.({ ...this.file, type: 'file', path: this.args.path });
    }
}
