/* global importScripts */
(function () {
    var m = (self.location && self.location.search ? self.location.search : '').match(/[?&]v=([0-9A-Za-z._-]+)/);
    importScripts('/js/pow-solver.js' + (m ? '?v=' + encodeURIComponent(m[1]) : ''));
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
