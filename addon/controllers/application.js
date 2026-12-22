import Controller from '@ember/controller';
import { shellState } from '@fleetbase/ember-ui/services/shell';

export default class ApplicationController extends Controller {
    /** On the canvas the dock's flyout lists Solid's pages (its header shortcuts), so no sidebar is yielded. */
    get isCanvas() {
        return shellState.isCanvas;
    }
}
