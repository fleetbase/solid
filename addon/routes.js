import buildRoutes from 'ember-engines/routes';

export default buildRoutes(function () {
    this.route('home', { path: '/' });
    // The pod browser. `?path=` is the folder, `?file=` the document previewed beside it.
    this.route('data', function () {});
});
