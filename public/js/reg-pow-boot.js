(function () {
    var boxes = document.querySelectorAll('[data-reg-pow-box]');
    boxes.forEach(function (box) {
        var status = box.querySelector('[data-reg-pow-status]');
        var answer = box.querySelector('[data-reg-pow-answer]');
        var challenge = box.getAttribute('data-reg-pow-challenge') || '';
        var difficulty = parseInt(box.getAttribute('data-reg-pow-difficulty'), 10) || 0;
        var waited = 0;
        var boot = function () {
            if (!window.DmiPow) {
                waited += 100;
                if (waited < 10000) {
                    window.setTimeout(boot, 100);
                } else if (status) {
                    status.textContent = 'Gagal memuat penghitung verifikasi. Muat ulang halaman.';
                }
                return;
            }
            window.setTimeout(function () {
                var nonce = window.DmiPow.solve(challenge, difficulty);
                if (!nonce) {
                    if (status) status.textContent = 'Gagal menghitung verifikasi. Muat ulang halaman.';
                    return;
                }
                if (answer) answer.value = nonce;
                if (status) status.textContent = 'Verifikasi anti-bot selesai.';
            }, 0);
        };
        boot();
    });
})();
