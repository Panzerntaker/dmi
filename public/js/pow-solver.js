/**
 * Proof-of-work solver untuk tantangan verifikasi sertifikat.
 *
 * Tantangan dari server: `challenge` (32 karakter hex) dan `difficulty` (jumlah
 * bit nol di awal). Klien harus mencari `nonce` sehingga
 * SHA-256(challenge + nonce) memiliki `difficulty` bit nol di depan.
 *
 * Optimasi: challenge 32 byte + nonce 16 byte = tepat 48 byte, sehingga pesan
 * selalu muat dalam SATU blok SHA-256 (64 byte). Delapan word pertama konstan
 * (challenge), empat word berikutnya berubah (nonce), dan blok padding-nya
 * tetap. Jadi kita hanya perlu menghitung ulang blok tunggal per percobaan —
 * bukan menginisialisasi ulang seluruh state hash.
 *
 * Tanpa berkas ini, formulir fallback tidak akan pernah bisa diselesaikan.
 */
(function (global) {
    'use strict';

    var K = [
        0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
        0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
        0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
        0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
        0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
        0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
        0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
        0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2
    ];

    var H0 = 0x6a09e667, H1 = 0xbb67ae85, H2 = 0x3c6ef372, H3 = 0xa54ff53a;
    var H4 = 0x510e527f, H5 = 0x9b05688c, H6 = 0x1f83d9ab, H7 = 0x5be0cd19;

    function rotr(x, n) {
        return (x >>> n) | (x << (32 - n));
    }

    /**
     * Hitung satu blok SHA-256 dan kembalikan word pertama hasil hash
     * (H0 + a). Word ini memuat 32 bit teratas digest, jadi pemeriksaan
     * kesulitan cukup satu operasi shift — tanpa hash kedua.
     *
     * @param {Int32Array} W buffer 64 word (dipakai ulang antar percobaan)
     * @returns {number} word pertama digest
     */
    function blockHeadWord(W) {
        var i, s0, s1, ch, maj, t1, t2;
        var a = H0, b = H1, c = H2, d = H3, e = H4, f = H5, g = H6, h = H7;

        for (i = 16; i < 64; i++) {
            s0 = rotr(W[i - 15], 7) ^ rotr(W[i - 15], 18) ^ (W[i - 15] >>> 3);
            s1 = rotr(W[i - 2], 17) ^ rotr(W[i - 2], 19) ^ (W[i - 2] >>> 10);
            W[i] = (W[i - 16] + s0 + W[i - 7] + s1) | 0;
        }

        for (i = 0; i < 64; i++) {
            s1 = rotr(e, 6) ^ rotr(e, 11) ^ rotr(e, 25);
            ch = (e & f) ^ (~e & g);
            t1 = (h + s1 + ch + K[i] + W[i]) | 0;
            s0 = rotr(a, 2) ^ rotr(a, 13) ^ rotr(a, 22);
            maj = (a & b) ^ (a & c) ^ (b & c);
            t2 = (s0 + maj) | 0;

            h = g; g = f; f = e; e = (d + t1) | 0;
            d = c; c = b; b = a; a = (t1 + t2) | 0;
        }

        return (H0 + a) | 0;
    }

    /**
     * Empat karakter ASCII -> satu word big-endian.
     *
     * Server menghitung hash('sha256', $challenge.$nonce) atas STRING ASCII
     * (challenge 32 karakter hex + nonce 16 karakter hex = 48 byte), bukan atas
     * byte hasil decode hex. Jadi word disusun dari kode karakter, bukan hex pair.
     */
    function asciiWord(str, offset) {
        return ((str.charCodeAt(offset) << 24) |
            (str.charCodeAt(offset + 1) << 16) |
            (str.charCodeAt(offset + 2) << 8) |
            str.charCodeAt(offset + 3)) | 0;
    }

    /**
     * Cari nonce yang memenuhi kesulitan.
     *
     * @param {string} challenge 32 karakter hex dari server
     * @param {number} difficulty jumlah bit nol di awal (1..32)
     * @param {number} [maxAttempts] batas percobaan (default 2^26)
     * @returns {string|null} nonce 16 karakter hex, atau null bila menyerah
     */
    function solve(challenge, difficulty, maxAttempts) {
        var bits = Math.max(1, Math.min(32, parseInt(difficulty, 10) || 0));
        var clean = String(challenge || '').toLowerCase();

        if (!/^[0-9a-f]{32}$/.test(clean)) {
            return null;
        }

        var limit = maxAttempts || 67108864; // 2^26
        var W = new Int32Array(64);

        // Word 0..7: 32 byte challenge (konstan sepanjang pencarian).
        for (var w = 0; w < 8; w++) {
            W[w] = asciiWord(clean, w * 4);
        }

        // Word 12..15: padding tetap untuk pesan 48 byte (0x80, 0, 0, 384).
        W[12] = 0x80000000 | 0;
        W[13] = 0;
        W[14] = 0;
        W[15] = 384;

        // `bits` bit teratas word pertama harus nol -> head >>> (32 - bits) === 0.
        var shift = 32 - bits;

        // Nonce = 16 karakter ASCII. Hanya 8 karakter pertama yang bervariasi
        // (pencacah hex); 8 karakter sisanya konstanta '0' -> 0x30303030.
        W[10] = 0x30303030;
        W[11] = 0x30303030;

        for (var n = 0; n < limit; n++) {
            var counter = ('0000000' + n.toString(16)).slice(-8);
            var nonce = counter + '00000000';

            W[8] = asciiWord(nonce, 0);
            W[9] = asciiWord(nonce, 4);

            if ((blockHeadWord(W) >>> shift) === 0) {
                return nonce;
            }
        }

        return null;
    }

    /**
     * Verifikasi penuh (dipakai sebagai filter tahap kedua dan untuk pengujian).
     * Memakai crypto.subtle bila tersedia, jika tidak memakai implementasi blok tunggal.
     */
    function verify(challenge, nonce, difficulty) {
        var bits = Math.max(1, Math.min(32, parseInt(difficulty, 10) || 0));
        var clean = String(challenge || '').toLowerCase();
        var hex = String(nonce || '').toLowerCase();

        if (!/^[0-9a-f]{32}$/.test(clean) || !/^[0-9a-f]{16}$/.test(hex)) {
            return false;
        }

        var W = new Int32Array(64);
        for (var w = 0; w < 8; w++) {
            W[w] = asciiWord(clean, w * 4);
        }
        W[8] = asciiWord(hex, 0);
        W[9] = asciiWord(hex, 4);
        W[10] = asciiWord(hex, 8);
        W[11] = asciiWord(hex, 12);
        W[12] = 0x80000000 | 0;
        W[13] = 0;
        W[14] = 0;
        W[15] = 384;

        return (blockHeadWord(W) >>> (32 - bits)) === 0;
    }

    function fullHashSatisfies(message, bits) {
        var bytes = [];
        for (var i = 0; i < message.length; i++) {
            bytes.push(message.charCodeAt(i) & 0xff);
        }
        var hash = sha256Bytes(bytes);
        var need = bits >>> 3;
        for (var j = 0; j < need; j++) {
            if (hash[j] !== 0) {
                return false;
            }
        }
        var rest = bits & 7;
        if (rest === 0) {
            return true;
        }
        var mask = (0xff << (8 - rest)) & 0xff;
        return (hash[need] & mask) === 0;
    }

    /** SHA-256 umum (multi-blok) untuk verifikasi akhir. */
    function sha256Bytes(bytes) {
        var H = [H0, H1, H2, H3, H4, H5, H6, H7];
        var msg = bytes.slice();
        var bitLen = msg.length * 8;

        msg.push(0x80);
        while (msg.length % 64 !== 56) {
            msg.push(0);
        }
        msg.push((bitLen >>> 24) & 0xff, (bitLen >>> 16) & 0xff, (bitLen >>> 8) & 0xff, bitLen & 0xff);

        var w = new Int32Array(64);
        for (var off = 0; off < msg.length; off += 64) {
            for (var i = 0; i < 16; i++) {
                w[i] = ((msg[off + i * 4] << 24) | (msg[off + i * 4 + 1] << 16) |
                    (msg[off + i * 4 + 2] << 8) | msg[off + i * 4 + 3]) | 0;
            }
            for (i = 16; i < 64; i++) {
                var s0 = rotr(w[i - 15], 7) ^ rotr(w[i - 15], 18) ^ (w[i - 15] >>> 3);
                var s1 = rotr(w[i - 2], 17) ^ rotr(w[i - 2], 19) ^ (w[i - 2] >>> 10);
                w[i] = (w[i - 16] + s0 + w[i - 7] + s1) | 0;
            }

            var a = H[0], b = H[1], c = H[2], d = H[3], e = H[4], f = H[5], g = H[6], h = H[7];
            for (i = 0; i < 64; i++) {
                var S1 = rotr(e, 6) ^ rotr(e, 11) ^ rotr(e, 25);
                var ch = (e & f) ^ (~e & g);
                var t1 = (h + S1 + ch + K[i] + w[i]) | 0;
                var S0 = rotr(a, 2) ^ rotr(a, 13) ^ rotr(a, 22);
                var maj = (a & b) ^ (a & c) ^ (b & c);
                var t2 = (S0 + maj) | 0;
                h = g; g = f; f = e; e = (d + t1) | 0;
                d = c; c = b; b = a; a = (t1 + t2) | 0;
            }
            H[0] = (H[0] + a) | 0; H[1] = (H[1] + b) | 0; H[2] = (H[2] + c) | 0; H[3] = (H[3] + d) | 0;
            H[4] = (H[4] + e) | 0; H[5] = (H[5] + f) | 0; H[6] = (H[6] + g) | 0; H[7] = (H[7] + h) | 0;
        }

        var out = [];
        for (var k = 0; k < 8; k++) {
            out.push((H[k] >>> 24) & 0xff, (H[k] >>> 16) & 0xff, (H[k] >>> 8) & 0xff, H[k] & 0xff);
        }
        return out;
    }

    var workerSeq = 0;
    var solverVersion = (function () {
        try {
            var cs = global.document && global.document.currentScript;
            var src = cs && cs.src ? String(cs.src) : '';
            var m = src.match(/[?&]v=([0-9A-Za-z._-]+)/);
            return m ? m[1] : '';
        } catch (err) {
            return '';
        }
    })();
    var workerVersion = (function () {
        try {
            var cs = global.document && global.document.currentScript;
            var explicitWorkerVersion = cs && cs.getAttribute ? cs.getAttribute('data-worker-v') : '';
            return explicitWorkerVersion || solverVersion;
        } catch (err) {
            return solverVersion;
        }
    })();

    /**
     * Selesaikan PoW secara asinkron di Web Worker agar UI tetap responsif.
     * Jatuh kembali ke solve() di main thread bila Worker gagal atau timeout.
     */
    function solveAsync(challenge, difficulty, callback) {
        var done = typeof callback === 'function' ? callback : function () {};
        var finished = false;
        var timer = null;
        var finish = function (nonce) {
            if (finished) return;
            finished = true;
            if (timer !== null) {
                global.clearTimeout(timer);
                timer = null;
            }
            done(nonce || '');
        };
        if (typeof global.Worker === 'function' && typeof global.document !== 'undefined') {
            try {
                var seq = ++workerSeq;
                var workerUrl = '/js/pow-worker.js' + (workerVersion ? '?v=' + encodeURIComponent(workerVersion) : '')
                    + (solverVersion ? (workerVersion ? '&' : '?') + 'solver=' + encodeURIComponent(solverVersion) : '');
                var worker = new global.Worker(workerUrl);
                var fallback = function () {
                    worker.terminate();
                    global.setTimeout(function () { finish(solve(challenge, difficulty)); }, 0);
                };
                timer = global.setTimeout(fallback, 30000);
                worker.addEventListener('message', function (event) {
                    if (!event || !event.data || event.data.id !== seq) return;
                    worker.terminate();
                    finish(event.data.nonce || '');
                });
                worker.addEventListener('error', fallback);
                worker.postMessage({ id: seq, challenge: challenge, difficulty: difficulty });
                return;
            } catch (err) {
                // Fallback ke main thread di bawah.
            }
        }
        global.setTimeout(function () {
            finish(solve(challenge, difficulty));
        }, 0);
    }

    global.DmiPow = { solve: solve, solveAsync: solveAsync, verify: verify };
})(typeof window !== 'undefined' ? window : this);
