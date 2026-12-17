/* global importScripts */
(function () {
    var params = new URLSearchParams(self.location && self.location.search ? self.location.search : '');
    var solverV = params.get('solver') || params.get('v') || '';
    importScripts('/js/pow-solver.js' + (solverV ? '?v=' + encodeURIComponent(solverV) : ''));
})();

self.addEventListener('message', function (event) {
    var data = event && event.data ? event.data : {};
    var id = data.id || 0;
    var nonce = '';
    try {
        if (self.DmiPow && typeof self.DmiPow.solve === 'function') {
            nonce = self.DmiPow.solve(data.challenge || '', data.difficulty || 0);
        }
    } catch (err) {
        nonce = '';
    }
    self.postMessage({ id: id, nonce: nonce || '' });
});
