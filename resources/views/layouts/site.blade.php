@php
    $dmi ??= config('dmi');
    $routeName = request()->route()?->getName();
    $isHome = $routeName === 'home';
    $homePrefix = $isHome ? '' : url('/');
    $user = auth()->user();
    // Satu sumber kebenaran otoritas: Admin::grantsAdmin() (role admin DAN
    // baris allowlist ber-uid sama). Sebelumnya layout ini menyusun ulang
    // syaratnya sendiri dengan `email OR uid`, sehingga tampilan "masuk sebagai
    // admin" bisa berbeda dari gerbang yang sebenarnya menolak.
    $isAdminUser = $user !== null && \App\Models\Admin::grantsAdmin($user);
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="@yield('description', $dmi['intro'])">
    @hasSection('robots')
        <meta name="robots" content="@yield('robots')">
    @endif
    <title>@yield('title', $dmi['name'])</title>
    <link rel="icon" href="{{ asset('images/dmi-brand-mark.png') }}" type="image/png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=DM+Sans:ital,opsz,wght@0,9..40,400..700;1,9..40,400..700&family=JetBrains+Mono:wght@400;500;600&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" >
    <noscript><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=DM+Sans:ital,opsz,wght@0,9..40,400..700;1,9..40,400..700&family=JetBrains+Mono:wght@400;500;600&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap"></noscript>
    <script nonce="@cspNonce">
    // Aksi generik pengganti atribut inline (CSP tanpa 'unsafe-inline').
    document.addEventListener('change', function (ev) {
        var el = ev.target;
        if (el && el.hasAttribute && el.hasAttribute('data-auto-submit') && el.form) {
            el.form.submit();
        }
    }, true);
    document.addEventListener('submit', function (ev) {
        var form = ev.target;
        var msg = form && form.getAttribute ? form.getAttribute('data-confirm') : null;
        if (msg && !window.confirm(msg)) {
            ev.preventDefault();
        }
    }, true);
    document.addEventListener('error', function (ev) {
        var img = ev.target;
        if (!img || img.tagName !== 'IMG') return;
        if (img.hasAttribute('data-monogram-fallback')) {
            var box = img.parentNode;
            if (box) box.textContent = box.getAttribute('data-monogram') || '';
        } else if (img.hasAttribute('data-remove-on-error')) {
            img.remove();
        }
    }, true);
        (function () {
            try {
                var saved = localStorage.getItem('dmi_theme');
                var prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
                if (saved === 'dark' || (!saved && prefersDark)) {
                    document.documentElement.classList.add('dark');
                }
            } catch (e) {}
        })();
    </script>
    <link rel="stylesheet" href="{{ asset('css/dmi.css') }}?v={{ filemtime(public_path('css/dmi.css')) }}">
    <script type="speculationrules" nonce="@cspNonce">
    {
        "prerender": [
            {
                "where": {
                    "and": [
                        { "href_matches": "/*" },
                        { "not": { "href_matches": "/admin*" } },
                        { "not": { "href_matches": "/keluar*" } },
                        { "not": { "href_matches": "/daftar*" } },
                        { "not": { "selector_matches": "[data-no-prerender]" } }
                    ]
                },
                "eagerness": "moderate"
            }
        ],
        "prefetch": [
            {
                "where": {
                    "and": [
                        { "href_matches": "/verifikasi?*" },
                        { "not": { "selector_matches": "[data-no-prerender]" } }
                    ]
                },
                "eagerness": "conservative"
            }
        ]
    }
    </script>
</head>
<body>
<a class="skip-link" href="#konten">Langsung ke konten</a>

<header id="top" class="site-header">
    <div class="wrap site-header__inner">
        <a class="brand" href="{{ $isHome ? '#top' : route('home') }}" aria-label="PT Dharma Masagi Indonesia, beranda">
            <span class="brand__mark">
                <img src="{{ asset('images/dmi-brand-mark.png') }}" alt="Logo PT Dharma Masagi Indonesia">
            </span>
            <span class="brand__name">{{ $dmi['short'] }}</span>
        </a>

        <nav class="nav" aria-label="Navigasi utama">
            <a href="{{ $homePrefix }}#tentang">Profil</a>
            <a href="{{ $homePrefix }}#layanan">Layanan</a>
            <a href="{{ $homePrefix }}#katalog" class="{{ in_array($routeName, ['katalog', 'program'], true) ? 'is-active' : '' }}">Katalog</a>
            <a href="{{ $homePrefix }}#verifikasi" class="{{ $routeName === 'verifikasi' ? 'is-active' : '' }}">Verifikasi</a>
            <a href="{{ $homePrefix }}#kontak" class="{{ $routeName === 'kontak' ? 'is-active' : '' }}">Kontak</a>
        </nav>

        <div class="header-actions">
            @if ($isAdminUser)
                <a class="header-btn" href="{{ route('admin.dashboard') }}">
                    <svg class="icon icon--sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>
                    <span>Panel Admin</span>
                </a>
            @elseif ($user !== null)
                @php($firstName = explode(' ', trim((string) ($user->display_name ?: explode('@', (string) $user->email)[0])))[0])
                <a class="header-btn" href="{{ route('account') }}">
                    <svg class="icon icon--sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                    <span>{{ $firstName }}</span>
                </a>
            @else
                <a class="header-btn" href="{{ route('login') }}">
                    <svg class="icon icon--sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                    <span>Masuk</span>
                </a>
            @endif

            <button
                type="button"
                class="mobile-menu-btn"
                data-mobile-toggle
                aria-expanded="false"
                aria-controls="mobile-nav"
                aria-label="Buka menu navigasi"
            >
                <svg class="icon icon--lg menu-icon--open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="4" x2="20" y1="12" y2="12"/><line x1="4" x2="20" y1="6" y2="6"/><line x1="4" x2="20" y1="18" y2="18"/></svg>
                <svg class="icon icon--lg menu-icon--close" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
            </button>
        </div>
    </div>

    <nav id="mobile-nav" class="mobile-drawer" aria-label="Navigasi seluler">
        <div class="mobile-drawer__list">
            <a href="{{ $homePrefix }}#tentang">Profil</a>
            <a href="{{ $homePrefix }}#layanan">Layanan</a>
            <a href="{{ $homePrefix }}#katalog">Katalog</a>
            <a href="{{ $homePrefix }}#verifikasi">Verifikasi</a>
            <a href="{{ $homePrefix }}#kontak">Kontak</a>
            <a href="{{ $homePrefix }}#mitra" class="is-sub">Mitra Institusi ({{ count($dmi['partners']) }})</a>
            <a href="{{ $homePrefix }}#asesor" class="is-sub">Asesor &amp; Trainer ({{ count($dmi['personnel']) }})</a>
        </div>
    </nav>
</header>

<button
    type="button"
    class="theme-fab"
    data-theme-toggle
    aria-label="Ubah tema terang atau gelap"
    title="Ubah tema terang atau gelap"
>
    <svg class="icon theme-icon--moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>
    <svg class="icon theme-icon--sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>
</button>

<main id="konten">
    <div class="wrap" style="padding-top:18px">
        @include('partials.flash')
    </div>
    @yield('content')
</main>

<footer class="site-footer">
    <div class="wrap">
        <div class="footer__top">
            <div>
                <img class="footer__logo" src="{{ asset('images/dmi-footer-logo.png') }}" alt="{{ $dmi['name'] }}">
                <p class="footer__about">
                    Lembaga Pelatihan Kerja dan Tempat Uji Kompetensi di bawah induk {{ $dmi['parent_lsp'] }} ({{ $dmi['lsp'] }}). Pelatihan vokasi TIK, manajemen bisnis, sertifikasi BNSP, dan penyedia aplikasi CBT di Kota Bekasi.
                </p>
                <p class="footer__license">{{ $dmi['lsp'] }} &middot; {{ $dmi['parent_lsp'] }}</p>
            </div>

            <div class="footer__cols">
                <div>
                    <h4>Navigasi</h4>
                    <ul>
                        <li><a href="{{ $homePrefix }}#tentang">Profil &amp; Visi Misi</a></li>
                        <li><a href="{{ $homePrefix }}#layanan">Empat Pilar Layanan</a></li>
                        <li><a href="{{ $homePrefix }}#katalog">Katalog Skema</a></li>
                        <li><a href="{{ $homePrefix }}#mitra">{{ count($dmi['partners']) }} Institusi Mitra</a></li>
                        <li><a href="{{ $homePrefix }}#asesor">Asesor &amp; Trainer</a></li>
                    </ul>
                </div>
                <div>
                    <h4>Portal &amp; Layanan</h4>
                    <ul>
                        <li><a href="{{ route('verifikasi') }}">Verifikasi Sertifikat</a></li>
                        <li><a href="{{ route('login') }}">Masuk Peserta / Admin</a></li>
                        <li><a href="{{ route('kontak') }}">Formulir Admisi</a></li>
                    </ul>
                </div>
                <div>
                    <h4>Kanal Resmi</h4>
                    <ul>
                        <li><a href="mailto:{{ $dmi['contact']['email'] }}">{{ $dmi['contact']['email'] }}</a></li>
                        <li><a href="https://wa.me/{{ ltrim($dmi['contact']['whatsapp'], '+') }}" target="_blank" rel="noopener noreferrer">WhatsApp Admisi</a></li>
                        <li><a href="{{ $dmi['contact']['lab_maps'] }}" target="_blank" rel="noopener noreferrer">Lab TUK Bantargebang</a></li>
                    </ul>
                </div>
            </div>
        </div>

        <div class="footer__bottom">
            <p>&copy; {{ date('Y') }} PT. Dharma Masagi Indonesia. Seluruh hak cipta dilindungi.</p>
            <p class="mono-note">Jatiasih &amp; Bantargebang, Kota Bekasi</p>
        </div>
    </div>
</footer>

<script src="{{ asset('js/pow-solver.js') }}?v={{ filemtime(public_path('js/pow-solver.js')) }}" defer></script>
<script src="{{ asset('js/cert-renderer.js') }}?v={{ filemtime(public_path('js/cert-renderer.js')) }}" defer></script>
<script nonce="@cspNonce">
(function () {
    // 1. Toggle tema gelap / terang dengan Radial View Transition + fallback
    var themeTimer = null;
    document.querySelectorAll('[data-theme-toggle]').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            var root = document.documentElement;
            var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            var rect = btn.getBoundingClientRect();
            var x = (e && e.clientX) ? e.clientX : (rect.left + rect.width / 2);
            var y = (e && e.clientY) ? e.clientY : (rect.top + rect.height / 2);
            var maxR = Math.hypot(Math.max(x, window.innerWidth - x), Math.max(y, window.innerHeight - y));
            root.style.setProperty('--theme-x', x + 'px');
            root.style.setProperty('--theme-y', y + 'px');
            root.style.setProperty('--theme-r', maxR + 'px');

            var apply = function () {
                var isDark = root.classList.toggle('dark');
                try { localStorage.setItem('dmi_theme', isDark ? 'dark' : 'light'); } catch (err) {}
            };

            if (!reduced && typeof document.startViewTransition === 'function') {
                document.startViewTransition(apply);
                return;
            }

            root.classList.add('theme-transitioning');
            clearTimeout(themeTimer);
            themeTimer = setTimeout(function () {
                root.classList.remove('theme-transitioning');
            }, 360);
            apply();
        });
    });

    // 2. Menu navigasi seluler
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

    // 3. Salin teks ke clipboard (email asesor, nomor registrasi, hash)
    document.querySelectorAll('[data-copy]').forEach(function (btn) {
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
            var label = btn.querySelector('[data-copy-label]');
            var original = label ? label.textContent : btn.textContent;
            var done = function () {
                btn.classList.add('is-copied');
                if (label) label.textContent = 'Tersalin';
                setTimeout(function () {
                    btn.classList.remove('is-copied');
                    if (label) label.textContent = original;
                }, 1800);
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(value).then(done, done);
            } else {
                done();
            }
        });
    });

    // 4. Cetak sertifikat
    document.querySelectorAll('[data-print-certificate]').forEach(function (btn) {
        btn.addEventListener('click', function () { window.print(); });
    });

    // 5. Filter & pencarian katalog langsung di halaman beranda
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

    // 6. Slide-over Silabus Drawer + Modal Pendaftaran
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

        var closeDrawer = function () { drawerBackdrop.classList.remove('is-open'); document.body.style.overflow = ''; };
        var closeReg = function () { regBackdrop.classList.remove('is-open'); document.body.style.overflow = ''; };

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
            drawerBackdrop.querySelector('[data-drawer-full-link]').setAttribute('href', p.url);

            var specs = [
                ['Durasi', p.jp + ' JP'],
                ['Metode', p.scheme === 'bnsp' ? 'Online + tatap muka' : 'Online live'],
                ['Batch', p.batches.length + ' pilihan'],
                ['Jenis', p.scheme === 'bnsp' ? 'Asesmen BNSP' : 'Workshop'],
                ['Sertifikat', p.scheme === 'bnsp' ? 'BNSP + TUK DMI' : 'TUK DMI'],
                ['Biaya', rp(p.price)]
            ];
            drawerBackdrop.querySelector('[data-drawer-specs]').innerHTML = specs.map(function (item) {
                return '<div><div class="mono" style="color:var(--ink-muted);font-size:10px">' + esc(item[0]) +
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
                            esc(u.code) + '</code><span>' + esc(u.title) + '</span></div><span class="mono" style="color:var(--ink-muted);font-size:10.5px">' +
                            esc(u.type) + '</span></div>';
                    }).join('') + '</div>';
            } else {
                unitsWrap.innerHTML =
                    '<div class="curriculum-box"><h3 class="mono" style="color:var(--ink-muted);margin-bottom:4px">Status Sertifikasi · Non-BNSP</h3>' +
                    '<p style="font-size:13px;color:var(--ink-soft)">Program ini adalah pelatihan teknis mandiri. Peserta menerima sertifikat penyelesaian pelatihan dari PT Dharma Masagi Indonesia.</p></div>';
            }

            drawerBackdrop.querySelector('[data-drawer-curr-count]').textContent = String((p.curriculum || []).length);
            drawerBackdrop.querySelector('[data-drawer-curriculum]').innerHTML = (p.curriculum || []).map(function (day) {
                var items = (day.items || []).map(function (i) { return '<li>' + esc(i) + '</li>'; }).join('');
                return '<div class="curriculum-box"><h4 style="font-size:13px;margin-bottom:6px">' + esc(day.day) +
                    '</h4><ul style="margin:0;padding-left:18px;font-size:12.5px;color:var(--ink-soft)">' + items + '</ul></div>';
            }).join('');

            var batchesBox = drawerBackdrop.querySelector('[data-drawer-batches]');
            if (p.batches && p.batches.length > 0) {
                batchesBox.innerHTML = p.batches.map(function (b, idx) {
                    var isSel = idx === currentBatchIndex;
                    return '<label class="batch-option ' + (isSel ? 'is-selected' : '') + '" data-batch-choice="' + idx + '">' +
                        '<div style="display:flex;align-items:center;gap:12px">' +
                        '<input type="radio" name="drawerBatchPick" value="' + idx + '"' + (isSel ? ' checked' : '') + (b.closed ? ' disabled' : '') + ' style="width:auto;height:auto;accent-color:var(--accent)">' +
                        '<div><div style="font-weight:600;color:var(--ink)">' + esc(b.label) +
                        (b.closed ? ' <span style="font-weight:400;font-size:11px;color:var(--ink-muted)">(sudah selesai)</span>' : '') +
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

            drawerBackdrop.classList.add('is-open');
            document.body.style.overflow = 'hidden';
        };

        var openRegisterModal = function () {
            if (!currentProgram) return;
            var p = currentProgram;
            closeDrawer();

            regBackdrop.querySelector('[data-reg-subtitle]').textContent = p.title + ' / ' + p.schemeLabel;
            regBackdrop.querySelector('[data-reg-program-id]').value = p.id;
            var batchSel = regBackdrop.querySelector('[data-reg-batch]');
            if (p.batches && p.batches.length > 0) {
                batchSel.innerHTML = p.batches.map(function (b, idx) {
                    return '<option value="' + idx + '"' + (idx === currentBatchIndex ? ' selected' : '') + (b.closed ? ' disabled' : '') + '>' +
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
            regBackdrop.querySelector('[data-reg-fees]').innerHTML = feeLines +
                '<div style="display:flex;justify-content:space-between;font-weight:700;color:var(--ink);padding-top:6px;border-top:1px solid var(--line)"><span>Total</span><span>' + rp(p.price) + '</span></div>';

            regBackdrop.classList.add('is-open');
            document.body.style.overflow = 'hidden';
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

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                if (regBackdrop.classList.contains('is-open')) closeReg();
                else if (drawerBackdrop.classList.contains('is-open')) closeDrawer();
            }
        });
    }

    // 7. Verify Modal & WebP Certificate Preview + Lightbox
    var verifyModal = document.getElementById('verifyModal');
    var lightbox = document.getElementById('certLightbox');

    var escHtml = function (s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    };

    var openLightbox = function (certId, webp) {
        if (!lightbox || !webp) return;
        lightbox.querySelector('[data-lightbox-img]').setAttribute('src', webp.dataUrl);
        lightbox.querySelector('[data-lightbox-meta]').textContent =
            certId + ' · ' + webp.width + '×' + webp.height + 'px · ' + webp.mimeType + ' (' + webp.sizeKb + ' KB)';
        var dl = lightbox.querySelector('[data-lightbox-download]');
        dl.onclick = function () {
            if (window.DmiCert) window.DmiCert.downloadPdf(certId, webp.dataUrl);
        };
        lightbox.classList.add('is-open');
    };

    if (lightbox) {
        var closeLightbox = function () { lightbox.classList.remove('is-open'); };
        lightbox.querySelector('[data-lightbox-close]').addEventListener('click', closeLightbox);
        lightbox.addEventListener('click', function (e) { if (e.target === lightbox) closeLightbox(); });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && lightbox.classList.contains('is-open')) closeLightbox();
        });
    }

    // Halaman standalone /verifikasi?cert=...
    var pageWebpPanel = document.getElementById('verifikasi-webp-panel');
    if (pageWebpPanel) {
        var initPageWebp = function () {
            if (!window.DmiCert) return;
            var certData = {};
            try { certData = JSON.parse(pageWebpPanel.getAttribute('data-page-cert') || '{}'); } catch (e) {}
            window.DmiCert.renderToWebp(certData).then(function (webp) {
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
            var label = vChallengeBox.querySelector('span');
            var finish = function (nonce) {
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
            window.setTimeout(function () {
                finish(window.DmiPow.solve(challenge.challenge, challenge.difficulty));
            }, 0);
        };

        var closeVerify = function () {
            verifyModal.classList.remove('is-open');
            if (!lightbox || !lightbox.classList.contains('is-open')) document.body.style.overflow = '';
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
                            throw new Error('Not found');
                        }
                        clearModalChallenge();
                        return data;
                    });
                })
                .then(function (cert) {
                    if (!window.DmiCert) return;
                    return window.DmiCert.renderToWebp(cert).then(function (webp) {
                        var isRevoked = cert.status === 'revoked';
                        var privacyBadge = cert.holderMasked
                            ? ' <span class="verify-privacy-note">Privasi UU PDP · Disamarkan sebagian</span>'
                            : '';
                        vResult.innerHTML =
                            '<div class="verify-result-card ' + (isRevoked ? 'verify-result-card--revoked' : '') + '">' +
                            '<div class="verify-result-card__head">' +
                            '<span style="font-size:12px;font-weight:600;color:' + (isRevoked ? 'var(--danger)' : 'var(--ok)') + '">' +
                            (isRevoked ? 'Sertifikat Dicabut (Revoked)' : 'Terverifikasi / Sertifikat BNSP Valid') + '</span>' +
                            '<span class="mono" style="color:var(--ink);font-size:12px">' + escHtml(cert.certId) + '</span></div>' +
                            '<div class="verify-result-card__body">' +
                            '<div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px">' +
                            '<span class="mono" style="color:var(--ink-muted);font-size:10.5px">Pratinjau Sertifikat Digital <span style="color:var(--accent-strong);margin-left:6px">' +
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
                            '<div class="curriculum-box"><div style="font-family:var(--font-mono);font-size:10.5px;color:var(--ink-muted);margin-bottom:4px">CAP INTEGRITAS / SHA-256</div>' +
                            '<div style="font-family:var(--font-mono);font-size:11.5px;color:var(--ink);word-break:break-all">' + escHtml(webp.groupedDigest) + '</div></div>' +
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
                    renderNotFound(clean);
                })
                .finally(function () {
                    if (vSubmit) { vSubmit.disabled = false; vSubmit.textContent = 'Verifikasi'; }
                });
        };

        document.querySelectorAll('[data-open-verify]').forEach(function (trigger) {
            trigger.addEventListener('click', function () {
                var preset = trigger.getAttribute('data-open-verify') || '';
                verifyModal.classList.add('is-open');
                document.body.style.overflow = 'hidden';
                runLookup(preset);
                if (!preset && vInput) vInput.focus();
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
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && verifyModal.classList.contains('is-open') && (!lightbox || !lightbox.classList.contains('is-open'))) {
                closeVerify();
            }
        });
    }

    // 8. Switch tab Masuk / Daftar Akun pada /masuk
    var authTabs = document.querySelectorAll('[data-auth-tab]');
    var authPanels = document.querySelectorAll('[data-auth-panel]');
    if (authTabs.length && authPanels.length) {
        var authHeading = document.querySelector('[data-auth-heading]');
        authTabs.forEach(function (tab) {
            tab.addEventListener('click', function () {
                var target = tab.getAttribute('data-auth-tab');
                authTabs.forEach(function (t) {
                    var on = t === tab;
                    t.classList.toggle('is-active', on);
                    t.setAttribute('aria-selected', on ? 'true' : 'false');
                });
                authPanels.forEach(function (panel) {
                    panel.classList.toggle('is-hidden', panel.getAttribute('data-auth-panel') !== target);
                });
                if (authHeading) {
                    authHeading.textContent = target === 'register' ? 'Daftar Akun Peserta' : 'Masuk Portal Dharma Masagi';
                }
            });
        });
    }

    // 9. Auto-ping WhatsApp Admisi sekali saat kembali dari POST /kontak atau /daftar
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

    // 10. Anchor smooth scroll khusus klik navigasi (tanpa membuat wheel/trackpad lag)
    document.querySelectorAll('a[href^="#"]').forEach(function (anchor) {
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

    // 11. Fallback hover prefetch bagi browser tanpa Speculation Rules API
    if (!('supports' in HTMLScriptElement) || !HTMLScriptElement.supports('speculationrules')) {
        var prefetchedUrls = Object.create(null);
        var queuePrefetch = function (anchor) {
            if (!anchor || anchor.hasAttribute('download') || anchor.hasAttribute('data-no-prerender')) return;
            var rawHref = anchor.getAttribute('href') || '';
            if (!rawHref || rawHref.charAt(0) === '#' || /^(mailto:|tel:|javascript:)/i.test(rawHref)) return;
            try {
                var resolved = new URL(anchor.href, window.location.origin);
                if (resolved.origin !== window.location.origin) return;
                if (/^\/(admin|keluar|daftar)/.test(resolved.pathname) || /ekspor/.test(resolved.pathname)) return;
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
</script>
</body>
</html>
