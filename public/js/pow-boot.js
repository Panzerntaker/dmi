(function () {
    // Selesaikan proof-of-work tantangan fallback lalu isi field tersembunyi.
    // U-01: halaman verifikasi sertifikat berdiri sendiri — JANGAN memanggil
    // endpoint captcha pendaftaran (hanya untuk pendaftaran, terikat user).
    // Tombol "Muat ulang CAPTCHA" memuat ulang halaman agar server menerbitkan
    // tantangan baru yang terikat certId.
    var box = document.querySelector('[data-pow-box]');
    if (!box) return;
    var DEFAULT_TTL_MS = 10 * 60 * 1000;
    var status = box.querySelector('[data-pow-status]');
    var answer = box.querySelector('[data-pow-answer]');
    var tokenInput = box.querySelector('input[name="_challenge_token"]');
    var expiryEl = box.querySelector('[data-pow-expiry]');
    var refreshButton = box.querySelector('[data-pow-refresh]');
    var challenge = box.getAttribute('data-pow-challenge') || '';
    var difficulty = parseInt(box.getAttribute('data-pow-difficulty'), 10) || 0;
    var token = tokenInput ? tokenInput.value : '';

    var decodeExpiry = function (raw) {
        if (!raw || typeof atob !== 'function') return 0;
        try {
            var payload = String(raw).split('.')[0];
            if (!payload) return 0;
            payload = payload.replace(/-/g, '+').replace(/_/g, '/');
            while (payload.length % 4) payload += '=';
            var decoded = JSON.parse(atob(payload));
            var exp = parseInt(decoded && decoded.exp, 10);
            var iat = parseInt(decoded && decoded.iat, 10);
            // U-01: TTL dari payload (exp-iat), bukan epoch server vs jam klien
            // yang bisa berbeda beberapa menit dan membuat token tampak mati.
            if (exp > 0 && iat > 0 && exp > iat) return Date.now() + (exp - iat) * 1000;
            return exp > 0 ? Date.now() + DEFAULT_TTL_MS : 0;
        } catch (e) {
            return 0;
        }
    };
    var expiryAt = decodeExpiry(token);
    var isExpired = function () {
        return expiryAt > 0 && Date.now() >= expiryAt;
    };
    var formatClock = function (ms) {
        try {
            return new Date(ms).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
        } catch (e) {
            return new Date(ms).toLocaleTimeString();
        }
    };
    var renderExpiry = function () {
        if (!expiryEl) return;
        if (!expiryAt) {
            expiryEl.textContent = '';
            return;
        }
        if (isExpired()) {
            expiryEl.textContent = 'Tantangan sudah kedaluwarsa. Klik "Muat ulang CAPTCHA" untuk mendapatkan tantangan baru.';
            expiryEl.style.color = 'var(--danger, #b42318)';
        } else {
            expiryEl.textContent = 'Tantangan berlaku hingga ' + formatClock(expiryAt) + ' (waktu lokal).';
        }
    };
    var markExpired = function () {
        if (answer) answer.value = '';
        if (status) status.textContent = 'Tantangan sudah kedaluwarsa. Klik "Muat ulang CAPTCHA" atau muat ulang halaman.';
        renderExpiry();
    };

    if (refreshButton) {
        refreshButton.addEventListener('click', function () {
            window.location.reload();
        });
    }

    renderExpiry();
    if (expiryAt) {
        window.setTimeout(function () {
            if (isExpired()) markExpired();
        }, Math.max(0, expiryAt - Date.now()));
    }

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
            if (isExpired()) {
                markExpired();
                return;
            }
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
                var nonce = null;
                try {
                    nonce = window.DmiPow.solve(challenge, difficulty);
                } catch (e) {
                    nonce = null;
                }
                finish(nonce);
            }, 0);
        }
    };

    boot();
})();
