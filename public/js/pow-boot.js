(function () {
    // Selesaikan proof-of-work tantangan fallback lalu isi field tersembunyi.
    var box = document.querySelector('[data-pow-box]');
    if (!box) return;
    var status = box.querySelector('[data-pow-status]');
    var answer = box.querySelector('[data-pow-answer]');
    var challenge = box.getAttribute('data-pow-challenge') || '';
    var difficulty = parseInt(box.getAttribute('data-pow-difficulty'), 10) || 0;

    // pow-solver.js di <head> memakai `defer`, jadi ia baru dieksekusi SETELAH
    // dokumen selesai diparse — sementara skrip inline ini berjalan saat parsing.
    // Tanpa penantian, window.DmiPow masih undefined dan status tertinggal di
    // "Menghitung bukti kerja…" selamanya: tantangan tidak pernah terpecahkan
    // dan setiap orang yang lewat ambang pencarian tidak bisa memverifikasi.
    var waited = 0;
    var boot = function () {
        if (!window.DmiPow) {
            waited += 100;
            if (waited < 10000) {
                window.setTimeout(boot, 100);
            } else if (status) {
                status.textContent = 'Gagal memuat penghitung bukti kerja. Muat ulang halaman.';
            }
            return;
        }

        var finish = function (nonce) {
            if (!nonce) {
                if (status) status.textContent = 'Gagal menghitung bukti kerja. Muat ulang halaman.';
                return;
            }
            if (answer) answer.value = nonce;
            if (status) status.textContent = 'Bukti kerja selesai. Klik Verifikasi untuk melanjutkan.';
        };
        if (typeof window.DmiPow.solveAsync === 'function') {
            window.DmiPow.solveAsync(challenge, difficulty, finish);
        } else {
            window.setTimeout(function () {
                finish(window.DmiPow.solve(challenge, difficulty));
            }, 0);
        }
    };

    boot();
})();
