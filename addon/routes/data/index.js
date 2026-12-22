import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/** The pod moved to Solid's own page; links to the old Pod data page land there, in the same folder. */
export default class DataIndexRoute extends Route {
    @service hostRouter;

    beforeModel(transition) {
        const { path, file, export: exporting } = transition.to?.queryParams ?? {};
        return this.hostRouter.transitionTo('console.solid-protocol.home', { queryParams: { path: path ?? null, file: file ?? null, export: exporting ?? null } });
    }
}
