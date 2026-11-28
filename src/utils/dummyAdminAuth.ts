/**
 * Dummy administrator test authentication helper for exploring the local Sandbox Admin Panel.
 * Credentials are intentionally dummy-only for testing/evaluation and never grant production API privileges.
 */

export const DUMMY_ADMIN_CREDENTIALS = {
  email: 'admin@dharmasagi.test',
  username: 'admin-tuk',
  password: 'dharma2026',
  displayName: 'Admin Uji TUK-2121-067',
} as const;

export const DUMMY_ADMIN_SESSION_KEY = 'dmi_dummy_admin_session_v1';

export interface DummyAdminAuthResult {
  ok: boolean;
  error?: string;
}

export function isDummyAdminIdentifier(identifier: string): boolean {
  const normalized = identifier.trim().toLowerCase();
  return (
    normalized === DUMMY_ADMIN_CREDENTIALS.email.toLowerCase() ||
    normalized === DUMMY_ADMIN_CREDENTIALS.username.toLowerCase()
  );
}

export function verifyDummyAdminCredentials(
  identifier: string,
  password: string
): DummyAdminAuthResult {
  const cleanId = identifier.trim().toLowerCase();
  if (!cleanId) {
    return { ok: false, error: 'Masukkan email atau username akun admin uji.' };
  }
  if (!password) {
    return { ok: false, error: 'Masukkan kata sandi akun admin uji.' };
  }
  if (!isDummyAdminIdentifier(cleanId)) {
    return {
      ok: false,
      error: 'Akun admin uji tidak dikenali. Periksa kembali email atau username Anda.',
    };
  }
  if (password !== DUMMY_ADMIN_CREDENTIALS.password) {
    return {
      ok: false,
      error: 'Kata sandi admin uji salah. Silakan periksa kembali kata sandi Anda.',
    };
  }
  return { ok: true };
}

export function readDummyAdminSession(): boolean {
  try {
    if (typeof window === 'undefined' || !window.sessionStorage) return false;
    return window.sessionStorage.getItem(DUMMY_ADMIN_SESSION_KEY) === '1';
  } catch {
    return false;
  }
}

export function writeDummyAdminSession(active: boolean): void {
  try {
    if (typeof window === 'undefined' || !window.sessionStorage) return;
    if (active) {
      window.sessionStorage.setItem(DUMMY_ADMIN_SESSION_KEY, '1');
    } else {
      window.sessionStorage.removeItem(DUMMY_ADMIN_SESSION_KEY);
    }
  } catch {
    // Ignore storage restriction errors
  }
}

export function clearDummyAdminSession(): void {
  writeDummyAdminSession(false);
}

/**
 * Formats a local date as YYYY-MM-DD (avoiding UTC off-by-one-day drift in WIB/UTC+7).
 */
export function formatLocalIsoDate(date: Date = new Date()): string {
  const y = date.getFullYear();
  const m = String(date.getMonth() + 1).padStart(2, '0');
  const d = String(date.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}
