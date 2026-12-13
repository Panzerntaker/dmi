(function () {
    var boxes = document.querySelectorAll('[data-reg-pow-box]');
    boxes.forEach(function (box) {
        var status = box.querySelector('[data-reg-pow-status]');
        var answer = box.querySelector('[data-reg-pow-answer]');
        var challenge = box.getAttribute('data-reg-pow-challenge') || '';
        var difficulty = parseInt(box.getAttribute('data-reg-pow-difficulty'), 10) || 0;
        var solved = false;
        var pendingSubmit = false;
        var pendingSubmitter = null;

        var form = box.closest('form');
        // Submit sebelum PoW selesai tidak boleh terkirim dengan answer kosong:
        // tahan submit, selesaikan solver sinkron, lalu lanjutkan sekali.
        if (form) {
            var setSubmitDisabled = function (disabled) {
                form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function (btn) {
                    btn.disabled = disabled;
                });
            };
            var unlockSubmit = function () {
                setSubmitDisabled(false);
            };
            var finishSolve = function () {
                solved = true;
                if (status) status.textContent = 'Verifikasi anti-bot selesai.';
                unlockSubmit();
            };
            var lockSubmit = function () {
                setSubmitDisabled(true);
            };
            lockSubmit();
            form.addEventListener('submit', function (event) {
                if (solved) {
                    // Klik ganda setelah solved: kunci submitter agar tidak
                    // ada POST kedua yang ditolak 422 replay.
                    window.setTimeout(lockSubmit, 0);
                    return;
                }
                if (pendingSubmit) {
                    return;
                }
                if (answer && answer.value !== '') {
                    solved = true;
                    return;
                }
                event.preventDefault();
                lockSubmit();
                if (!window.DmiPow) {
                    if (status) status.textContent = 'Menghitung verifikasi…';
                    pendingSubmit = true;
                    return;
                }
                pendingSubmit = true;
                pendingSubmitter = event.submitter || null;
                var nonce = window.DmiPow.solve(challenge, difficulty);
                if (!nonce) {
                    pendingSubmit = false;
                    unlockSubmit();
                    if (status) status.textContent = 'Gagal menghitung verifikasi. Muat ulang halaman.';
                    return;
                }
                if (answer) answer.value = nonce;
                finishSolve();
                lockSubmit();
                // W38 L-01b: guard capture theme.js sudah menandai _submitted
                // pada submit pra-solve; submit internal ini POST pertama yang
                // nyata — lepas tanda agar tidak ditelan guard.
                delete form.dataset._submitted;
                form.requestSubmit(pendingSubmitter || undefined);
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
                if (typeof finishSolve === 'function') {
                    finishSolve();
                } else {
                    solved = true;
                    if (status) status.textContent = 'Verifikasi anti-bot selesai.';
                }
                if (pendingSubmit && form) {
                    pendingSubmit = false;
                    lockSubmit();
                    // W38 L-01b: lepas tanda guard theme.js (sama seperti jalur sync).
                    delete form.dataset._submitted;
                    form.requestSubmit(pendingSubmitter || undefined);
                }
            }, 0);
        };
        boot();
    });
})();
