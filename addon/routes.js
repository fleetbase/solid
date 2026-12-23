import buildRoutes from 'ember-engines/routes';

export default buildRoutes(function () {
    // The pod: `?path=` is the folder, `?file=` the document open in a sheet, `?account` the Solid
    // account sheet, `?export` the export sheet. Signed out, the same page says how to connect.
    this.route('home', { path: '/' });
    // Where the pod used to be (links, saved tabs): sends them on to the pod.
    this.route('data', function () {});
});
