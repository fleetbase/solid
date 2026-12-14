import Component from '@glimmer/component';
import { action } from '@ember/object';

export default class TableCellPodContentNameComponent extends Component {
    @action onClick(event) {
        event?.preventDefault?.();

        const { column, row } = this.args;
        if (typeof column?.onClick === 'function') {
            column.onClick(row);
        }
    }
}
