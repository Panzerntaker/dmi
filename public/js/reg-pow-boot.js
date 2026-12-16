(function () {
    var boxes = document.querySelectorAll('[data-reg-pow-box]');
    boxes.forEach(function (box) {
        var status = box.querySelector('[data-reg-pow-status]');
        var answer = box.querySelector('[data-reg-pow-answer]');
        var challenge = box.getAttribute('data-reg-pow-challenge') || '';
        var difficulty = parseInt(box.getAttribute('data-reg-pow-difficulty'), 10) || 0;
        var solved = false;
        var solving = false;
        var bootFailed = false;
        var pendingSubmit = false;
        var pendingSubmitter = null;

        var form = box.closest('form');
        var setSubmitDisabled = function (disabled) {
            if (!form) return;
            form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function (btn) {
                btn.disabled = disabled;
            });
        };
        var unlockSubmit = function () { setSubmitDisabled(false); };
        var lockSubmit = function () { setSubmitDisabled(true); };
        var finishSolve = function (nonce) {
            solving = false;
            if (!nonce) {
                pendingSubmit = false;
                unlockSubmit();
                if (status) status.textContent = 'Gagal menghitung verifikasi. Muat ulang halaman.';
                return;
            }
            if (answer) answer.value = nonce;
            solved = true;
            if (status) status.textContent = 'Verifikasi anti-bot selesai.';
            unlockSubmit();
            if (pendingSubmit && form) {
                pendingSubmit = false;
                lockSubmit();
                // Guard capture theme.js sudah menandai _submitted
                // pada submit pra-solve; submit internal ini POST pertama yang
                // nyata — lepas tanda agar tidak ditelan guard.
                delete form.dataset._submitted;
                form.requestSubmit(pendingSubmitter || undefined);
            }
        };
        var startSolve = function () {
            if (solved || solving || !window.DmiPow) return;
            solving = true;
            if (typeof window.DmiPow.solveAsync === 'function') {
                window.DmiPow.solveAsync(challenge, difficulty, finishSolve);
            } else {
                window.setTimeout(function () {
                    finishSolve(window.DmiPow.solve(challenge, difficulty));
                }, 0);
            }
        };

        if (form) {
            lockSubmit();
            form.addEventListener('submit', function (event) {
                if (solved) {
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
                if (!window.DmiPow && bootFailed) {
                    unlockSubmit();
                    if (status) status.textContent = 'Gagal memuat penghitung verifikasi. Muat ulang halaman.';
                    return;
                }
                lockSubmit();
                pendingSubmit = true;
                pendingSubmitter = event.submitter || null;
                if (status) status.textContent = 'Menghitung verifikasi…';
                startSolve();
            });
        }

        var waited = 0;
        var boot = function () {
            if (!window.DmiPow) {
                waited += 100;
                if (waited < 10000) {
                    window.setTimeout(boot, 100);
                } else {
                    bootFailed = true;
                    pendingSubmit = false;
                    unlockSubmit();
                    if (status) status.textContent = 'Gagal memuat penghitung verifikasi. Muat ulang halaman.';
                }
                return;
            }
            startSolve();
        };
        boot();
    });
})();
