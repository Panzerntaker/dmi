/* ==========================================================================
   Renderer Sertifikat Digital WebP (1400x990) & SHA-256 — Identik OG
   Cermin vanilla JS dari src/utils/certificateTemplate.ts & certificateExport.ts
   ========================================================================== */
(function (global) {
    'use strict';

    var W = 1400;
    var H = 990;
    var MAX_BYTES = 70 * 1024;
    var TIERS = [
        { width: 1400, height: 990, qualities: [0.86, 0.8, 0.74, 0.68, 0.62] },
        { width: 1260, height: 891, qualities: [0.82, 0.74, 0.66, 0.58] },
        { width: 1100, height: 778, qualities: [0.78, 0.68, 0.58, 0.48] }
    ];

    var cachedBrandPromise = null;

    function loadBrandMark() {
        if (!cachedBrandPromise) {
            cachedBrandPromise = new Promise(function (resolve) {
                var img = new Image();
                img.crossOrigin = 'anonymous';
                img.onload = function () { resolve(img); };
                img.onerror = function () { resolve(null); };
                img.src = '/images/dmi-brand-mark.png';
            });
        }
        return cachedBrandPromise;
    }

    function roundRect(ctx, x, y, w, h, r) {
        ctx.beginPath();
        ctx.moveTo(x + r, y);
        ctx.lineTo(x + w - r, y);
        ctx.quadraticCurveTo(x + w, y, x + w, y + r);
        ctx.lineTo(x + w, y + h - r);
        ctx.quadraticCurveTo(x + w, y + h, x + w - r, y + h);
        ctx.lineTo(x + r, y + h);
        ctx.quadraticCurveTo(x, y + h, x, y + h - r);
        ctx.lineTo(x, y + r);
        ctx.quadraticCurveTo(x, y, x + r, y);
        ctx.closePath();
    }

    function drawWrapped(ctx, text, cx, startY, maxWidth, lineHeight) {
        var words = String(text || '').split(/\s+/);
        var lines = [];
        var current = '';
        for (var i = 0; i < words.length; i++) {
            var word = words[i];
            var cand = current ? current + ' ' + word : word;
            if (ctx.measureText(cand).width > maxWidth && current) {
                lines.push(current);
                current = word;
            } else {
                current = cand;
            }
        }
        if (current) lines.push(current);
        for (var j = 0; j < lines.length; j++) {
            ctx.fillText(lines[j], cx, startY + j * lineHeight);
        }
    }

    function groupHash(hex) {
        return String(hex || '').trim().toUpperCase().replace(/(.{8})/g, '$1 ').trim();
    }

    function sha256FallbackHex(str) {
        var bytes = typeof TextEncoder !== 'undefined'
            ? new TextEncoder().encode(str)
            : unescape(encodeURIComponent(str)).split('').map(function (c) { return c.charCodeAt(0); });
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
        var H0 = [
            0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a,
            0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19
        ];
        var bitLen = bytes.length * 8;
        var padded = new Uint8Array((((bytes.length + 8) >> 6) + 1) * 64);
        padded.set(bytes);
        padded[bytes.length] = 0x80;
        var dv = new DataView(padded.buffer);
        dv.setUint32(padded.length - 8, Math.floor(bitLen / 0x100000000), false);
        dv.setUint32(padded.length - 4, bitLen >>> 0, false);

        var w = new Uint32Array(64);
        for (var offset = 0; offset < padded.length; offset += 64) {
            for (var i = 0; i < 16; i++) w[i] = dv.getUint32(offset + i * 4, false);
            for (var j = 16; j < 64; j++) {
                var s0 = ((w[j - 15] >>> 7) | (w[j - 15] << 25)) ^ ((w[j - 15] >>> 18) | (w[j - 15] << 14)) ^ (w[j - 15] >>> 3);
                var s1 = ((w[j - 2] >>> 17) | (w[j - 2] << 15)) ^ ((w[j - 2] >>> 19) | (w[j - 2] << 13)) ^ (w[j - 2] >>> 10);
                w[j] = (w[j - 16] + s0 + w[j - 7] + s1) >>> 0;
            }
            var a = H0[0], b = H0[1], c = H0[2], d = H0[3], e = H0[4], f = H0[5], g = H0[6], h = H0[7];
            for (var k = 0; k < 64; k++) {
                var S1 = ((e >>> 6) | (e << 26)) ^ ((e >>> 11) | (e << 21)) ^ ((e >>> 25) | (e << 7));
                var ch = (e & f) ^ (~e & g);
                var temp1 = (h + S1 + ch + K[k] + w[k]) >>> 0;
                var S0 = ((a >>> 2) | (a << 30)) ^ ((a >>> 13) | (a << 19)) ^ ((a >>> 22) | (a << 10));
                var maj = (a & b) ^ (a & c) ^ (b & c);
                var temp2 = (S0 + maj) >>> 0;
                h = g; g = f; f = e; e = (d + temp1) >>> 0;
                d = c; c = b; b = a; a = (temp1 + temp2) >>> 0;
            }
            H0[0] = (H0[0] + a) >>> 0; H0[1] = (H0[1] + b) >>> 0;
            H0[2] = (H0[2] + c) >>> 0; H0[3] = (H0[3] + d) >>> 0;
            H0[4] = (H0[4] + e) >>> 0; H0[5] = (H0[5] + f) >>> 0;
            H0[6] = (H0[6] + g) >>> 0; H0[7] = (H0[7] + h) >>> 0;
        }
        return H0.map(function (v) { return ('00000000' + v.toString(16)).slice(-8); }).join('').toUpperCase();
    }

    function computeDigest(cert) {
        if (cert && cert.digest && /^[0-9a-f]{64}$/i.test(String(cert.digest).trim())) {
            return Promise.resolve(String(cert.digest).trim().toUpperCase());
        }
        // Nama pemegang SENGAJA tidak disertakan: kalau disertakan, penonton
        // anonim bisa menebak nama lalu mencocokkan hash untuk membuka masking.
        // Harus sama persis dengan VerificationSecurityService::certificateDigestHex.
        var payload = [
            String(cert.certId || '').trim().toUpperCase(),
            String(cert.scheme || '').trim(),
            String(cert.unitGroup || '').trim(),
            String(cert.issued || '').trim(),
            String(cert.regBnsp || '').trim()
        ].join('|');

        if (!global.crypto || !global.crypto.subtle) {
            return Promise.resolve(sha256FallbackHex(payload));
        }
        var bytes = new TextEncoder().encode(payload);
        return global.crypto.subtle.digest('SHA-256', bytes).then(function (buf) {
            var arr = Array.prototype.slice.call(new Uint8Array(buf));
            return arr.map(function (b) { return b.toString(16).padStart(2, '0'); }).join('').toUpperCase();
        }).catch(function () {
            return sha256FallbackHex(payload);
        });
    }

    function paintCertificate(canvas, cert, digestHex, brandImg) {
        var ctx = canvas.getContext('2d');
        if (!ctx) throw new Error('Canvas unavailable');

        var isRevoked = cert.status === 'revoked';
        var holder = String(cert.holder || '').trim();
        var scheme = String(cert.scheme || '').trim();
        var certId = String(cert.certId || '').trim().toUpperCase();
        var rawTuk = String(cert.tuk || 'PT Dharma Masagi Indonesia').replace(/^TUK-\d+-\d+\s*[-·]\s*/i, '').trim() || 'PT Dharma Masagi Indonesia';
        var tukLine = /^PT\.?\s+DHARMA MASAGI INDONESIA$/i.test(rawTuk)
            ? 'LEMBAGA PELATIHAN & UJI KOMPETENSI'
            : rawTuk;
        var lspLine = cert.lsp || 'LSP Media Informatika (BNSP-LSP-2121-ID)';
        var validityRange = (cert.issuedLabel || cert.issued || '') + ' s/d ' + (cert.validLabel || '');
        var groupedDigest = groupHash(digestHex);

        ctx.save();
        ctx.scale(canvas.width / W, canvas.height / H);

        // Latar archival sand
        ctx.fillStyle = '#FDFBF7';
        ctx.fillRect(0, 0, W, H);
        ctx.fillStyle = '#F9F5EC';
        ctx.fillRect(36, 36, W - 72, H - 72);
        ctx.fillStyle = '#FDFBF7';
        ctx.fillRect(52, 52, W - 104, H - 104);

        // Watermark geometris
        ctx.save();
        ctx.strokeStyle = 'rgba(224, 90, 30, 0.055)';
        ctx.lineWidth = 2;
        ctx.beginPath();
        ctx.arc(W / 2, H / 2 + 20, 236, 0, Math.PI * 2);
        ctx.stroke();
        ctx.beginPath();
        ctx.arc(W / 2, H / 2 + 20, 208, 0, Math.PI * 2);
        ctx.stroke();
        ctx.restore();

        // Bingkai ganda Navy + Tangerine
        ctx.strokeStyle = '#0E1F38';
        ctx.lineWidth = 5;
        ctx.strokeRect(36, 36, W - 72, H - 72);
        ctx.strokeStyle = '#E05A1E';
        ctx.lineWidth = 1.5;
        ctx.strokeRect(52, 52, W - 104, H - 104);

        var corners = [[36, 36], [W - 56, 36], [36, H - 56], [W - 56, H - 56]];
        ctx.fillStyle = '#0E1F38';
        corners.forEach(function (c) { ctx.fillRect(c[0], c[1], 20, 20); });
        ctx.fillStyle = '#E05A1E';
        corners.forEach(function (c) { ctx.fillRect(c[0] + 5, c[1] + 5, 10, 10); });

        ctx.fillStyle = '#0E1F38';
        ctx.fillRect(52, 52, W - 104, 10);

        // Header institusi
        var headerY = 92;
        var textLeftX = 92;
        if (brandImg) {
            var logoH = 62;
            var logoW = (brandImg.naturalWidth / Math.max(1, brandImg.naturalHeight)) * logoH;
            ctx.drawImage(brandImg, 92, headerY, logoW, logoH);
            textLeftX = 92 + logoW + 20;
        }

        ctx.textAlign = 'left';
        ctx.textBaseline = 'top';
        ctx.fillStyle = '#0E1F38';
        ctx.font = '700 22px "Plus Jakarta Sans", system-ui, sans-serif';
        ctx.fillText('PT DHARMA MASAGI INDONESIA', textLeftX, headerY + 4);

        ctx.fillStyle = '#B84310';
        ctx.font = '600 13px "JetBrains Mono", monospace';
        ctx.fillText(tukLine.toUpperCase(), textLeftX, headerY + 32);

        ctx.fillStyle = '#3E4F69';
        ctx.font = '500 12.5px "Plus Jakarta Sans", system-ui, sans-serif';
        ctx.fillText('Induk Sertifikasi: ' + lspLine, textLeftX, headerY + 51);

        // Kotak Nomor Sertifikat di kanan atas
        var badgeW = 310;
        var badgeH = 66;
        var badgeX = W - 92 - badgeW;
        roundRect(ctx, badgeX, headerY, badgeW, badgeH, 10);
        ctx.fillStyle = isRevoked ? '#FEF2F2' : '#FBF0E6';
        ctx.fill();
        ctx.strokeStyle = isRevoked ? '#FCA5A5' : '#ECC3A8';
        ctx.lineWidth = 1.5;
        ctx.stroke();

        ctx.textAlign = 'right';
        ctx.fillStyle = isRevoked ? '#B91C1C' : '#B84310';
        ctx.font = '700 11px "JetBrains Mono", monospace';
        ctx.fillText(isRevoked ? 'STATUS: DICABUT (REVOKED)' : 'NOMOR SERTIFIKAT RESMI', badgeX + badgeW - 18, headerY + 14);
        ctx.fillStyle = '#0E1F38';
        ctx.font = '700 17px "JetBrains Mono", monospace';
        ctx.fillText(certId, badgeX + badgeW - 18, headerY + 34);

        ctx.strokeStyle = '#DFD5C3';
        ctx.lineWidth = 1.5;
        ctx.beginPath();
        ctx.moveTo(92, 182);
        ctx.lineTo(W - 92, 182);
        ctx.stroke();

        // Judul seremonial & nama penerima
        ctx.textAlign = 'center';
        ctx.fillStyle = '#B84310';
        ctx.font = '700 13px "JetBrains Mono", monospace';
        ctx.fillText('PENGAKUAN KOMPETENSI PROFESI · SKKNI', W / 2, 214);

        ctx.fillStyle = '#0E1F38';
        ctx.font = '800 44px "Plus Jakarta Sans", Georgia, serif';
        ctx.fillText('SERTIFIKAT KOMPETENSI', W / 2, 244);

        ctx.fillStyle = '#E05A1E';
        ctx.fillRect(W / 2 - 58, 304, 116, 4);

        ctx.fillStyle = '#42526B';
        ctx.font = '400 17px "Plus Jakarta Sans", system-ui, sans-serif';
        drawWrapped(
            ctx,
            'Diberikan sebagai pengakuan resmi atas pencapaian Standar Kompetensi Kerja Nasional Indonesia (SKKNI) kepada:',
            W / 2,
            328,
            920,
            26
        );

        var nameSize = holder.length > 34 ? 36 : 44;
        ctx.fillStyle = '#0F203C';
        ctx.font = '700 ' + nameSize + 'px Georgia, "Times New Roman", serif';
        ctx.fillText(holder, W / 2, 404);

        var nameWidth = Math.min(720, Math.max(340, ctx.measureText(holder).width + 64));
        ctx.strokeStyle = '#CFC3AE';
        ctx.lineWidth = 1.5;
        ctx.beginPath();
        ctx.moveTo(W / 2 - nameWidth / 2, 464);
        ctx.lineTo(W / 2 + nameWidth / 2, 464);
        ctx.stroke();

        // Panel Skema
        var panelW = 1040;
        var panelH = 128;
        var panelX = (W - panelW) / 2;
        var panelY = 492;
        roundRect(ctx, panelX, panelY, panelW, panelH, 14);
        ctx.fillStyle = '#F6F2EA';
        ctx.fill();
        ctx.strokeStyle = '#E2D9C8';
        ctx.lineWidth = 1.5;
        ctx.stroke();

        ctx.fillStyle = '#647082';
        ctx.font = '600 12px "JetBrains Mono", monospace';
        ctx.fillText('DINYATAKAN KOMPETEN PADA SKEMA SERTIFIKASI OKUPASI', W / 2, panelY + 20);

        ctx.fillStyle = '#0F203C';
        ctx.font = '700 28px "Plus Jakarta Sans", system-ui, sans-serif';
        ctx.fillText(scheme, W / 2, panelY + 46);

        ctx.font = '600 13.5px "JetBrains Mono", monospace';
        ctx.fillStyle = '#C84B0E';
        ctx.fillText(
            'Grup Unit: ' + (cert.unitGroup || '—') + '   ·   Berlaku: ' + validityRange + '   ·   Reg. Asesor: ' + (cert.regBnsp || '—'),
            W / 2,
            panelY + 92
        );

        // Tanda tangan ganda + segel tengah
        var sigTopY = 668;
        var leftSigX = 330;
        var rightSigX = W - 330;

        ctx.textAlign = 'center';
        ctx.fillStyle = '#475569';
        ctx.font = '500 14px "Plus Jakarta Sans", system-ui, sans-serif';
        ctx.fillText('Kota Bekasi, ' + (cert.issuedLabel || cert.issued || ''), rightSigX, sigTopY - 12);

        ctx.font = '600 13px "Plus Jakarta Sans", system-ui, sans-serif';
        ctx.fillText('Penanggung Jawab Lembaga', leftSigX, sigTopY + 14);
        ctx.fillText('Asesor Kompetensi Penguji', rightSigX, sigTopY + 14);

        ctx.save();
        ctx.strokeStyle = '#1E3A5F';
        ctx.lineWidth = 2;
        ctx.lineCap = 'round';
        ctx.beginPath();
        ctx.moveTo(leftSigX - 68, sigTopY + 76);
        ctx.bezierCurveTo(leftSigX - 42, sigTopY + 40, leftSigX - 18, sigTopY + 92, leftSigX + 12, sigTopY + 56);
        ctx.bezierCurveTo(leftSigX + 28, sigTopY + 42, leftSigX + 46, sigTopY + 80, leftSigX + 74, sigTopY + 68);
        ctx.stroke();

        ctx.beginPath();
        ctx.moveTo(rightSigX - 64, sigTopY + 74);
        ctx.bezierCurveTo(rightSigX - 30, sigTopY + 46, rightSigX - 6, sigTopY + 84, rightSigX + 24, sigTopY + 54);
        ctx.bezierCurveTo(rightSigX + 42, sigTopY + 42, rightSigX + 52, sigTopY + 78, rightSigX + 72, sigTopY + 66);
        ctx.stroke();
        ctx.restore();

        ctx.strokeStyle = '#CFC3AE';
        ctx.lineWidth = 1.25;
        ctx.beginPath();
        ctx.moveTo(leftSigX - 145, sigTopY + 94);
        ctx.lineTo(leftSigX + 145, sigTopY + 94);
        ctx.moveTo(rightSigX - 145, sigTopY + 94);
        ctx.lineTo(rightSigX + 145, sigTopY + 94);
        ctx.stroke();

        ctx.fillStyle = '#0F203C';
        ctx.font = '700 15.5px "Plus Jakarta Sans", system-ui, sans-serif';
        ctx.fillText('Yulianawati, SE., M.Pd., C.DMP., Gr.', leftSigX, sigTopY + 104);
        ctx.fillText(cert.assessor || '', rightSigX, sigTopY + 104);

        ctx.fillStyle = '#647082';
        ctx.font = '500 12.5px "Plus Jakarta Sans", system-ui, sans-serif';
        ctx.fillText('Direktur Utama · PT Dharma Masagi Indonesia', leftSigX, sigTopY + 127);
        ctx.fillText('No. Reg. BNSP: ' + (cert.regBnsp || '—'), rightSigX, sigTopY + 127);

        // Segel tengah
        var sealX = W / 2;
        var sealY = sigTopY + 72;
        ctx.save();
        ctx.strokeStyle = isRevoked ? '#DC2626' : '#E86320';
        ctx.lineWidth = 2.5;
        ctx.beginPath();
        ctx.arc(sealX, sealY, 54, 0, Math.PI * 2);
        ctx.stroke();

        ctx.lineWidth = 1.2;
        ctx.setLineDash([4, 3]);
        ctx.beginPath();
        ctx.arc(sealX, sealY, 46, 0, Math.PI * 2);
        ctx.stroke();
        ctx.setLineDash([]);

        ctx.fillStyle = isRevoked ? '#DC2626' : '#0F203C';
        ctx.font = '700 10.5px "JetBrains Mono", monospace';
        ctx.fillText('DHARMA MASAGI', sealX, sealY - 22);
        ctx.fillStyle = isRevoked ? '#DC2626' : '#C84B0E';
        ctx.font = '800 11px "JetBrains Mono", monospace';
        ctx.fillText(isRevoked ? 'DICABUT' : 'TERVERIFIKASI', sealX, sealY - 4);
        ctx.fillStyle = '#42526B';
        ctx.font = '600 9.5px "JetBrains Mono", monospace';
        ctx.fillText('SHA-256 SEAL', sealX, sealY + 16);
        ctx.restore();

        // Strip verifikasi kriptografis bawah
        var stripY = H - 122;
        roundRect(ctx, 88, stripY, W - 176, 48, 8);
        ctx.fillStyle = '#0E1F38';
        ctx.fill();

        ctx.textAlign = 'left';
        ctx.fillStyle = '#F5935A';
        ctx.font = '700 11px "JetBrains Mono", monospace';
        ctx.fillText('CAP INTEGRITAS SHA-256', 108, stripY + 10);

        ctx.fillStyle = '#F4EFE6';
        ctx.font = '500 12.5px "JetBrains Mono", monospace';
        ctx.fillText(groupedDigest, 108, stripY + 26);

        ctx.textAlign = 'right';
        ctx.fillStyle = '#C7BFAF';
        ctx.font = '600 10.5px "JetBrains Mono", monospace';
        ctx.fillText('FORMAT WEBP · VALIDASI RESMI DHARMA MASAGI', W - 108, stripY + 18);

        if (isRevoked) {
            ctx.save();
            ctx.translate(W / 2, H / 2);
            ctx.rotate(-Math.PI / 10);
            roundRect(ctx, -310, -56, 620, 112, 14);
            ctx.fillStyle = 'rgba(220, 38, 38, 0.12)';
            ctx.fill();
            ctx.strokeStyle = 'rgba(220, 38, 38, 0.78)';
            ctx.lineWidth = 5;
            ctx.stroke();

            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillStyle = 'rgba(185, 28, 28, 0.88)';
            ctx.font = '800 54px "Plus Jakarta Sans", sans-serif';
            ctx.fillText('DICABUT / REVOKED', 0, 2);
            ctx.restore();
        }

        ctx.restore();
    }

    function dataUrlBytes(dataUrl) {
        var idx = dataUrl.indexOf(',');
        if (idx === -1) return 0;
        var b64 = dataUrl.slice(idx + 1);
        var pad = b64.endsWith('==') ? 2 : b64.endsWith('=') ? 1 : 0;
        return Math.max(0, Math.floor((b64.length * 3) / 4) - pad);
    }

    function renderToWebp(cert) {
        return Promise.all([loadBrandMark(), computeDigest(cert)]).then(function (pair) {
            var brandImg = pair[0];
            var digestHex = pair[1];
            var canvas = document.createElement('canvas');
            var fallback = null;

            for (var t = 0; t < TIERS.length; t++) {
                var tier = TIERS[t];
                canvas.width = tier.width;
                canvas.height = tier.height;
                paintCertificate(canvas, cert, digestHex, brandImg);

                for (var q = 0; q < tier.qualities.length; q++) {
                    var url = canvas.toDataURL('image/webp', tier.qualities[q]);
                    var isWebp = url.indexOf('data:image/webp') === 0;
                    if (!isWebp) url = canvas.toDataURL('image/png');
                    var bytes = dataUrlBytes(url);
                    var candidate = {
                        dataUrl: url,
                        mimeType: isWebp ? 'WEBP' : 'PNG',
                        sizeKb: Math.round((bytes / 1024) * 10) / 10,
                        width: tier.width,
                        height: tier.height,
                        digest: digestHex,
                        groupedDigest: groupHash(digestHex)
                    };
                    if (!fallback || bytes < fallback.bytes) {
                        fallback = Object.assign({ bytes: bytes }, candidate);
                    }
                    if (isWebp && bytes <= MAX_BYTES) {
                        return candidate;
                    }
                }
            }
            return fallback;
        });
    }

    function dataUrlToBinary(dataUrl) {
        var idx = dataUrl.indexOf(',');
        if (idx === -1) return new Uint8Array(0);
        var bin = atob(dataUrl.slice(idx + 1));
        var bytes = new Uint8Array(bin.length);
        for (var i = 0; i < bin.length; i++) {
            bytes[i] = bin.charCodeAt(i);
        }
        return bytes;
    }

    function buildPdfFromJpeg(jpegBytes, imgW, imgH) {
        var enc = new TextEncoder();
        var chunks = [];
        var offset = 0;
        var offsets = [0];
        var pushStr = function (s) {
            var b = enc.encode(s);
            chunks.push(b);
            offset += b.length;
        };
        var pushBytes = function (b) {
            chunks.push(b);
            offset += b.length;
        };

        pushStr('%PDF-1.4\n');
        offsets.push(offset);
        pushStr('1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n');

        offsets.push(offset);
        pushStr('2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n');

        offsets.push(offset);
        pushStr('3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 841.89 595.28] /Resources << /XObject << /Im0 4 0 R >> >> /Contents 5 0 R >>\nendobj\n');

        offsets.push(offset);
        pushStr('4 0 obj\n<< /Type /XObject /Subtype /Image /Width ' + imgW + ' /Height ' + imgH + ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' + jpegBytes.length + ' >>\nstream\n');
        pushBytes(jpegBytes);
        pushStr('\nendstream\nendobj\n');

        var content = 'q\n841.89 0 0 595.28 0 0 cm\n/Im0 Do\nQ\n';
        offsets.push(offset);
        pushStr('5 0 obj\n<< /Length ' + content.length + ' >>\nstream\n' + content + 'endstream\nendobj\n');

        var xrefOffset = offset;
        pushStr('xref\n0 6\n0000000000 65535 f \n');
        for (var i = 1; i <= 5; i++) {
            var offStr = String(offsets[i]);
            while (offStr.length < 10) offStr = '0' + offStr;
            pushStr(offStr + ' 00000 n \n');
        }
        pushStr('trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n' + xrefOffset + '\n%%EOF');

        var total = 0;
        for (var c = 0; c < chunks.length; c++) total += chunks[c].length;
        var out = new Uint8Array(total);
        var pos = 0;
        for (var d = 0; d < chunks.length; d++) {
            out.set(chunks[d], pos);
            pos += chunks[d].length;
        }
        return out;
    }

    function triggerDownload(url, filename) {
        var a = document.createElement('a');
        a.href = url;
        a.download = filename;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
    }

    function downloadWebp(certId, dataUrl) {
        var clean = String(certId || 'SERTIFIKAT-DMI').trim().toUpperCase().replace(/[^A-Z0-9_-]/g, '-');
        triggerDownload(dataUrl, clean + '.webp');
    }

    function downloadPdf(certId, imageDataUrl) {
        var clean = String(certId || 'SERTIFIKAT-DMI').trim().toUpperCase().replace(/[^A-Z0-9_-]/g, '-');
        if (!imageDataUrl) return Promise.resolve();

        return new Promise(function (resolve) {
            var img = new Image();
            img.onload = function () {
                try {
                    var imgW = img.naturalWidth || W;
                    var imgH = img.naturalHeight || H;
                    var canvas = document.createElement('canvas');
                    canvas.width = imgW;
                    canvas.height = imgH;
                    var ctx = canvas.getContext('2d');
                    ctx.fillStyle = '#FDFBF7';
                    ctx.fillRect(0, 0, imgW, imgH);
                    ctx.drawImage(img, 0, 0, imgW, imgH);

                    var jpegUrl = canvas.toDataURL('image/jpeg', 0.92);
                    var pdfBytes = buildPdfFromJpeg(dataUrlToBinary(jpegUrl), imgW, imgH);
                    var blob = new Blob([pdfBytes], { type: 'application/pdf' });
                    var blobUrl = URL.createObjectURL(blob);
                    triggerDownload(blobUrl, clean + '.pdf');
                    setTimeout(function () { URL.revokeObjectURL(blobUrl); }, 2500);
                    resolve();
                } catch (err) {
                    if (typeof global.print === 'function') global.print();
                    resolve();
                }
            };
            img.onerror = function () {
                if (typeof global.print === 'function') global.print();
                resolve();
            };
            img.src = imageDataUrl;
        });
    }

    global.DmiCert = {
        renderToWebp: renderToWebp,
        downloadWebp: downloadWebp,
        downloadPdf: downloadPdf,
        groupHash: groupHash,
        computeDigest: computeDigest
    };
})(window);
