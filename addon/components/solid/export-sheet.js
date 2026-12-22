import Component from '@glimmer/component';
import { action } from '@ember/object';

/**
 * `Solid::ExportSheet @state @onClose @onExport @onOpenFolder @isRunning` — the export, as a sheet over
 * the pod list. `@state` is the controller's `ExportState` (kinds, counts, what the user may export, the result).
 */
export default class SolidExportSheetComponent extends Component {
    @action toggle(key) {
        this.args.state.toggle(key);
    }
}
