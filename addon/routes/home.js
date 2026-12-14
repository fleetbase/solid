import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

export default class HomeRoute extends Route {
    @service fetch;

    queryParams = {
        error: { refreshModel: false },
        success: { refreshModel: false },
    };

    model() {
        return this.fetch.get('authentication-status', {}, { namespace: 'solid/int/v1' }).catch((error) => ({ authenticated: false, error: error.message }));
    }
}
