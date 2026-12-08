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

    function computeDigest(cert) {
        if (cert && cert.digest && /^[0-9a-f]{64}$/i.test(String(cert.digest).trim())) {
            return Promise.resolve(String(cert.digest).trim().toUpperCase());
        }

        // Cap integritas v2 dihitung SERVER sebagai HMAC-SHA256 atas payload
        // yang memuat nama pemegang, masa berlaku, dan status. Klien tidak
        // memegang kuncinya, jadi menghitung sendiri hanya akan menghasilkan
        // angka yang tidak pernah cocok dengan cap resmi. Lebih baik kosong
        // (ditampilkan "TIDAK TERSEDIA") daripada angka yang menyesatkan.
        return Promise.resolve('');
    }

    function paintCertificate(canvas, cert, digestHex, brandImg) {
        var ctx = canvas.getContext('2d');
        if (!ctx) throw new Error('Canvas unavailable');

        var isRevoked = cert.status === 'revoked';
        // FAIL-CLOSED: segel hanya menyatakan TERVERIFIKASI bila status aktif,
        // belum kedaluwarsa, DAN ada cap 64-hex. Status lain (undefined,
        // "expired", "pending") tidak boleh dicetak sebagai terverifikasi.
        var hasSeal = /^[0-9a-f]{64}$/i.test(String(digestHex || '').trim());
        var isExpired = cert.expired === true
            || (typeof cert.validUntil === 'string' && cert.validUntil !== ''
                && new Date(cert.validUntil + 'T23:59:59') < new Date());
        var isVerified = cert.status === 'active' && !isExpired && hasSeal;
        // Gambar tidak bisa memverifikasi HMAC; label segel karena itu menyebut
        // asal cap ("SEGEL SERVER"), bukan klaim "TERVERIFIKASI" yang hanya
        // boleh muncul di halaman hasil pencarian server.
        var sealLabel = isRevoked ? 'DICABUT' : (isVerified ? 'SEGEL SERVER' : 'TIDAK TERVERIFIKASI');
        var holder = String(cert.holder || '').trim();
        var scheme = String(cert.scheme || '').trim();
        var certId = String(cert.certId || '').trim().toUpperCase();
        var rawTuk = String(cert.tuk || 'PT Dharma Masagi Indonesia').replace(/^TUK-\d+-\d+\s*[-·]\s*/i, '').trim() || 'PT Dharma Masagi Indonesia';
        var tukLine = /^PT\.?\s+DHARMA MASAGI INDONESIA$/i.test(rawTuk)
            ? 'LEMBAGA PELATIHAN & UJI KOMPETENSI'
            : rawTuk;
        var lspLine = cert.lsp || 'LSP Media Informatika (BNSP-LSP-2121-ID)';
        var validityRange = (cert.issuedLabel || cert.issued || '') + ' s/d ' + (cert.validLabel || '');
        var groupedDigest = groupHash(digestHex) || 'TIDAK TERSEDIA';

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
        ctx.strokeStyle = isRevoked ? '#DC2626' : (isVerified ? '#E86320' : '#9CA3AF');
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

        ctx.fillStyle = isRevoked ? '#DC2626' : (isVerified ? '#0F203C' : '#6B7280');
        ctx.font = '700 10.5px "JetBrains Mono", monospace';
        ctx.fillText('DHARMA MASAGI', sealX, sealY - 22);
        ctx.fillStyle = isRevoked ? '#DC2626' : (isVerified ? '#C84B0E' : '#6B7280');
        ctx.font = '800 11px "JetBrains Mono", monospace';
        ctx.fillText(sealLabel, sealX, sealY - 4);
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
        // Cap adalah self-attestation: penerima harus mencocokkannya ke server.
        // Cetak jalur verifikasinya agar pemeriksaan ulang menjadi langkah alami.
        ctx.fillText('VERIFIKASI: /verifikasi?cert=' + certId, W - 108, stripY + 16);
        ctx.fillText('FORMAT WEBP · VALIDASI RESMI DHARMA MASAGI', W - 108, stripY + 32);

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
