import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

export default class DataIndexRoute extends Route {
    @service fetch;

    queryParams = {
        path: { refreshModel: true },
    };

    model({ path }) {
        return this.fetch.get('data', { path: path ?? '' }, { namespace: 'solid/int/v1' }).catch((error) => ({ error: error.message, path: path ?? '', breadcrumbs: [], contents: [] }));
    }

    /** The table belongs to the page being left; the next render sets up a new one. */
    resetController(controller, isExiting) {
        controller.table = null;
        controller.filter = '';
        if (isExiting) {
            controller.file = null;
        }
    }
}
