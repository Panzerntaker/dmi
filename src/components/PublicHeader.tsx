import React, { useEffect, useState } from 'react';
import { Menu, X, User as UserIcon, ShieldCheck, Moon, Sun } from 'lucide-react';
import { DMI_BRAND_MARK } from '../data/brandAssets';

interface PublicHeaderProps {
  theme: 'light' | 'dark';
  onToggleTheme: () => void;
  userEmail: string | null;
  userName: string | null;
  isAdmin: boolean;
  isSandboxAdmin: boolean;
  onOpenAuth: () => void;
  onEnterAdmin: () => void;
}

const NAV_LINKS = [
  { href: '#tentang', label: 'Profil' },
  { href: '#layanan', label: 'Layanan' },
  { href: '#katalog', label: 'Katalog' },
  { href: '#verifikasi', label: 'Verifikasi' },
  { href: '#kontak', label: 'Kontak' },
];

export const PublicHeader: React.FC<PublicHeaderProps> = ({
  theme,
  onToggleTheme,
  userEmail,
  userName,
  isAdmin,
  isSandboxAdmin,
  onOpenAuth,
  onEnterAdmin,
}) => {
  const [mobileOpen, setMobileOpen] = useState(false);

  useEffect(() => {
    if (!mobileOpen) return;
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') setMobileOpen(false);
    };
    window.addEventListener('keydown', onKeyDown);
    return () => window.removeEventListener('keydown', onKeyDown);
  }, [mobileOpen]);

  const firstName = userName
    ? userName.trim().split(/\s+/)[0]
    : userEmail
      ? userEmail.split('@')[0]
      : '';

  return (
    <>
      <header
        id="top"
        className="sticky top-0 z-40 h-16 bg-[#F5F0E6]/75 dark:bg-[#0A1628]/72 backdrop-blur-xl backdrop-saturate-150 border-b border-[#DFD5C3]/80 dark:border-[#243D66]/70 shadow-[0_1px_14px_rgba(14,31,56,0.06)] dark:shadow-[0_4px_20px_rgba(0,0,0,0.32)] transition-colors"
      >
        <div className="max-w-[1160px] mx-auto px-5 h-full flex items-center justify-between gap-4">
          {/* Zone 1: Brand mark + single-line wordmark */}
          <a
            href="#top"
            className="flex items-center gap-2.5 shrink-0 focus-visible:outline-2 focus-visible:outline-[#E05A1E] rounded"
            aria-label="PT Dharma Masagi Indonesia, beranda"
          >
            <span className="inline-flex items-center justify-center rounded-lg dark:bg-[#F4EFE6]/92 dark:px-1.5 dark:py-1 dark:ring-1 dark:ring-white/25 transition-colors">
              <img
                src={DMI_BRAND_MARK}
                alt="Logo PT Dharma Masagi Indonesia"
                className="h-7 w-auto object-contain"
              />
            </span>
            <span className="font-semibold text-[15px] tracking-tight text-[#0E1F38] dark:text-[#F4EFE6] whitespace-nowrap">
              Dharma Masagi
            </span>
          </a>

          {/* Zone 2: Primary navigation (5 concise single-line links) */}
          <nav
            aria-label="Navigasi utama"
            className="hidden md:flex items-center gap-1"
          >
            {NAV_LINKS.map((link) => (
              <a
                key={link.href}
                href={link.href}
                className="px-3 py-2 rounded-md text-[13.5px] font-medium text-[#3E4F69] dark:text-[#C7BFAF] hover:text-[#0E1F38] dark:hover:text-[#F4EFE6] hover:bg-[#EAE2D3]/80 dark:hover:bg-[#172C4D] transition-colors whitespace-nowrap"
              >
                {link.label}
              </a>
            ))}
          </nav>

          {/* Zone 3: Single clear structural action CTA (Navy in Light, Warm Sand in Dark) */}
          <div className="flex items-center gap-2">
            {isAdmin || isSandboxAdmin ? (
              <button
                type="button"
                onClick={onEnterAdmin}
                data-testid="header-admin-btn"
                className="inline-flex items-center gap-2 h-10 px-4 rounded-lg bg-[#0E1F38] dark:bg-[#EDE4D3] text-[#FDFBF7] dark:text-[#0A1628] text-[13px] font-semibold hover:bg-[#183157] dark:hover:bg-[#F7F1E6] transition-colors cursor-pointer whitespace-nowrap shadow-xs"
              >
                <ShieldCheck className="w-4 h-4 shrink-0" />
                <span>Panel Admin</span>
              </button>
            ) : (
              <button
                type="button"
                onClick={onOpenAuth}
                data-testid="header-login-btn"
                className="inline-flex items-center gap-2 h-10 px-4 rounded-lg bg-[#0E1F38] dark:bg-[#EDE4D3] text-[#FDFBF7] dark:text-[#0A1628] text-[13px] font-semibold hover:bg-[#183157] dark:hover:bg-[#F7F1E6] transition-colors cursor-pointer whitespace-nowrap shadow-xs"
              >
                <UserIcon className="w-4 h-4 shrink-0" />
                <span>{userEmail ? firstName : 'Masuk'}</span>
              </button>
            )}

            <button
              type="button"
              onClick={() => setMobileOpen((prev) => !prev)}
              aria-expanded={mobileOpen}
              aria-label={mobileOpen ? 'Tutup menu navigasi' : 'Buka menu navigasi'}
              className="md:hidden inline-flex items-center justify-center w-10 h-10 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] text-[#0E1F38] dark:text-[#F4EFE6] hover:bg-[#FDFBF7] dark:hover:bg-[#172C4D] cursor-pointer"
            >
              {mobileOpen ? <X className="w-5 h-5" /> : <Menu className="w-5 h-5" />}
            </button>
          </div>
        </div>

        {/* Mobile navigation drawer with glass-morphism */}
        {mobileOpen && (
          <nav
            aria-label="Navigasi seluler"
            className="md:hidden bg-[#FDFBF7]/90 dark:bg-[#0E1E36]/88 backdrop-blur-xl backdrop-saturate-150 border-b border-[#DFD5C3]/80 dark:border-[#243D66]/80 px-5 py-3 shadow-xl"
          >
            <div className="flex flex-col divide-y divide-[#DFD5C3] dark:divide-[#1F365B]">
              {NAV_LINKS.map((link) => (
                <a
                  key={link.href}
                  href={link.href}
                  onClick={() => setMobileOpen(false)}
                  className="py-3 text-sm font-medium text-[#0E1F38] dark:text-[#F4EFE6]"
                >
                  {link.label}
                </a>
              ))}
              <a
                href="#mitra"
                onClick={() => setMobileOpen(false)}
                className="py-3 text-sm font-medium text-[#3E4F69] dark:text-[#C7BFAF]"
              >
                Mitra Institusi (14)
              </a>
              <a
                href="#asesor"
                onClick={() => setMobileOpen(false)}
                className="py-3 text-sm font-medium text-[#3E4F69] dark:text-[#C7BFAF]"
              >
                Asesor &amp; Trainer (6)
              </a>
            </div>
          </nav>
        )}
      </header>

      {/* Floating light/dark theme toggle (bottom-left, outside header) */}
      <button
        type="button"
        onClick={onToggleTheme}
        data-testid="theme-toggle-fab"
        aria-label={theme === 'dark' ? 'Beralih ke mode terang' : 'Beralih ke mode gelap'}
        title={theme === 'dark' ? 'Beralih ke mode terang' : 'Beralih ke mode gelap'}
        className="fixed left-3.5 bottom-3.5 sm:left-5 sm:bottom-5 z-40 w-10 h-10 sm:w-11 sm:h-11 rounded-full bg-[#FDFBF7]/80 dark:bg-[#132645]/78 backdrop-blur-xl backdrop-saturate-150 border border-[#C9BDA7]/85 dark:border-[#345485]/80 text-[#0E1F38] dark:text-[#EDE4D3] shadow-[0_6px_20px_rgba(14,31,56,0.14)] dark:shadow-[0_6px_20px_rgba(0,0,0,0.45)] hover:border-[#0E1F38] dark:hover:border-[#EDE4D3] flex items-center justify-center transition-colors cursor-pointer"
      >
        {theme === 'dark' ? (
          <Sun className="w-[17px] h-[17px] sm:w-[18px] sm:h-[18px] text-[#EDE4D3]" />
        ) : (
          <Moon className="w-[17px] h-[17px] sm:w-[18px] sm:h-[18px]" />
        )}
      </button>
    </>
  );
};
