import React, { useEffect, useState } from 'react';
import {
  CheckCircle2,
  Clock,
  Eye,
  EyeOff,
  KeyRound,
  Lock,
  LogOut,
  Mail,
  RefreshCw,
  ShieldAlert,
  ShieldCheck,
  UserPlus,
  X,
  XCircle,
} from 'lucide-react';
import type { AuthUser, Registration } from '../types/domain';
import { formatRupiah } from '../utils/crypto';
import { validateAuthForm, type AuthFormMode } from '../utils/certificateTemplate';
import { DUMMY_ADMIN_CREDENTIALS } from '../utils/dummyAdminAuth';
import { isApiConfigured } from '../services/apiService';

export type LoginModalTab = 'login' | 'register' | 'admin-test' | 'reset-confirm';

const SANDBOX_DISABLED_MESSAGE =
  'Mode Uji Admin dinonaktifkan karena aplikasi terhubung ke backend Laravel. Masuk dengan akun admin yang terdaftar di server.';
type InternalMode = AuthFormMode | 'admin-test';

interface LoginModalProps {
  open: boolean;
  initialTab?: LoginModalTab;
  user: AuthUser | null;
  isAdmin: boolean;
  isSandboxAdmin: boolean;
  authLoading: boolean;
  authError: string;
  authNotice: string;
  myRegistrations: Registration[];
  onClose: () => void;
  onEmailLogin: (email: string, password: string) => Promise<void>;
  onEmailRegister: (displayName: string, email: string, password: string) => Promise<void>;
  onPasswordReset: (email: string) => Promise<boolean>;
  onConfirmPasswordReset: (input: {
    token: string;
    email: string;
    password: string;
  }) => Promise<boolean>;
  /** Token & email dari tautan /reset-password?token=&email= (kosong bila bukan alur reset). */
  resetTokenFromLink?: string;
  emailFromLink?: string;
  onResendVerification: () => Promise<void>;
  onRefreshVerification: () => Promise<void>;
  onClearAuthFeedback: () => void;
  onLogout: () => Promise<void>;
  onEnterAdmin: () => void;
  onDummyAdminLogin: (identifier: string, password: string) => Promise<boolean>;
  onCancelRegistration: (regCode: string) => Promise<void>;
}

const STATUS_META: Record<
  Registration['status'],
  { label: string; className: string }
> = {
  pending: {
    label: 'Menunggu Konfirmasi',
    className: 'text-amber-700 dark:text-amber-400',
  },
  confirmed: {
    label: 'Kursi Dikonfirmasi',
    className: 'text-[#B84310] dark:text-[#F5935A]',
  },
  paid: {
    label: 'Lunas / Terjadwal',
    className: 'text-emerald-700 dark:text-emerald-400',
  },
  cancelled: {
    label: 'Dibatalkan',
    className: 'text-[#637083] dark:text-[#8FA0B8]',
  },
};

export const LoginModal: React.FC<LoginModalProps> = ({
  open,
  initialTab = 'login',
  user,
  isAdmin,
  isSandboxAdmin,
  authLoading,
  authError,
  authNotice,
  myRegistrations,
  onClose,
  onEmailLogin,
  onEmailRegister,
  onPasswordReset,
  onConfirmPasswordReset,
  resetTokenFromLink = '',
  emailFromLink = '',
  onResendVerification,
  onRefreshVerification,
  onClearAuthFeedback,
  onLogout,
  onEnterAdmin,
  onDummyAdminLogin,
  onCancelRegistration,
}) => {
  // Mode sandbox ("Uji Admin" + data seed dummy) HANYA tersedia saat backend API belum dikonfigurasi.
  // Begitu VITE_API_BASE_URL diisi (produksi Laravel), seluruh akses admin melewati Sanctum + tabel admins.
  const sandboxAvailable = !isApiConfigured();
  const canUseSandbox = sandboxAvailable && isSandboxAdmin;

  const [mode, setMode] = useState<InternalMode>(initialTab);
  const [displayName, setDisplayName] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [dummyIdentifier, setDummyIdentifier] = useState('');
  const [dummyPassword, setDummyPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [localError, setLocalError] = useState('');
  // Token reset dari tautan ?token=&email= (dikosongkan setelah dipakai).
  const [resetToken, setResetToken] = useState('');
  const [cancellingId, setCancellingId] = useState<string | null>(null);
  const [verifBusy, setVerifBusy] = useState(false);
  const [showSignedInAdminGate, setShowSignedInAdminGate] = useState(false);

  // Sync initialTab when opening & reset sensitive inputs when closing
  useEffect(() => {
    if (open) {
      const safeTab: InternalMode =
        initialTab === 'admin-test' && !sandboxAvailable ? 'login' : initialTab;
      setMode(safeTab);
      setShowSignedInAdminGate(safeTab === 'admin-test');
      if (safeTab === 'reset-confirm') {
        setResetToken(resetTokenFromLink);
        setEmail(emailFromLink);
      }
    } else {
      setPassword('');
      setConfirmPassword('');
      setDummyPassword('');
      setShowPassword(false);
      setLocalError('');
      setResetToken('');
      setShowSignedInAdminGate(false);
      onClearAuthFeedback();
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open, initialTab]);

  // Escape key & body scroll lock while open
  useEffect(() => {
    if (!open) return;
    const prevOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose();
    };
    window.addEventListener('keydown', onKeyDown);
    return () => {
      document.body.style.overflow = prevOverflow;
      window.removeEventListener('keydown', onKeyDown);
    };
  }, [open, onClose]);

  if (!open) return null;

  const switchMode = (nextMode: InternalMode) => {
    setMode(nextMode);
    setLocalError('');
    setPassword('');
    setConfirmPassword('');
    setDummyPassword('');
    setShowPassword(false);
    onClearAuthFeedback();
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setLocalError('');
    onClearAuthFeedback();

    if (mode === 'admin-test') {
      if (!sandboxAvailable) {
        setLocalError(SANDBOX_DISABLED_MESSAGE);
        return;
      }
      await onDummyAdminLogin(dummyIdentifier, dummyPassword);
      return;
    }

    const validationError = validateAuthForm(mode, {
      displayName,
      email,
      password,
      confirmPassword,
    });
    if (validationError) {
      setLocalError(validationError);
      return;
    }

    if (mode === 'login') {
      await onEmailLogin(email.trim(), password);
    } else if (mode === 'register') {
      await onEmailRegister(displayName.trim(), email.trim(), password);
    } else if (mode === 'reset-confirm') {
      if (!resetToken) {
        setLocalError(
          'Tautan reset tidak lengkap. Minta tautan baru melalui "Lupa kata sandi?".'
        );
        return;
      }
      const done = await onConfirmPasswordReset({
        token: resetToken,
        email: email.trim(),
        password,
      });
      if (done) {
        setResetToken('');
        setMode('login');
        setPassword('');
        setConfirmPassword('');
      }
    } else {
      const sent = await onPasswordReset(email.trim());
      if (sent) {
        setMode('login');
      }
    }
  };

  const handleSignedInDummySubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setLocalError('');
    onClearAuthFeedback();
    if (!sandboxAvailable) {
      setLocalError(SANDBOX_DISABLED_MESSAGE);
      return;
    }
    await onDummyAdminLogin(dummyIdentifier, dummyPassword);
  };

  const handleCancel = async (regCode: string) => {
    setCancellingId(regCode);
    try {
      await onCancelRegistration(regCode);
    } finally {
      setCancellingId(null);
    }
  };

  const activeError = localError || authError;

  return (
    <div
      className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-[#0A1628]/55 dark:bg-[#050C18]/70 backdrop-blur-md"
      role="dialog"
      aria-modal="true"
      aria-labelledby="authModalTitle"
      onClick={(e) => {
        if (e.target === e.currentTarget) onClose();
      }}
    >
      <div className="w-full max-w-[520px] max-h-[90vh] flex flex-col overflow-hidden bg-[#FDFBF7]/92 dark:bg-[#11223D]/90 backdrop-blur-xl backdrop-saturate-150 border border-white/60 dark:border-[#2C4770]/75 ring-1 ring-[#0E1F38]/8 dark:ring-white/10 rounded-2xl shadow-[0_24px_64px_rgba(10,22,40,0.28)] dark:shadow-[0_24px_64px_rgba(0,0,0,0.55)]">
        <div className="shrink-0 px-6 py-4 border-b border-[#DFD5C3]/80 dark:border-[#243D66]/80 flex items-start justify-between gap-4">
          <div>
            <h2 id="authModalTitle" className="text-lg font-bold text-[#0E1F38] dark:text-[#F4EFE6]">
              {user
                ? 'Portal Akun & Pendaftaran'
                : mode === 'register'
                  ? 'Daftar Akun Peserta'
                  : mode === 'admin-test'
                    ? 'Masuk Panel Admin (Uji Coba)'
                    : mode === 'reset-confirm'
                      ? 'Atur Kata Sandi Baru'
                      : mode === 'reset'
                        ? 'Reset Kata Sandi'
                        : 'Masuk Portal Dharma Masagi'}
            </h2>
            <p className="text-xs text-[#637083] dark:text-[#8FA0B8]">
              {user
                ? 'Kelola riwayat pendaftaran pelatihan dan akses admisi TUK-2121-067.'
                : mode === 'reset-confirm'
                  ? 'Tautan reset terverifikasi. Buat kata sandi baru untuk akun Anda.'
                  : mode === 'admin-test'
                    ? 'Masukkan akun dan kata sandi dummy untuk menguji fitur Panel Admin lokal.'
                  : 'Gunakan email dan kata sandi untuk mengakses riwayat peserta atau Panel Admin.'}
            </p>
          </div>
          <button
            type="button"
            onClick={onClose}
            aria-label="Tutup dialog akun"
            className="w-9 h-9 rounded-lg border border-[#DFD5C3] dark:border-[#2C4770] flex items-center justify-center text-[#637083] dark:text-[#8FA0B8] hover:text-[#0E1F38] dark:hover:text-[#F4EFE6] cursor-pointer shrink-0"
          >
            <X className="w-4 h-4" />
          </button>
        </div>

        <div className="p-6 space-y-5 overflow-y-auto flex-1">
          {!user ? (
            <>
              {/* 3-Tab Mode Switcher: Masuk | Daftar Akun | Uji Admin */}
              {mode !== 'reset' && (
                <div
                  role="tablist"
                  aria-label="Pilih mode autentikasi"
                  className={`grid ${sandboxAvailable ? 'grid-cols-3' : 'grid-cols-2'} p-1 rounded-xl bg-[#EAE2D3] dark:bg-[#0A1628] border border-[#DFD5C3] dark:border-[#1F365B]`}
                >
                  <button
                    type="button"
                    role="tab"
                    aria-selected={mode === 'login'}
                    data-testid="auth-tab-login"
                    onClick={() => switchMode('login')}
                    className={`h-9 rounded-lg text-xs font-semibold transition-colors cursor-pointer ${
                      mode === 'login'
                        ? 'bg-[#FDFBF7] dark:bg-[#172C4D] text-[#0E1F38] dark:text-[#F4EFE6] shadow-sm'
                        : 'text-[#637083] dark:text-[#8FA0B8] hover:text-[#0E1F38] dark:hover:text-[#F4EFE6]'
                    }`}
                  >
                    Masuk
                  </button>
                  <button
                    type="button"
                    role="tab"
                    aria-selected={mode === 'register'}
                    data-testid="auth-tab-register"
                    onClick={() => switchMode('register')}
                    className={`h-9 rounded-lg text-xs font-semibold transition-colors cursor-pointer ${
                      mode === 'register'
                        ? 'bg-[#FDFBF7] dark:bg-[#172C4D] text-[#0E1F38] dark:text-[#F4EFE6] shadow-sm'
                        : 'text-[#637083] dark:text-[#8FA0B8] hover:text-[#0E1F38] dark:hover:text-[#F4EFE6]'
                    }`}
                  >
                    Daftar Akun
                  </button>
                  {sandboxAvailable && (
                  <button
                    type="button"
                    role="tab"
                    aria-selected={mode === 'admin-test'}
                    data-testid="auth-tab-admin-test"
                    onClick={() => switchMode('admin-test')}
                    className={`h-9 rounded-lg text-xs font-semibold transition-colors cursor-pointer ${
                      mode === 'admin-test'
                        ? 'bg-[#FDFBF7] dark:bg-[#172C4D] text-[#0E1F38] dark:text-[#F4EFE6] shadow-sm'
                        : 'text-[#637083] dark:text-[#8FA0B8] hover:text-[#0E1F38] dark:hover:text-[#F4EFE6]'
                    }`}
                  >
                    Uji Admin
                  </button>
                  )}
                </div>
              )}

              {activeError && (
                <div
                  role="alert"
                  data-testid="auth-error-banner"
                  className="p-3.5 rounded-lg bg-red-50 dark:bg-red-950/40 border border-red-200 dark:border-red-800 text-xs text-red-700 dark:text-red-300 leading-relaxed"
                >
                  {activeError}
                </div>
              )}

              {authNotice && (
                <div
                  role="status"
                  className="p-3.5 rounded-lg bg-emerald-50 dark:bg-emerald-950/40 border border-emerald-200 dark:border-emerald-800 text-xs text-emerald-800 dark:text-emerald-300 leading-relaxed"
                >
                  {authNotice}
                </div>
              )}

              {mode === 'admin-test' ? (
                <form onSubmit={(e) => void handleSubmit(e)} noValidate className="space-y-4">
                  <div className="p-3.5 rounded-xl bg-[#EAE2D3]/70 dark:bg-[#0C1A30] border border-[#DFD5C3] dark:border-[#1F365B] space-y-1.5 text-xs">
                    <div className="flex items-center gap-1.5 font-semibold text-[#0E1F38] dark:text-[#F4EFE6]">
                      <Lock className="w-3.5 h-3.5 text-[#B84310] dark:text-[#F5935A]" />
                      <span>Kredensial Akun Dummy (Mode Sandbox Lokal)</span>
                    </div>
                    <p className="text-[#3E4F69] dark:text-[#C7BFAF] leading-relaxed">
                      Panel Admin uji memerlukan login akun dummy berikut (tidak mengubah data produksi):
                    </p>
                    <div className="pt-1 flex flex-wrap gap-x-4 gap-y-1 font-mono text-[11.5px] text-[#0E1F38] dark:text-[#EDE4D3]">
                      <span>
                        Akun: <strong>{DUMMY_ADMIN_CREDENTIALS.email}</strong>
                      </span>
                      <span>
                        Sandi: <strong>{DUMMY_ADMIN_CREDENTIALS.password}</strong>
                      </span>
                    </div>
                  </div>

                  <div>
                    <label
                      htmlFor="dummyAdminEmail"
                      className="block text-xs font-semibold text-[#0E1F38] dark:text-[#EDE4D3] mb-1.5"
                    >
                      Email / Username Admin Uji
                    </label>
                    <div className="relative">
                      <Mail className="w-4 h-4 text-[#637083] dark:text-[#8FA0B8] absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                      <input
                        id="dummyAdminEmail"
                        type="text"
                        autoComplete="username"
                        value={dummyIdentifier}
                        onChange={(e) => setDummyIdentifier(e.target.value)}
                        data-testid="dummy-admin-email"
                        placeholder="admin@dharmasagi.test"
                        className="w-full h-11 pl-10 pr-3.5 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-sm text-[#0E1F38] dark:text-[#F4EFE6] placeholder:text-[#637083] dark:placeholder:text-[#8FA0B8] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                      />
                    </div>
                  </div>

                  <div>
                    <label
                      htmlFor="dummyAdminPassword"
                      className="block text-xs font-semibold text-[#0E1F38] dark:text-[#EDE4D3] mb-1.5"
                    >
                      Kata Sandi Admin Uji
                    </label>
                    <div className="relative">
                      <KeyRound className="w-4 h-4 text-[#637083] dark:text-[#8FA0B8] absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                      <input
                        id="dummyAdminPassword"
                        type={showPassword ? 'text' : 'password'}
                        autoComplete="current-password"
                        value={dummyPassword}
                        onChange={(e) => setDummyPassword(e.target.value)}
                        data-testid="dummy-admin-password"
                        placeholder="Masukkan kata sandi admin uji"
                        className="w-full h-11 pl-10 pr-10 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-sm text-[#0E1F38] dark:text-[#F4EFE6] placeholder:text-[#637083] dark:placeholder:text-[#8FA0B8] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                      />
                      <button
                        type="button"
                        onClick={() => setShowPassword((v) => !v)}
                        aria-label={showPassword ? 'Sembunyikan kata sandi' : 'Lihat kata sandi'}
                        className="absolute right-2.5 top-1/2 -translate-y-1/2 w-8 h-8 flex items-center justify-center text-[#637083] dark:text-[#8FA0B8] hover:text-[#0E1F38] dark:hover:text-[#F4EFE6] cursor-pointer"
                      >
                        {showPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                      </button>
                    </div>
                  </div>

                  <button
                    type="submit"
                    data-testid="dummy-admin-submit"
                    className="w-full h-11 px-4 rounded-xl bg-[#E05A1E] dark:bg-[#F27435] text-white dark:text-[#0A1628] text-sm font-semibold flex items-center justify-center gap-2 hover:bg-[#C94B14] dark:hover:bg-[#FF8A4F] transition-colors cursor-pointer"
                  >
                    <ShieldCheck className="w-4 h-4" />
                    <span>Masuk Panel Admin Uji</span>
                  </button>
                </form>
              ) : (
                <form onSubmit={(e) => void handleSubmit(e)} noValidate className="space-y-3.5">
                  {mode === 'register' && (
                    <div>
                      <label
                        htmlFor="authFullName"
                        className="block text-xs font-semibold text-[#0E1F38] dark:text-[#EDE4D3] mb-1.5"
                      >
                        Nama Lengkap
                      </label>
                      <input
                        id="authFullName"
                        type="text"
                        autoComplete="name"
                        value={displayName}
                        onChange={(e) => setDisplayName(e.target.value)}
                        data-testid="auth-name-input"
                        placeholder="Nama sesuai KTP / peserta"
                        className="w-full h-11 px-3.5 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-sm text-[#0E1F38] dark:text-[#F4EFE6] placeholder:text-[#637083] dark:placeholder:text-[#8FA0B8] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                      />
                    </div>
                  )}

                  <div>
                    <label
                      htmlFor="authEmail"
                      className="block text-xs font-semibold text-[#0E1F38] dark:text-[#EDE4D3] mb-1.5"
                    >
                      Alamat Email
                    </label>
                    <div className="relative">
                      <Mail className="w-4 h-4 text-[#637083] dark:text-[#8FA0B8] absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                      <input
                        id="authEmail"
                        type="email"
                        autoComplete="email"
                        value={email}
                        onChange={(e) => setEmail(e.target.value)}
                        readOnly={mode === 'reset-confirm'}
                        aria-readonly={mode === 'reset-confirm'}
                        data-testid="auth-email-input"
                        placeholder="nama@email.com"
                        className="w-full h-11 pl-10 pr-3.5 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-sm text-[#0E1F38] dark:text-[#F4EFE6] placeholder:text-[#637083] dark:placeholder:text-[#8FA0B8] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                      />
                    </div>
                  </div>

                  {mode !== 'reset' && (
                    <div>
                      <div className="flex items-center justify-between mb-1.5">
                        <label
                          htmlFor="authPassword"
                          className="block text-xs font-semibold text-[#0E1F38] dark:text-[#EDE4D3]"
                        >
                          Kata Sandi
                        </label>
                        {mode === 'login' && (
                          <button
                            type="button"
                            onClick={() => switchMode('reset')}
                            data-testid="auth-forgot-btn"
                            className="text-[11.5px] font-medium text-[#B84310] dark:text-[#F5935A] hover:underline cursor-pointer"
                          >
                            Lupa kata sandi?
                          </button>
                        )}
                      </div>
                      <div className="relative">
                        <KeyRound className="w-4 h-4 text-[#637083] dark:text-[#8FA0B8] absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                        <input
                          id="authPassword"
                          type={showPassword ? 'text' : 'password'}
                          autoComplete={mode === 'login' ? 'current-password' : 'new-password'}
                          value={password}
                          onChange={(e) => setPassword(e.target.value)}
                          data-testid="auth-password-input"
                          placeholder={
                            mode === 'register'
                              ? 'Minimal 8 karakter'
                              : 'Masukkan kata sandi akun'
                          }
                          className="w-full h-11 pl-10 pr-10 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-sm text-[#0E1F38] dark:text-[#F4EFE6] placeholder:text-[#637083] dark:placeholder:text-[#8FA0B8] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                        />
                        <button
                          type="button"
                          onClick={() => setShowPassword((v) => !v)}
                          aria-label={showPassword ? 'Sembunyikan kata sandi' : 'Lihat kata sandi'}
                          className="absolute right-2.5 top-1/2 -translate-y-1/2 w-8 h-8 flex items-center justify-center text-[#637083] dark:text-[#8FA0B8] hover:text-[#0E1F38] dark:hover:text-[#F4EFE6] cursor-pointer"
                        >
                          {showPassword ? (
                            <EyeOff className="w-4 h-4" />
                          ) : (
                            <Eye className="w-4 h-4" />
                          )}
                        </button>
                      </div>
                    </div>
                  )}

                  {(mode === 'register' || mode === 'reset-confirm') && (
                    <div>
                      <label
                        htmlFor="authConfirmPassword"
                        className="block text-xs font-semibold text-[#0E1F38] dark:text-[#EDE4D3] mb-1.5"
                      >
                        Konfirmasi Kata Sandi
                      </label>
                      <input
                        id="authConfirmPassword"
                        type={showPassword ? 'text' : 'password'}
                        autoComplete="new-password"
                        value={confirmPassword}
                        onChange={(e) => setConfirmPassword(e.target.value)}
                        data-testid="auth-confirm-password-input"
                        placeholder="Ulangi kata sandi"
                        className="w-full h-11 px-3.5 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-sm text-[#0E1F38] dark:text-[#F4EFE6] placeholder:text-[#637083] dark:placeholder:text-[#8FA0B8] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                      />
                    </div>
                  )}

                  <button
                    type="submit"
                    disabled={authLoading}
                    data-testid="auth-submit-btn"
                    className="w-full h-11 px-4 rounded-xl bg-[#E05A1E] dark:bg-[#F27435] text-white dark:text-[#0A1628] text-sm font-semibold flex items-center justify-center gap-2 hover:bg-[#C94B14] dark:hover:bg-[#FF8A4F] disabled:opacity-60 transition-colors cursor-pointer"
                  >
                    {mode === 'register' && <UserPlus className="w-4 h-4" />}
                    <span>
                      {authLoading
                        ? 'Memproses...'
                        : mode === 'register'
                          ? 'Buat Akun Sekarang'
                          : mode === 'reset-confirm'
                            ? 'Simpan Kata Sandi Baru'
                            : mode === 'reset'
                              ? 'Kirim Tautan Reset Sandi'
                              : 'Masuk dengan Email'}
                    </span>
                  </button>

                  {(mode === 'reset' || mode === 'reset-confirm') && (
                    <button
                      type="button"
                      onClick={() => switchMode('login')}
                      className="w-full h-9 text-xs font-medium text-[#637083] dark:text-[#8FA0B8] hover:text-[#0E1F38] dark:hover:text-[#F4EFE6] cursor-pointer"
                    >
                      Kembali ke formulir Masuk
                    </button>
                  )}

                  {mode !== 'reset' && mode !== 'reset-confirm' && sandboxAvailable && (
                    <p className="pt-1 text-[11.5px] text-center text-[#637083] dark:text-[#8FA0B8]">
                      Ingin mencoba Panel Admin secara lokal?{' '}
                      <button
                        type="button"
                        onClick={() => switchMode('admin-test')}
                        className="font-semibold text-[#B84310] dark:text-[#F5935A] hover:underline cursor-pointer"
                      >
                        Buka tab Uji Admin
                      </button>
                    </p>
                  )}
                </form>
              )}
            </>
          ) : (
            <>
              {/* Signed-in profile block */}
              <div className="p-4 rounded-xl bg-[#EAE2D3]/65 dark:bg-[#0C1A30] border border-[#DFD5C3] dark:border-[#1F365B] flex items-center justify-between gap-3">
                <div className="min-w-0">
                  <div className="font-semibold text-sm text-[#0E1F38] dark:text-[#F4EFE6] truncate">
                    {user.displayName || user.email}
                  </div>
                  <div className="text-xs text-[#637083] dark:text-[#8FA0B8] truncate">
                    {user.email}
                  </div>
                  <div className="mt-1 font-mono text-[10.5px] uppercase tracking-wider font-semibold text-[#B84310] dark:text-[#F5935A]">
                    {isAdmin
                      ? 'Administrator TUK-2121-067'
                      : user.emailVerified
                        ? 'Akun Peserta Terverifikasi'
                        : 'Menunggu Verifikasi Email'}
                  </div>
                </div>
                <button
                  type="button"
                  onClick={() => void onLogout()}
                  className="inline-flex items-center gap-1.5 h-9 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] text-xs font-medium text-[#3E4F69] dark:text-[#C7BFAF] hover:text-red-600 dark:hover:text-red-400 cursor-pointer shrink-0"
                >
                  <LogOut className="w-3.5 h-3.5" />
                  <span>Keluar</span>
                </button>
              </div>

              {!user.emailVerified && (
                <div className="p-4 rounded-xl bg-[#FBF0E6] dark:bg-[#F27435]/12 border border-[#ECC3A8] dark:border-[#F27435]/35 space-y-2.5 text-xs">
                  <div className="flex items-start gap-2 text-[#9A3412] dark:text-[#F5935A] font-semibold">
                    <ShieldAlert className="w-4 h-4 shrink-0 mt-0.5" />
                    <span>Verifikasi email Anda untuk mengaktifkan penuh akun dan hak akses.</span>
                  </div>
                  <p className="text-[#7C2D12] dark:text-[#EDE4D3]/85 leading-relaxed">
                    Kami telah mengirimkan tautan konfirmasi ke <strong>{user.email}</strong>. Setelah mengklik tautan tersebut, tekan tombol muat ulang status di bawah.
                  </p>
                  <div className="flex flex-wrap gap-2 pt-1">
                    <button
                      type="button"
                      disabled={verifBusy}
                      onClick={() => {
                        setVerifBusy(true);
                        void onRefreshVerification().finally(() => setVerifBusy(false));
                      }}
                      className="inline-flex items-center gap-1.5 h-8 px-3 rounded-lg bg-[#E05A1E] dark:bg-[#F27435] text-white dark:text-[#0A1628] font-semibold hover:opacity-90 disabled:opacity-60 cursor-pointer"
                    >
                      <RefreshCw className="w-3.5 h-3.5" />
                      Saya Sudah Verifikasi
                    </button>
                    <button
                      type="button"
                      disabled={verifBusy}
                      onClick={() => {
                        setVerifBusy(true);
                        void onResendVerification().finally(() => setVerifBusy(false));
                      }}
                      className="inline-flex items-center gap-1.5 h-8 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] text-[#0E1F38] dark:text-[#EDE4D3] font-medium cursor-pointer"
                    >
                      Kirim Ulang Tautan
                    </button>
                  </div>
                </div>
              )}

              {authNotice && (
                <div className="p-3 rounded-lg bg-emerald-50 dark:bg-emerald-950/40 border border-emerald-200 dark:border-emerald-800 text-xs text-emerald-800 dark:text-emerald-300">
                  {authNotice}
                </div>
              )}

              {activeError && (
                <div
                  role="alert"
                  className="p-3 rounded-lg bg-red-50 dark:bg-red-950/40 border border-red-200 dark:border-red-800 text-xs text-red-700 dark:text-red-300"
                >
                  {activeError}
                </div>
              )}

              {(isAdmin || canUseSandbox) && (
                <button
                  type="button"
                  onClick={() => {
                    onEnterAdmin();
                    onClose();
                  }}
                  className="w-full h-11 px-4 rounded-xl bg-[#0E1F38] dark:bg-[#EDE4D3] text-[#FDFBF7] dark:text-[#0A1628] text-sm font-semibold flex items-center justify-center gap-2 hover:bg-[#183157] dark:hover:bg-[#F7F1E6] cursor-pointer"
                >
                  <ShieldCheck className="w-4 h-4" />
                  <span>Buka Panel Admin TUK</span>
                </button>
              )}

              {!isAdmin && !isSandboxAdmin && sandboxAvailable && (
                <div className="rounded-xl border border-[#DFD5C3] dark:border-[#1F365B] p-3.5 space-y-3">
                  <button
                    type="button"
                    onClick={() => setShowSignedInAdminGate((v) => !v)}
                    className="w-full flex items-center justify-between text-xs font-semibold text-[#0E1F38] dark:text-[#EDE4D3] cursor-pointer"
                  >
                    <span className="inline-flex items-center gap-2">
                      <Lock className="w-3.5 h-3.5 text-[#B84310] dark:text-[#F5935A]" />
                      Masuk Mode Uji Admin (Butuh Akun Dummy)
                    </span>
                    <span className="text-[#637083] dark:text-[#8FA0B8]">
                      {showSignedInAdminGate ? 'Tutup' : 'Buka'}
                    </span>
                  </button>
                  {showSignedInAdminGate && (
                    <form onSubmit={(e) => void handleSignedInDummySubmit(e)} className="space-y-2.5 pt-1">
                      <p className="text-[11px] font-mono text-[#637083] dark:text-[#8FA0B8]">
                        Dummy: {DUMMY_ADMIN_CREDENTIALS.email} / {DUMMY_ADMIN_CREDENTIALS.password}
                      </p>
                      <input
                        type="text"
                        value={dummyIdentifier}
                        onChange={(e) => setDummyIdentifier(e.target.value)}
                        placeholder="Email admin uji"
                        className="w-full h-9 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-xs text-[#0E1F38] dark:text-[#F4EFE6]"
                      />
                      <input
                        type="password"
                        value={dummyPassword}
                        onChange={(e) => setDummyPassword(e.target.value)}
                        placeholder="Kata sandi admin uji"
                        className="w-full h-9 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-xs text-[#0E1F38] dark:text-[#F4EFE6]"
                      />
                      <button
                        type="submit"
                        className="w-full h-9 rounded-lg bg-[#0E1F38] dark:bg-[#EDE4D3] text-[#FDFBF7] dark:text-[#0A1628] text-xs font-semibold cursor-pointer"
                      >
                        Masuk Panel Admin Uji
                      </button>
                    </form>
                  )}
                </div>
              )}

              {/* My Registrations */}
              <div>
                <h3 className="font-mono text-[11px] uppercase tracking-wider font-semibold text-[#637083] dark:text-[#8FA0B8] mb-2.5">
                  Riwayat Pendaftaran Saya ({myRegistrations.length})
                </h3>
                {myRegistrations.length === 0 ? (
                  <div className="p-5 rounded-xl border border-dashed border-[#C9BDA7] dark:border-[#2C4770] text-center text-xs text-[#637083] dark:text-[#8FA0B8]">
                    Belum ada pendaftaran yang tertaut dengan akun ini. Pilih skema pada katalog untuk mendaftar.
                  </div>
                ) : (
                  <div className="space-y-2.5">
                    {myRegistrations.map((reg) => {
                      const statusInfo = STATUS_META[reg.status];
                      return (
                        <div
                          key={reg.regCode}
                          className="p-3.5 rounded-xl border border-[#DFD5C3] dark:border-[#1F365B] bg-white dark:bg-[#0C1A30] space-y-1.5"
                        >
                          <div className="flex items-center justify-between gap-2">
                            <code className="font-mono text-xs font-semibold text-[#0E1F38] dark:text-[#F5935A]">
                              {reg.regCode}
                            </code>
                            <span
                              className={`inline-flex items-center gap-1 text-[11px] font-semibold ${statusInfo.className}`}
                            >
                              {reg.status === 'paid' && <CheckCircle2 className="w-3.5 h-3.5" />}
                              {reg.status === 'pending' && <Clock className="w-3.5 h-3.5" />}
                              {reg.status === 'cancelled' && <XCircle className="w-3.5 h-3.5" />}
                              {statusInfo.label}
                            </span>
                          </div>
                          <div className="text-sm font-semibold text-[#0E1F38] dark:text-[#F4EFE6]">
                            {reg.programTitle}
                          </div>
                          <div className="flex items-center justify-between text-xs text-[#637083] dark:text-[#8FA0B8]">
                            <span>
                              {reg.batchLabel} &middot; {reg.batchPlace}
                            </span>
                            <span className="font-semibold text-[#0E1F38] dark:text-[#F4EFE6] tabular-nums">
                              {formatRupiah(reg.totalPrice)}
                            </span>
                          </div>
                          {reg.adminNote && (
                            <p className="text-xs text-[#3E4F69] dark:text-[#C7BFAF] pt-1 border-t border-[#DFD5C3] dark:border-[#1F365B]">
                              Catatan admisi: {reg.adminNote}
                            </p>
                          )}
                          {reg.status === 'pending' && (
                            <div className="pt-1.5">
                              <button
                                type="button"
                                disabled={cancellingId === reg.regCode}
                                onClick={() => void handleCancel(reg.regCode)}
                                className="text-xs font-medium text-red-600 dark:text-red-400 hover:underline cursor-pointer"
                              >
                                {cancellingId === reg.regCode
                                  ? 'Membatalkan...'
                                  : 'Batalkan pendaftaran'}
                              </button>
                            </div>
                          )}
                        </div>
                      );
                    })}
                  </div>
                )}
              </div>
            </>
          )}
        </div>
      </div>
    </div>
  );
};
