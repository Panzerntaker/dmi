// Handler generik pengganti atribut inline (CSP tanpa 'unsafe-inline') — publik & admin.
    // Aksi generik pengganti atribut inline (CSP tanpa 'unsafe-inline').
    document.addEventListener('change', function (ev) {
        var el = ev.target;
        if (el && el.hasAttribute && el.hasAttribute('data-auto-submit') && el.form) {
            el.form.submit();
        }
    }, true);
    document.addEventListener('submit', function (ev) {
        var form = ev.target;
        // wave-17 H6: guard double-submit — submit pertama men-disable
        // tombol kirim agar klik ganda tidak membuat dua POST. Form
        // dengan data-confirm yang dibatalkan tetap bisa disubmit ulang.
        if (form && form.method && String(form.method).toLowerCase() === 'post') {
            form.dataset._submitted = '1';
            var btn = form.querySelector('[type="submit"], button:not([type])');
            if (btn) btn.disabled = true;
        }
        var msg = form && form.getAttribute ? form.getAttribute('data-confirm') : null;
        if (msg && !window.confirm(msg)) {
            ev.preventDefault();
            if (form) {
                delete form.dataset._submitted;
                var undo = form.querySelector('[type="submit"]:disabled, button:not([type]):disabled');
                if (undo) undo.disabled = false;
            }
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

// Tema (dmi_theme) — bersama untuk publik & panel admin (TODO100 M-2/M-3).
// Init kepala: harus sinkron sebelum stylesheet/paint agar tidak ada FOUC.
(function () {
    try {
        var saved = localStorage.getItem('dmi_theme');
        var prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
        if (saved === 'dark' || (!saved && prefersDark)) {
            document.documentElement.classList.add('dark');
        }
    } catch (e) {}
})();

// Toggle tema gelap / terang dengan Radial View Transition + fallback.
(function () {
    var themeTimer = null;
    // Delegasi di document: theme.js dimuat sinkron di <head> (anti-FOUC),
    // tombol toggle belum ada saat parse — querySelectorAll di sini = 0 node.
    document.addEventListener('click', function (e) {
            var btn = e.target && e.target.closest ? e.target.closest('[data-theme-toggle]') : null;
            if (!btn) return;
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
})();
