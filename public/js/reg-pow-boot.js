(function () {
    var boxes = document.querySelectorAll('[data-reg-pow-box]');
    boxes.forEach(function (box) {
        var status = box.querySelector('[data-reg-pow-status]');
        var answer = box.querySelector('[data-reg-pow-answer]');
        var challenge = box.getAttribute('data-reg-pow-challenge') || '';
        var difficulty = parseInt(box.getAttribute('data-reg-pow-difficulty'), 10) || 0;
        var solved = false;
        var pendingSubmit = false;

        var form = box.closest('form');
        // Submit sebelum PoW selesai tidak boleh terkirim dengan answer kosong:
        // tahan submit, selesaikan solver sinkron, lalu lanjutkan sekali.
        if (form) {
            form.addEventListener('submit', function (event) {
                if (solved || pendingSubmit) {
                    return;
                }
                if (answer && answer.value !== '') {
                    solved = true;
                    return;
                }
                event.preventDefault();
                if (!window.DmiPow) {
                    if (status) status.textContent = 'Menghitung verifikasi…';
                    pendingSubmit = true;
                    return;
                }
                pendingSubmit = true;
                var nonce = window.DmiPow.solve(challenge, difficulty);
                if (!nonce) {
                    pendingSubmit = false;
                    if (status) status.textContent = 'Gagal menghitung verifikasi. Muat ulang halaman.';
                    return;
                }
                if (answer) answer.value = nonce;
                solved = true;
                if (status) status.textContent = 'Verifikasi anti-bot selesai.';
                form.requestSubmit();
            });
        }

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
                solved = true;
                if (status) status.textContent = 'Verifikasi anti-bot selesai.';
                if (pendingSubmit && form) {
                    pendingSubmit = false;
                    form.requestSubmit();
                }
            }, 0);
        };
        boot();
    });
})();
