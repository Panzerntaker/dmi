// JS halaman publik — bersama untuk semua halaman site.
(function () {
    // Menu navigasi seluler
    var mobileBtn = document.querySelector('[data-mobile-toggle]');
    var mobileNav = document.getElementById('mobile-nav');
    if (mobileBtn && mobileNav) {
        mobileBtn.addEventListener('click', function () {
            var open = mobileNav.classList.toggle('is-open');
            mobileBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        mobileNav.querySelectorAll('a').forEach(function (a) {
            a.addEventListener('click', function () {
                mobileNav.classList.remove('is-open');
                mobileBtn.setAttribute('aria-expanded', 'false');
            });
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && mobileNav.classList.contains('is-open')) {
                mobileNav.classList.remove('is-open');
                mobileBtn.setAttribute('aria-expanded', 'false');
            }
        });
    }

    // Salin teks ke clipboard (email asesor, nomor registrasi, hash)
    document.querySelectorAll('[data-copy], [data-copy-b64]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var value = btn.getAttribute('data-copy') || '';
            var encoded = btn.getAttribute('data-copy-b64');

            if (!value && encoded) {
                try {
                    value = atob(encoded);
                } catch (err) {
                    value = '';
                }
            }
            if (btn.classList.contains('is-copied')) return;
            var label = btn.querySelector('[data-copy-label]');
            var original = btn.dataset.copyOriginal || (label ? label.textContent : btn.textContent);
            if (label) btn.dataset.copyOriginal = original;
            var done = function () {
                btn.classList.add('is-copied');
                if (label) label.textContent = 'Tersalin';
                setTimeout(function () {
                    btn.classList.remove('is-copied');
                    if (label) label.textContent = original;
                }, 1800);
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                // Kegagalan clipboard tidak boleh tampil sukses.
                navigator.clipboard.writeText(value).then(done, function () {});
            } else {
                done();
            }
        });
    });

    // Cetak sertifikat
    document.querySelectorAll('[data-print-certificate]').forEach(function (btn) {
        btn.addEventListener('click', function () { window.print(); });
    });

    // Filter & pencarian katalog langsung di halaman beranda
    var catalogRoot = document.querySelector('[data-catalog-root]');
    if (catalogRoot && catalogRoot.getAttribute('data-catalog-mode') === 'live') {
        var searchInput = catalogRoot.querySelector('[data-catalog-search]');
        var clearBtn = catalogRoot.querySelector('[data-catalog-clear]');
        var filterBtns = catalogRoot.querySelectorAll('[data-filter-key]');
        var cards = Array.prototype.slice.call(catalogRoot.querySelectorAll('[data-program-card]'));
        var countEl = catalogRoot.querySelector('[data-catalog-visible-count]');
        var emptyEl = catalogRoot.querySelector('[data-catalog-empty]');
        var gridEl = catalogRoot.querySelector('[data-catalog-grid]');
        var activeFilter = 'all';

        var applyCatalogFilter = function () {
            var q = searchInput ? searchInput.value.trim().toLowerCase() : '';
            if (clearBtn) clearBtn.classList.toggle('is-hidden', q === '');
            var shown = 0;
            cards.forEach(function (card) {
                var cat = card.getAttribute('data-cat') || '';
                var scheme = card.getAttribute('data-scheme') || '';
                var text = card.getAttribute('data-search') || '';
                var matchesFilter = activeFilter === 'all'
                    || (activeFilter === 'bnsp' && scheme === 'bnsp')
                    || (activeFilter === cat);
                var matchesQuery = q === '' || text.indexOf(q) !== -1;
                var visible = matchesFilter && matchesQuery;
                card.classList.toggle('is-hidden', !visible);
                if (visible) shown++;
            });
            if (countEl) countEl.textContent = String(shown);
            if (emptyEl) emptyEl.classList.toggle('is-hidden', shown > 0);
            if (gridEl) gridEl.classList.toggle('is-hidden', shown === 0);
        };

        filterBtns.forEach(function (btn) {
            btn.addEventListener('click', function () {
                activeFilter = btn.getAttribute('data-filter-key') || 'all';
                filterBtns.forEach(function (other) {
                    var on = other === btn;
                    other.classList.toggle('is-active', on);
                    other.setAttribute('aria-pressed', on ? 'true' : 'false');
                });
                applyCatalogFilter();
            });
        });

        if (searchInput) searchInput.addEventListener('input', applyCatalogFilter);
        if (clearBtn && searchInput) {
            clearBtn.addEventListener('click', function () {
                searchInput.value = '';
                applyCatalogFilter();
                searchInput.focus();
            });
        }
        var resetBtn = catalogRoot.querySelector('[data-catalog-reset]');
        if (resetBtn) {
            resetBtn.addEventListener('click', function () {
                activeFilter = 'all';
                if (searchInput) searchInput.value = '';
                filterBtns.forEach(function (other) {
                    var on = other.getAttribute('data-filter-key') === 'all';
                    other.classList.toggle('is-active', on);
                    other.setAttribute('aria-pressed', on ? 'true' : 'false');
                });
                applyCatalogFilter();
            });
        }
    }

    // Focus trap + inert untuk dialog modal (drawer/register/verify/lightbox).
    // Dialog dirender di luar <main> (stack layout), jadi siblings body aman di-inert.
    // Helper hidup di level atas: lightbox/verify dipakai juga di /verifikasi
    // yang tidak punya drawer/register.
    var dialogStack = [];
    var focusableSelector = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
    var focusablesIn = function (root) {
        return Array.prototype.filter.call(root.querySelectorAll(focusableSelector), function (el) {
            return el.offsetParent !== null || el === document.activeElement;
        });
    };
    var setSiblingsInert = function (dialog, inert) {
        var unwrap = dialog;
        while (unwrap.parentElement && unwrap.parentElement !== document.body) unwrap = unwrap.parentElement;
        [document.querySelector('header.site-header'), document.getElementById('konten'), document.querySelector('footer.site-footer'), document.querySelector('.theme-fab')].forEach(function (el) {
            if (el && el !== unwrap) el.inert = inert;
        });
    };
    var trapTab = function (e, dialog) {
        if (e.key !== 'Tab' || !dialog.classList.contains('is-open')) return;
        var items = focusablesIn(dialog);
        if (!items.length) { e.preventDefault(); dialog.focus({ preventScroll: true }); return; }
        var first = items[0], last = items[items.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus({ preventScroll: true }); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus({ preventScroll: true }); }
    };
    var focusFirst = function (dialog, preferred) {
        var target = preferred && dialog.contains(preferred) ? preferred : focusablesIn(dialog)[0];
        if (target) target.focus({ preventScroll: true });
        else dialog.focus({ preventScroll: true });
    };
    var restoreFocus = function (entry) {
        var prev = entry.prevFocus;
        if (prev && prev.isConnected && !prev.disabled && !prev.closest('[inert]')) prev.focus({ preventScroll: true });
    };
    var openDialog = function (key, backdrop, preferred, onEscape) {
        var existingIdx = -1;
        for (var i = 0; i < dialogStack.length; i++) {
            if (dialogStack[i].el === backdrop) { existingIdx = i; break; }
        }
        var isNew = existingIdx < 0;
        var entry = isNew
            ? { key: key, el: backdrop, prevFocus: document.activeElement, onEscape: onEscape || null }
            : dialogStack.splice(existingIdx, 1)[0];
        if (!isNew && onEscape) entry.onEscape = onEscape;
        if (dialogStack.length) {
            dialogStack[dialogStack.length - 1].el.inert = true;
        }
        dialogStack.push(entry);
        backdrop.inert = false;
        backdrop.classList.add('is-open');
        document.body.style.overflow = 'hidden';
        setSiblingsInert(backdrop, true);
        if (isNew) {
            focusFirst(backdrop, preferred || backdrop.querySelector('[data-dialog-initial]'));
        } else if (preferred && backdrop.contains(preferred) && !backdrop.contains(document.activeElement)) {
            focusFirst(backdrop, preferred);
        }
    };
    // Hanya dialog teratas yang boleh ditutup lewat jalur fokus; menutup dialog
    // di bawah dialog lain (mis. drawer -> register) memakai skipRestore+relokasi stack.
    var closeDialog = function (key, backdrop, opts) {
        opts = opts || {};
        var idx = -1;
        for (var i = dialogStack.length - 1; i >= 0; i--) {
            if (dialogStack[i].el === backdrop) { idx = i; break; }
        }
        if (idx < 0) return;
        if (idx !== dialogStack.length - 1 && !opts.belowTop) return;
        var entry = dialogStack[idx];
        backdrop.classList.remove('is-open');
        backdrop.inert = false;
        dialogStack.splice(idx, 1);
        // Stack kosong: semua sibling halaman dibuka penuh tanpa kecuali,
        // dan dialog di bawah stack dibuka inert-nya sebelum restoreFocus.
        if (dialogStack.length) {
            dialogStack[dialogStack.length - 1].el.inert = false;
        } else {
            document.body.style.overflow = '';
            document.querySelectorAll('header.site-header, #konten, footer.site-footer, .theme-fab').forEach(function (el) { el.inert = false; });
        }
        if (!opts.skipRestore) restoreFocus(entry);
        if (opts.carryPrev && dialogStack.length) {
            dialogStack[dialogStack.length - 1].prevFocus = entry.prevFocus;
        }
    };
    document.addEventListener('keydown', function (e) {
        var top = dialogStack[dialogStack.length - 1];
        if (!top) return;
        if (e.key === 'Tab') trapTab(e, top.el);
        else if (e.key === 'Escape' && top.onEscape) top.onEscape();
    });

    // Slide-over Silabus Drawer + Modal Pendaftaran
    var programsDataEl = document.getElementById('dmi-programs-data');
    var drawerBackdrop = document.getElementById('syllabusDrawer');
    var regBackdrop = document.getElementById('registerModal');
    if (programsDataEl && drawerBackdrop && regBackdrop) {
        var programs = [];
        try { programs = JSON.parse(programsDataEl.textContent || '[]'); } catch (e) {}
        var programsById = {};
        programs.forEach(function (p) { programsById[p.id] = p; });

        var rp = function (n) {
            return 'Rp ' + Number(n || 0).toLocaleString('id-ID');
        };
        var esc = function (s) {
            return String(s == null ? '' : s)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;')
                .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        };

        var currentProgram = null;
        var currentBatchIndex = 0;

        var closeDrawer = function (opts) { closeDialog('drawer', drawerBackdrop, opts); };
        var closeReg = function () {
            closeDialog('reg', regBackdrop, {});
            document.dispatchEvent(new CustomEvent('dmi:register-modal-closed'));
        };
        var drawerEscape = function () { closeDrawer(); };
        var regEscape = function () { closeReg(); };

        var openDrawer = function (programId) {
            var p = programsById[programId];
            if (!p) return;
            currentProgram = p;
            // Default ke jadwal terbuka pertama. Batch yang sudah selesai tidak
            // boleh terpilih: server menolaknya, jadi menawarkannya sebagai
            // pilihan hanya membuat formulir gagal di percobaan pertama.
            currentBatchIndex = (p.batches || []).findIndex(function (b) { return !b.closed; });
            if (currentBatchIndex < 0) currentBatchIndex = 0;

            drawerBackdrop.querySelector('[data-drawer-scheme]').textContent = p.schemeLabel;
            drawerBackdrop.querySelector('[data-drawer-title]').textContent = p.title;
            drawerBackdrop.querySelector('[data-drawer-sub]').textContent =
                (p.scheme === 'bnsp' && p.unitGroup ? p.unitGroup + ' / ' : '') + p.jp + ' JP / ' + p.catLabel;
            drawerBackdrop.querySelector('[data-drawer-price]').textContent = rp(p.price);
            drawerBackdrop.querySelector('[data-drawer-price-note]').textContent =
                p.scheme === 'bnsp' ? 'Termasuk uji kompetensi BNSP' : 'Termasuk sertifikat pelatihan';
            // Allowlist href — hanya path relatif server
            // (route program) yang boleh; javascript:/data: ditolak diam-diam.
            var drawerLink = drawerBackdrop.querySelector('[data-drawer-full-link]');
            if (drawerLink) {
                var href = String(p.url || '');
                var safeHref = '#';
                try {
                    var u = new URL(href, window.location.origin);
                    if (u.origin === window.location.origin && !href.startsWith('//')) {
                        safeHref = u.pathname + u.search + u.hash;
                    }
                } catch (e) {
                    safeHref = '#';
                }
                drawerLink.setAttribute('href', safeHref);
            }

            var specs = [
                ['Durasi', p.jp + ' JP'],
                ['Metode', p.scheme === 'bnsp' ? 'Online + tatap muka' : 'Online live'],
                ['Batch', p.batches.length + ' pilihan'],
                ['Jenis', p.scheme === 'bnsp' ? 'Asesmen BNSP' : 'Workshop'],
                ['Sertifikat', p.scheme === 'bnsp' ? 'BNSP + TUK DMI' : 'TUK DMI'],
                ['Biaya', rp(p.price)]
            ];
            drawerBackdrop.querySelector('[data-drawer-specs]').innerHTML = specs.map(function (item) {
                return '<div><div class="mono" style="color:var(--ink-muted);font-size:12px">' + esc(item[0]) +
                    '</div><div style="font-weight:600;color:var(--ink);font-size:13px;margin-top:2px" class="tabular">' + esc(item[1]) + '</div></div>';
            }).join('');

            drawerBackdrop.querySelector('[data-drawer-outcome]').textContent = p.outcome;
            drawerBackdrop.querySelector('[data-drawer-audience]').textContent = p.audience;

            var unitsWrap = drawerBackdrop.querySelector('[data-drawer-units]');
            if (p.units && p.units.length > 0) {
                unitsWrap.innerHTML =
                    '<div style="display:flex;justify-content:space-between;align-items:baseline;margin-bottom:8px">' +
                    '<h3 class="mono" style="color:var(--ink-muted)">Unit Kompetensi SKKNI</h3>' +
                    '<span class="mono" style="color:var(--ink-muted)">' + p.units.length + ' unit / ' + esc(p.unitGroup) + '</span></div>' +
                    '<div class="unit-list">' + p.units.map(function (u) {
                        return '<div class="unit-list__row"><div class="unit-list__left"><code class="unit-list__code">' +
                            esc(u.code) + '</code><span>' + esc(u.title) + '</span></div><span class="mono" style="color:var(--ink-muted);font-size:12px">' +
                            esc(u.type) + '</span></div>';
                    }).join('') + '</div>';
            } else if (p.scheme === 'bnsp') {
                unitsWrap.innerHTML =
                    '<div class="curriculum-box"><h3 class="mono" style="color:var(--ink-muted);margin-bottom:4px">Unit Kompetensi SKKNI</h3>' +
                    '<p style="font-size:13px;color:var(--ink-soft)">Daftar unit kompetensi sedang diperbarui oleh admisi TUK. Hubungi admisi bila membutuhkan rincian skema.</p></div>';
            } else {
                unitsWrap.innerHTML =
                    '<div class="curriculum-box"><h3 class="mono" style="color:var(--ink-muted);margin-bottom:4px">Status Sertifikasi · Non-BNSP</h3>' +
                    '<p style="font-size:13px;color:var(--ink-soft)">Program ini adalah pelatihan teknis mandiri. Peserta menerima sertifikat penyelesaian pelatihan dari PT Dharma Masagi Indonesia.</p></div>';
            }

            drawerBackdrop.querySelector('[data-drawer-curr-count]').textContent = String((p.curriculum || []).length);
            var currWrap = drawerBackdrop.querySelector('[data-drawer-curriculum]');
            if (p.curriculum && p.curriculum.length > 0) {
                currWrap.innerHTML = p.curriculum.map(function (day) {
                    var items = (day.items || []).map(function (i) { return '<li>' + esc(i) + '</li>'; }).join('');
                    return '<div class="curriculum-box"><h4 style="font-size:13px;margin-bottom:6px">' + esc(day.day) +
                        '</h4><ul style="margin:0;padding-left:18px;font-size:12.5px;color:var(--ink-soft)">' + items + '</ul></div>';
                }).join('');
            } else {
                currWrap.innerHTML = '<p style="font-size:12.5px;color:var(--ink-muted)">Kurikulum sesi sedang disusun oleh admisi TUK.</p>';
            }

            var batchesBox = drawerBackdrop.querySelector('[data-drawer-batches]');
            if (p.batches && p.batches.length > 0) {
                batchesBox.innerHTML = p.batches.map(function (b, idx) {
                    var isSel = idx === currentBatchIndex;
                    return '<label class="batch-option ' + (isSel ? 'is-selected' : '') + '" data-batch-choice="' + idx + '">' +
                        '<div style="display:flex;align-items:center;gap:12px">' +
                        '<input type="radio" name="drawerBatchPick" value="' + idx + '"' + (isSel ? ' checked' : '') + (b.closed ? ' disabled' : '') + ' style="width:auto;height:auto;accent-color:var(--accent)">' +
                        '<div><div style="font-weight:600;color:var(--ink)">' + esc(b.label) +
                        (b.closed ? ' <span style="font-weight:400;font-size:12px;color:var(--ink-muted)">(sudah selesai)</span>' : '') +
                        '</div>' +
                        '<div style="font-size:12px;color:var(--ink-muted)">' + esc(b.mode) + ' · ' + esc(b.place) + '</div></div></div>' +
                        '<span class="mono tabular" style="color:' + (b.closed ? 'var(--ink-muted)' : (b.seats > 0 ? 'var(--ok)' : 'var(--danger)')) + '">' +
                        (b.closed ? 'selesai' : b.seats + ' kursi') + '</span></label>';
                }).join('');
                batchesBox.querySelectorAll('input[name="drawerBatchPick"]').forEach(function (radio) {
                    radio.addEventListener('change', function () {
                        currentBatchIndex = Number(radio.value || 0);
                        batchesBox.querySelectorAll('.batch-option').forEach(function (lbl) {
                            lbl.classList.toggle('is-selected', Number(lbl.getAttribute('data-batch-choice')) === currentBatchIndex);
                        });
                    });
                });
            } else {
                batchesBox.innerHTML = '<p style="font-size:12px;color:var(--ink-muted)">Jadwal batch terbaru sedang disiapkan oleh admisi TUK.</p>';
            }

            openDialog('drawer', drawerBackdrop, drawerBackdrop.querySelector('[data-close-drawer]'), drawerEscape);
        };

        var drawerTriggerPrev = function () {
            for (var i = dialogStack.length - 1; i >= 0; i--) {
                if (dialogStack[i].el === drawerBackdrop) return dialogStack[i].prevFocus;
            }
            return null;
        };
        var inheritPrevFocus = function (backdrop, prev) {
            if (!prev) return;
            for (var i = dialogStack.length - 1; i >= 0; i--) {
                if (dialogStack[i].el === backdrop) { dialogStack[i].prevFocus = prev; break; }
            }
        };
        var openRegisterModal = function () {
            if (!currentProgram) return;
            document.dispatchEvent(new CustomEvent('dmi:register-modal-opening'));
            var p = currentProgram;
            var inheritedPrev = drawerTriggerPrev();
            closeDrawer({ skipRestore: true });

            var subtitleEl = regBackdrop.querySelector('[data-reg-subtitle]');
            if (subtitleEl) {
                subtitleEl.textContent = p.title + ' / ' + p.schemeLabel;
            }
            var progInput = regBackdrop.querySelector('[data-reg-program-id]');
            if (progInput) {
                progInput.value = p.id;
            }
            var batchSel = regBackdrop.querySelector('[data-reg-batch]');
            var feesBox = regBackdrop.querySelector('[data-reg-fees]');
            var submitBtn = regBackdrop.querySelector('button[type="submit"]');
            // Tamu (@guest) tidak punya <form> di modal — cukup subtitle,
            // tidak boleh crash menyentuh selector form yang null.
            if (!batchSel || !feesBox) {
                openDialog('reg', regBackdrop, regBackdrop.querySelector('[data-close-reg]'), regEscape);
                inheritPrevFocus(regBackdrop, inheritedPrev);
                return;
            }
            var allClosed = p.batches && p.batches.length > 0 && p.batches.every(function (b) { return b.closed; });
            var firstOpen = -1;
            if (p.batches && p.batches.length > 0) {
                for (var bi = 0; bi < p.batches.length; bi++) {
                    if (!p.batches[bi].closed) { firstOpen = bi; break; }
                }
                var chosen = currentBatchIndex;
                if (chosen < 0 || chosen >= p.batches.length || p.batches[chosen].closed) {
                    chosen = firstOpen;
                }
                batchSel.innerHTML = p.batches.map(function (b, idx) {
                    return '<option value="' + idx + '"' + (idx === chosen ? ' selected' : '') + (b.closed ? ' disabled' : '') + '>' +
                        esc(b.label) + ' · ' + esc(b.place) + ' (' + (b.closed ? 'sudah selesai' : b.seats + ' kursi') + ')</option>';
                }).join('');
            } else {
                batchSel.innerHTML = '<option value="0">Jadwal menyusul</option>';
            }

            var feeLines = p.scheme === 'bnsp'
                ? '<div style="display:flex;justify-content:space-between;color:var(--ink-soft)"><span>Biaya uji kompetensi</span><span>' + rp(p.feeUji) + '</span></div>' +
                  '<div style="display:flex;justify-content:space-between;color:var(--ink-soft)"><span>Biaya pelatihan</span><span>' + rp(p.feeLatih) + '</span></div>'
                : '<div style="display:flex;justify-content:space-between;color:var(--ink-soft)"><span>Biaya pelatihan</span><span>' + rp(p.feeLatih) + '</span></div>' +
                  '<div style="display:flex;justify-content:space-between;color:var(--ink-soft)"><span>Biaya uji kompetensi</span><span>Tidak termasuk</span></div>';
            feesBox.innerHTML = feeLines +
                '<div style="display:flex;justify-content:space-between;font-weight:700;color:var(--ink);padding-top:6px;border-top:1px solid var(--line)"><span>Total</span><span>' + rp(p.price) + '</span></div>';

            if (submitBtn) {
                if (allClosed) {
                    submitBtn.disabled = true;
                    submitBtn.textContent = 'Semua batch selesai';
                } else {
                    submitBtn.disabled = false;
                    submitBtn.textContent = 'Kirim Pendaftaran';
                }
            }

            openDialog('reg', regBackdrop, regBackdrop.querySelector('[data-close-reg]'), regEscape);
            inheritPrevFocus(regBackdrop, inheritedPrev);
        };

        document.querySelectorAll('[data-open-syllabus]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                openDrawer(btn.getAttribute('data-open-syllabus'));
            });
        });

        var drawerRegBtn = drawerBackdrop.querySelector('[data-drawer-register]');
        if (drawerRegBtn) drawerRegBtn.addEventListener('click', openRegisterModal);

        drawerBackdrop.querySelectorAll('[data-close-drawer]').forEach(function (el) { el.addEventListener('click', closeDrawer); });
        drawerBackdrop.addEventListener('click', function (e) { if (e.target === drawerBackdrop) closeDrawer(); });
        regBackdrop.querySelectorAll('[data-close-reg]').forEach(function (el) { el.addEventListener('click', closeReg); });
        regBackdrop.addEventListener('click', function (e) { if (e.target === regBackdrop) closeReg(); });
    }

    // Verify Modal & WebP Certificate Preview + Lightbox
    var verifyModal = document.getElementById('verifyModal');
    var lightbox = document.getElementById('certLightbox');

    var escHtml = function (s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    };

    var closeLightbox = null;
    var lightboxEscape = function () { if (closeLightbox) closeLightbox(); };
    var openLightbox = function (certId, webp) {
        if (!lightbox || !webp) return;
        lightbox.querySelector('[data-lightbox-img]').setAttribute('src', webp.dataUrl);
        lightbox.querySelector('[data-lightbox-meta]').textContent =
            certId + ' · ' + webp.width + '×' + webp.height + 'px · ' + webp.mimeType + ' (' + webp.sizeKb + ' KB)';
        var dl = lightbox.querySelector('[data-lightbox-download]');
        dl.onclick = function () {
            if (window.DmiCert) window.DmiCert.downloadPdf(certId, webp.dataUrl);
        };
        openDialog('lightbox', lightbox, lightbox.querySelector('[data-lightbox-close]'), lightboxEscape);
    };

    if (lightbox) {
        closeLightbox = function () { closeDialog('lightbox', lightbox, {}); };
        lightbox.querySelector('[data-lightbox-close]').addEventListener('click', closeLightbox);
        lightbox.addEventListener('click', function (e) { if (e.target === lightbox) closeLightbox(); });
    }

    // Halaman standalone /verifikasi?cert=...
    var pageWebpPanel = document.getElementById('verifikasi-webp-panel');
    if (pageWebpPanel) {
        var initPageWebp = function () {
            if (!window.DmiCert) return;
            var certData = {};
            try { certData = JSON.parse(pageWebpPanel.getAttribute('data-page-cert') || '{}'); } catch (e) {}
            window.DmiCert.renderToWebp(certData).catch(function () { return null; }).then(function (webp) {
                if (!webp) return;
                pageWebpPanel.querySelector('[data-page-webp-img]').setAttribute('src', webp.dataUrl);
                pageWebpPanel.querySelector('[data-page-webp-meta]').textContent = webp.mimeType + ' · ' + webp.sizeKb + ' KB';
                pageWebpPanel.querySelectorAll('[data-page-zoom]').forEach(function (b) {
                    b.addEventListener('click', function () { openLightbox(certData.certId, webp); });
                });
                pageWebpPanel.querySelector('[data-page-download]').addEventListener('click', function () {
                    window.DmiCert.downloadPdf(certData.certId, webp.dataUrl);
                });
                pageWebpPanel.classList.remove('is-hidden');
                var ssrCard = document.getElementById('kartu-sertifikat');
                if (ssrCard) ssrCard.classList.add('cert--webp-ready');
            });
        };
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initPageWebp);
        } else {
            initPageWebp();
        }
    }

    if (verifyModal) {
        var vInput = verifyModal.querySelector('[data-verify-modal-input]');
        var vForm = verifyModal.querySelector('[data-verify-modal-form]');
        var vResult = verifyModal.querySelector('[data-verify-modal-result]');
        var vSubmit = verifyModal.querySelector('[data-verify-modal-submit]');
        var vChallengeBox = verifyModal.querySelector('[data-verify-modal-challenge]');
        var modalChallengeState = { turnstileToken: '', challengeToken: '', challengeAnswer: '' };
        var turnstileScriptLoaded = false;

        var clearModalChallenge = function () {
            modalChallengeState = { turnstileToken: '', challengeToken: '', challengeAnswer: '' };
            if (vChallengeBox) {
                vChallengeBox.innerHTML = '';
                vChallengeBox.classList.add('is-hidden');
            }
        };

        var showModalChallenge = function (meta) {
            if (!vChallengeBox) return;
            vChallengeBox.classList.remove('is-hidden');
            if (meta && meta.turnstileConfigured && meta.siteKey) {
                vChallengeBox.innerHTML =
                    '<div class="verify-challenge-box__head"><strong>Verifikasi Keamanan Diperlukan</strong>' +
                    '<span>Selesaikan Cloudflare Turnstile lalu klik Verifikasi kembali.</span></div>' +
                    '<div data-modal-turnstile-slot></div>';
                var slot = vChallengeBox.querySelector('[data-modal-turnstile-slot]');
                var mountWidget = function () {
                    if (window.turnstile && slot) {
                        window.turnstile.render(slot, {
                            sitekey: meta.siteKey,
                            callback: function (tok) { modalChallengeState.turnstileToken = tok || ''; }
                        });
                    }
                };
                if (window.turnstile) {
                    mountWidget();
                } else if (!turnstileScriptLoaded) {
                    turnstileScriptLoaded = true;
                    window.__dmiTurnstileOnLoad = mountWidget;
                    var tsScript = document.createElement('script');
                    var hostNonceEl = document.querySelector('script[nonce]');
                    if (hostNonceEl && hostNonceEl.nonce) tsScript.nonce = hostNonceEl.nonce;
                    tsScript.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&onload=__dmiTurnstileOnLoad';
                    tsScript.async = true;
                    document.head.appendChild(tsScript);
                }
                return;
            }
            if (meta && meta.challenge && meta.challenge.token) {
                modalChallengeState.challengeToken = meta.challenge.token;
                modalChallengeState.challengeAnswer = '';
                vChallengeBox.innerHTML =
                    '<div class="verify-challenge-box__head"><strong>Verifikasi Keamanan Diperlukan</strong>' +
                    '<span>Aktif setelah beberapa percobaan pencarian gagal. Menghitung bukti kerja…</span></div>';
                solveModalPow(meta.challenge);
            }
        };

        // Proof-of-work: hitung nonce SHA-256 di klien agar bot tidak bisa
        // menjawab tantangan tanpa biaya komputasi (dulu: soal aritmetika).
        var solveModalPow = function (challenge) {
            var targetToken = challenge.token || '';
            var label = vChallengeBox.querySelector('span');
            var finish = function (nonce) {
                if (modalChallengeState.challengeToken !== targetToken) return;
                if (!nonce) {
                    if (label) label.textContent = 'Gagal menghitung bukti kerja. Muat ulang halaman.';
                    return;
                }
                modalChallengeState.challengeAnswer = nonce;
                if (label) label.textContent = 'Bukti kerja selesai. Klik Verifikasi untuk melanjutkan.';
            };
            if (!window.DmiPow) {
                if (label) label.textContent = 'Pemecah bukti kerja tidak termuat. Muat ulang halaman.';
                return;
            }
            if (typeof window.DmiPow.solveAsync === 'function') {
                window.DmiPow.solveAsync(challenge.challenge, challenge.difficulty, finish);
            } else {
                window.setTimeout(function () {
                    finish(window.DmiPow.solve(challenge.challenge, challenge.difficulty));
                }, 0);
            }
        };

        var closeVerify = function () {
            // Bersihkan state agar buka ulang tidak menampilkan
            // hasil verifikasi sertifikat sebelumnya.
            vResult.innerHTML = '';
            clearModalChallenge();
            if (vInput) vInput.value = '';
            closeDialog('verify', verifyModal, {});
        };

        var renderNotFound = function (id) {
            var wellFormed = /^DMI-BNSP-\d{4}-[A-Z]{2,4}-\d{4}(-[0-9A-HJKMNP-TV-Z]{8})?$/.test(id);
            vResult.innerHTML =
                '<div class="alert alert--error" style="margin-bottom:0"><strong>' +
                (wellFormed ? 'ID tidak terdaftar pada basis data TUK' : 'Format ID tidak dikenali') +
                ' (' + escHtml(id) + ')</strong><p style="margin-top:4px;font-size:13px">' +
                (wellFormed
                    ? 'Format ID benar, namun tidak ada kredensial dengan nomor tersebut.'
                    : 'Format yang berlaku adalah DMI-BNSP-TAHUN-KODE-NOMOR-BLOKACAK, contoh DMI-BNSP-2026-XX-0001-7QX9K2MA.') +
                '</p></div>';
        };

        var renderChallengePrompt = function (msg) {
            vResult.innerHTML =
                '<div class="alert alert--warn" style="margin-bottom:0"><strong>Verifikasi Keamanan Diperlukan</strong>' +
                '<p style="margin-top:4px;font-size:13px">' + escHtml(msg || 'Selesaikan verifikasi di atas lalu klik Verifikasi kembali.') + '</p></div>';
        };

        var runLookup = function (rawId) {
            var clean = String(rawId || '').trim().toUpperCase();
            if (vInput) vInput.value = clean;
            if (!clean) {
                vResult.innerHTML = '<div style="padding:24px;text-align:center;border:1px dashed var(--line-strong);border-radius:var(--radius);font-size:13.5px;color:var(--ink-muted)">Masukkan ID sertifikat untuk memulai pemeriksaan.</div>';
                return;
            }
            if (vSubmit) { vSubmit.disabled = true; vSubmit.textContent = 'Memeriksa...'; }
            var reqHeaders = { 'Accept': 'application/json' };
            if (modalChallengeState.turnstileToken) {
                reqHeaders['X-Turnstile-Token'] = modalChallengeState.turnstileToken;
            }
            if (modalChallengeState.challengeToken && modalChallengeState.challengeAnswer) {
                reqHeaders['X-Verify-Challenge-Token'] = modalChallengeState.challengeToken;
                reqHeaders['X-Verify-Challenge-Answer'] = modalChallengeState.challengeAnswer;
            }
            fetch('/api/certificates/' + encodeURIComponent(clean), { headers: reqHeaders })
                .then(function (res) {
                    return res.json().catch(function () { return {}; }).then(function (data) {
                        if (res.status === 422 || res.status === 429) {
                            showModalChallenge(data);
                            var challengeErr = new Error(data.message || 'Verifikasi keamanan diperlukan.');
                            challengeErr.isChallenge = true;
                            throw challengeErr;
                        }
                        if (!res.ok) {
                            if (data && data.turnstileRequired) {
                                showModalChallenge(data);
                            }
                            var nf = new Error('Not found'); nf.isNotFound = true; throw nf;
                        }
                        clearModalChallenge();
                        return data;
                    });
                })
                .then(function (cert) {
                    if (!window.DmiCert) return;
                    return window.DmiCert.renderToWebp(cert).then(function (webp) {
                        var isRevoked = cert.status === 'revoked';
                        var isExpired = cert.expired === true;
                        var isBad = isRevoked || isExpired;
                        var privacyBadge = cert.holderMasked
                            ? ' <span class="verify-privacy-note">Privasi UU PDP · Disamarkan sebagian</span>'
                            : '';
                        vResult.innerHTML =
                            '<div class="verify-result-card ' + (isBad ? 'verify-result-card--revoked' : '') + '">' +
                            '<div class="verify-result-card__head">' +
                            '<span style="font-size:12px;font-weight:600;color:' + (isBad ? 'var(--danger)' : 'var(--ok)') + '">' +
                            (isRevoked ? 'Sertifikat Dicabut (Revoked)' : (isExpired ? 'Sertifikat Kedaluwarsa' : 'Terverifikasi / Sertifikat BNSP Valid')) + '</span>' +
                            '<span class="mono" style="color:var(--ink);font-size:12px">' + escHtml(cert.certId) + '</span></div>' +
                            '<div class="verify-result-card__body">' +
                            '<div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px">' +
                            '<span class="mono" style="color:var(--ink-muted);font-size:12px">Pratinjau Sertifikat Digital <span style="color:var(--accent-strong);margin-left:6px">' +
                            escHtml(webp.mimeType) + ' · ' + webp.sizeKb + ' KB</span></span>' +
                            '<div style="display:flex;gap:8px">' +
                            '<button type="button" class="btn btn--soft btn--sm" data-modal-zoom>Perbesar</button>' +
                            '<button type="button" class="btn btn--sm" data-modal-dl>Simpan PDF</button>' +
                            '<a class="btn btn--ghost btn--sm" href="/verifikasi?cert=' + encodeURIComponent(cert.certId) + '">Halaman Cetak</a>' +
                            '</div></div>' +
                            '<div class="webp-frame"><button type="button" class="webp-frame__btn" data-modal-zoom><img src="' + webp.dataUrl + '" alt="Sertifikat ' + escHtml(cert.certId) + '"></button></div>' +
                            '<div><div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px">' +
                            '<div style="font-family:var(--font-display);font-size:18px;font-weight:700;color:var(--ink)">' + escHtml(cert.holder) + '</div>' +
                            privacyBadge + '</div>' +
                            '<div style="font-size:13.5px;font-weight:500;color:var(--accent-strong)">' + escHtml(cert.scheme) + '</div></div>' +
                            '<dl class="verify-dl">' +
                            '<div><dt>Skema / Grup Unit</dt><dd>' + escHtml(cert.scheme) + ' / ' + escHtml(cert.unitGroup) + '</dd></div>' +
                            '<div><dt>Asesor</dt><dd>' + escHtml(cert.assessor) + '</dd></div>' +
                            '<div><dt>No. Registrasi BNSP</dt><dd style="font-family:var(--font-mono)">' + escHtml(cert.regBnsp) + '</dd></div>' +
                            '<div><dt>Masa Berlaku</dt><dd>' + escHtml(cert.issuedLabel) + ' s/d ' + escHtml(cert.validLabel) + '</dd></div>' +
                            '<div><dt>Gelombang / Batch</dt><dd>' + escHtml(cert.batchLabel || '—') + '</dd></div>' +
                            '<div><dt>Versi Template</dt><dd style="font-family:var(--font-mono)">' + escHtml(cert.templateVersion || '—') + '</dd></div>' +
                            '</dl>' +
                            '<div class="curriculum-box"><div style="font-family:var(--font-mono);font-size:12px;color:var(--ink-muted);margin-bottom:4px">CAP INTEGRITAS / SHA-256</div>' +
                            '<div style="font-family:var(--font-mono);font-size:12px;color:var(--ink);word-break:break-all">' + escHtml(webp.groupedDigest) + '</div></div>' +
                            '</div></div>';

                        vResult.querySelectorAll('[data-modal-zoom]').forEach(function (btn) {
                            btn.addEventListener('click', function () { openLightbox(cert.certId, webp); });
                        });
                        vResult.querySelector('[data-modal-dl]').addEventListener('click', function () {
                            window.DmiCert.downloadPdf(cert.certId, webp.dataUrl);
                        });
                    });
                })
                .catch(function (err) {
                    if (err && err.isChallenge) {
                        renderChallengePrompt(err.message);
                        return;
                    }
                    if (err && err.isNotFound) {
                        renderNotFound(clean);
                        return;
                    }
                    // Kegagalan jaringan/render bukan "tidak
                    // terdaftar" — tampilkan error jujur yang bisa dicoba lagi.
                    vResult.innerHTML =
                        '<div class="alert alert--error" style="margin-bottom:0"><strong>Gagal memeriksa sertifikat</strong>' +
                        '<p style="margin-top:4px;font-size:13px">Terjadi gangguan saat menghubungi server. Coba lagi beberapa saat.</p></div>';
                })
                .finally(function () {
                    if (vSubmit) { vSubmit.disabled = false; vSubmit.textContent = 'Verifikasi'; }
                });
        };

        var verifyEscape = function () { closeVerify(); };
        document.querySelectorAll('[data-open-verify]').forEach(function (trigger) {
            trigger.addEventListener('click', function () {
                var preset = trigger.getAttribute('data-open-verify') || '';
                openDialog('verify', verifyModal, !preset && vInput ? vInput : verifyModal.querySelector('[data-close-verify]'), verifyEscape);
                runLookup(preset);
            });
        });

        if (vForm) {
            vForm.addEventListener('submit', function (e) {
                e.preventDefault();
                runLookup(vInput ? vInput.value : '');
            });
        }

        verifyModal.querySelectorAll('[data-close-verify]').forEach(function (el) {
            el.addEventListener('click', closeVerify);
        });
        verifyModal.addEventListener('click', function (e) {
            if (e.target === verifyModal) closeVerify();
        });
    }

    // Switch tab Masuk / Daftar Akun pada /masuk
    var authTabs = document.querySelectorAll('[data-auth-tab]');
    var authPanels = document.querySelectorAll('[data-auth-panel]');
    if (authTabs.length && authPanels.length) {
        var authHeading = document.querySelector('[data-auth-heading]');
        var activateAuthTab = function (tab, moveFocus) {
            var target = tab.getAttribute('data-auth-tab');
            authTabs.forEach(function (t) {
                var on = t === tab;
                t.classList.toggle('is-active', on);
                t.setAttribute('aria-selected', on ? 'true' : 'false');
                t.tabIndex = on ? 0 : -1;
            });
            authPanels.forEach(function (panel) {
                var on = panel.getAttribute('data-auth-panel') === target;
                panel.classList.toggle('is-hidden', !on);
            });
            if (authHeading) {
                authHeading.textContent = target === 'register' ? 'Daftar Akun Peserta' : 'Masuk Portal Dharma Masagi';
            }
            if (moveFocus) tab.focus();
        };
        authTabs.forEach(function (tab) {
            tab.addEventListener('click', function () { activateAuthTab(tab, false); });
            tab.addEventListener('keydown', function (e) {
                var list = Array.prototype.slice.call(authTabs);
                var i = list.indexOf(tab);
                if (e.key === 'ArrowRight' || e.key === 'ArrowDown') {
                    e.preventDefault();
                    activateAuthTab(list[(i + 1) % list.length], true);
                } else if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') {
                    e.preventDefault();
                    activateAuthTab(list[(i - 1 + list.length) % list.length], true);
                } else if (e.key === 'Home') {
                    e.preventDefault();
                    activateAuthTab(list[0], true);
                } else if (e.key === 'End') {
                    e.preventDefault();
                    activateAuthTab(list[list.length - 1], true);
                }
            });
        });
    }

    // Auto-ping WhatsApp Admisi sekali saat kembali dari POST /kontak atau /daftar
    var waAutoLink = document.querySelector('a[data-wa-auto-ping]');
    if (waAutoLink) {
        var waUrl = waAutoLink.getAttribute('href') || '';
        if (waUrl.indexOf('https://wa.me/') === 0) {
            var waAnchor = document.createElement('a');
            waAnchor.href = waUrl;
            waAnchor.target = '_blank';
            waAnchor.rel = 'noopener noreferrer';
            waAnchor.style.display = 'none';
            document.body.appendChild(waAnchor);
            waAnchor.click();
            document.body.removeChild(waAnchor);
        }
    }

    // Anchor smooth scroll khusus klik navigasi (tanpa membuat wheel/trackpad lag)
    document.querySelectorAll('a[href^="#"]').forEach(function (anchor) {
        if (anchor.classList.contains('skip-link')) return; // biarkan native focus/scroll
        anchor.addEventListener('click', function (e) {
            var id = anchor.getAttribute('href');
            if (!id || id === '#') return;
            var targetEl = document.querySelector(id);
            if (!targetEl) return;
            e.preventDefault();
            var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            targetEl.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'start' });
            if (history && history.pushState) history.pushState(null, '', id);
        });
    });

    // Fallback hover prefetch bagi browser tanpa Speculation Rules API
    if (!('supports' in HTMLScriptElement) || !HTMLScriptElement.supports('speculationrules')) {
        var prefetchedUrls = Object.create(null);
        var queuePrefetch = function (anchor) {
            if (!anchor || anchor.hasAttribute('download') || anchor.hasAttribute('data-no-prerender')) return;
            var rawHref = anchor.getAttribute('href') || '';
            if (!rawHref || rawHref.charAt(0) === '#' || /^(mailto:|tel:|javascript:)/i.test(rawHref)) return;
            try {
                var resolved = new URL(anchor.href, window.location.origin);
                if (resolved.origin !== window.location.origin) return;
                if (/^\/(admin|keluar|daftar|masuk|akun|email|lupa-password|reset-password|verifikasi)/.test(resolved.pathname) || /ekspor/.test(resolved.pathname)) return;
                var key = resolved.pathname + resolved.search;
                if (key === (window.location.pathname + window.location.search) || prefetchedUrls[key]) return;
                prefetchedUrls[key] = true;
                var link = document.createElement('link');
                link.rel = 'prefetch';
                link.href = resolved.href;
                link.as = 'document';
                document.head.appendChild(link);
            } catch (e) {}
        };
        document.addEventListener('pointerenter', function (e) {
            if (e.target && typeof e.target.closest === 'function') {
                queuePrefetch(e.target.closest('a[href]'));
            }
        }, true);
        document.addEventListener('touchstart', function (e) {
            if (e.target && typeof e.target.closest === 'function') {
                queuePrefetch(e.target.closest('a[href]'));
            }
        }, { passive: true, capture: true });
    }
})();
