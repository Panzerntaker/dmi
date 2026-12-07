import type {
  AdminRecord,
  AffiliationType,
  AuthUser,
  Certificate,
  CertificateStatus,
  Inquiry,
  InquiryStatus,
  Program,
  Registration,
  RegistrationStatus,
} from '../types/domain';
import { addYearsIso, formatIndonesianDate, generateRegistrationId, sha256 } from '../utils/crypto';

const AUTH_TOKEN_KEY = 'dmi_api_token_v1';
const LOCAL_USER_KEY = 'dmi_local_auth_user_v1';
const LOCAL_USERS_DB_KEY = 'dmi_local_users_db_v1';
const LOCAL_REGS_KEY = 'dmi_local_registrations_v1';
const LOCAL_CERTS_KEY = 'dmi_local_certificates_v1';
const LOCAL_INQUIRIES_KEY = 'dmi_local_inquiries_v1';
const LOCAL_PROGRAMS_KEY = 'dmi_local_programs_v1';

interface LocalUserRecord {
  uid: string;
  email: string;
  displayName: string;
  passwordHash: string;
  role: 'member' | 'admin';
  emailVerified: boolean;
}

export function getApiBaseUrl(): string {
  try {
    const metaEnv = (import.meta as unknown as { env?: Record<string, string | undefined> }).env;
    return (metaEnv?.VITE_API_BASE_URL || '').trim().replace(/\/+$/, '');
  } catch {
    return '';
  }
}

export function isApiConfigured(baseUrl: string = getApiBaseUrl()): boolean {
  return baseUrl.length > 0;
}

export function buildApiUrl(baseUrl: string, path: string): string {
  const cleanBase = baseUrl.trim().replace(/\/+$/, '');
  const cleanPath = path.startsWith('/') ? path : `/${path}`;
  return `${cleanBase}${cleanPath}`;
}

export function parseApiError(payload: unknown, fallback = 'Permintaan ke server gagal.'): string {
  if (!payload || typeof payload !== 'object') return fallback;
  const obj = payload as Record<string, unknown>;
  if (obj.errors && typeof obj.errors === 'object') {
    const firstField = Object.values(obj.errors as Record<string, unknown>)[0];
    if (Array.isArray(firstField) && typeof firstField[0] === 'string' && firstField[0].trim()) {
      return firstField[0].trim();
    }
  }
  if (typeof obj.message === 'string' && obj.message.trim()) {
    return obj.message.trim();
  }
  if (typeof obj.error === 'string' && obj.error.trim()) {
    return obj.error.trim();
  }
  return fallback;
}

function readStorageJson<T>(key: string, fallback: T): T {
  try {
    if (typeof window === 'undefined' || !window.localStorage) return fallback;
    const raw = window.localStorage.getItem(key);
    if (!raw) return fallback;
    return JSON.parse(raw) as T;
  } catch {
    return fallback;
  }
}

function writeStorageJson<T>(key: string, value: T): void {
  try {
    if (typeof window === 'undefined' || !window.localStorage) return;
    window.localStorage.setItem(key, JSON.stringify(value));
  } catch {
    // Ignore storage quota / privacy mode errors
  }
}

export function getStoredAuthToken(): string {
  try {
    if (typeof window === 'undefined' || !window.localStorage) return '';
    return window.localStorage.getItem(AUTH_TOKEN_KEY) || '';
  } catch {
    return '';
  }
}

export function setStoredAuthToken(token: string | null): void {
  try {
    if (typeof window === 'undefined' || !window.localStorage) return;
    if (token) {
      window.localStorage.setItem(AUTH_TOKEN_KEY, token);
    } else {
      window.localStorage.removeItem(AUTH_TOKEN_KEY);
    }
  } catch {
    // Ignore storage errors
  }
}

async function apiRequest<T>(
  path: string,
  options: {
    method?: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';
    body?: unknown;
    auth?: boolean;
  } = {}
): Promise<T> {
  const baseUrl = getApiBaseUrl();
  const headers: Record<string, string> = {
    Accept: 'application/json',
  };
  if (options.body !== undefined) {
    headers['Content-Type'] = 'application/json';
  }
  if (options.auth !== false) {
    const token = getStoredAuthToken();
    if (token) {
      headers.Authorization = `Bearer ${token}`;
    }
  }

  const res = await fetch(buildApiUrl(baseUrl, path), {
    method: options.method || 'GET',
    headers,
    credentials: 'include',
    body: options.body !== undefined ? JSON.stringify(options.body) : undefined,
  });

  if (res.status === 204) {
    return undefined as T;
  }

  let data: unknown = null;
  try {
    data = await res.json();
  } catch {
    data = null;
  }

  if (!res.ok) {
    throw new Error(parseApiError(data, `HTTP ${res.status}`));
  }

  // Unwrap Laravel API Resource { data: ... } transparently when present
  if (data && typeof data === 'object' && 'data' in (data as Record<string, unknown>)) {
    const keys = Object.keys(data as Record<string, unknown>);
    if (keys.length === 1) {
      return (data as { data: T }).data;
    }
  }
  return data as T;
}

// ============================================================
// AUTHENTICATION (Laravel Sanctum / Bearer OR Local Preview)
// ============================================================

export async function fetchCurrentUser(): Promise<AuthUser | null> {
  if (isApiConfigured()) {
    const token = getStoredAuthToken();
    if (!token) return null;
    try {
      const res = await apiRequest<{ user?: AuthUser } | AuthUser>('/auth/me');
      if (res && typeof res === 'object' && 'user' in res && res.user) {
        return res.user;
      }
      if (res && typeof res === 'object' && 'email' in res) {
        return res as AuthUser;
      }
      return null;
    } catch {
      setStoredAuthToken(null);
      return null;
    }
  }
  return readStorageJson<AuthUser | null>(LOCAL_USER_KEY, null);
}

export async function loginWithEmail(email: string, password: string): Promise<AuthUser> {
  const cleanEmail = email.trim().toLowerCase();

  if (isApiConfigured()) {
    const res = await apiRequest<{ user: AuthUser; token?: string }>('/auth/login', {
      method: 'POST',
      body: { email: cleanEmail, password },
      auth: false,
    });
    if (res.token) setStoredAuthToken(res.token);
    return res.user;
  }

  // Local preview mode (when Laravel API URL is not yet configured)
  const users = readStorageJson<LocalUserRecord[]>(LOCAL_USERS_DB_KEY, []);
  const found = users.find((u) => u.email.toLowerCase() === cleanEmail);
  const hashed = sha256(`dmi_local_v1|${cleanEmail}|${password}`);
  if (!found || found.passwordHash !== hashed) {
    throw new Error('auth/invalid-credential');
  }
  const authUser: AuthUser = {
    uid: found.uid,
    email: found.email,
    displayName: found.displayName,
    role: found.role,
    emailVerified: found.emailVerified,
  };
  writeStorageJson(LOCAL_USER_KEY, authUser);
  return authUser;
}

export async function registerWithEmail(
  displayName: string,
  email: string,
  password: string
): Promise<AuthUser> {
  const cleanEmail = email.trim().toLowerCase();
  const cleanName = displayName.trim();

  if (isApiConfigured()) {
    // Server sengaja membalas pesan seragam tanpa token/user untuk email baru
    // maupun yang sudah terdaftar (anti-enumerasi). Karena itu klien harus
    // login sendiri setelah mendaftar.
    await apiRequest<{ message?: string }>('/auth/register', {
      method: 'POST',
      body: {
        name: cleanName,
        display_name: cleanName,
        email: cleanEmail,
        password,
        password_confirmation: password,
      },
      auth: false,
    });
    return loginWithEmail(cleanEmail, password);
  }

  const users = readStorageJson<LocalUserRecord[]>(LOCAL_USERS_DB_KEY, []);
  if (users.some((u) => u.email.toLowerCase() === cleanEmail)) {
    throw new Error('auth/email-already-in-use');
  }
  const record: LocalUserRecord = {
    uid: `usr_${Date.now().toString(36)}`,
    email: cleanEmail,
    displayName: cleanName,
    passwordHash: sha256(`dmi_local_v1|${cleanEmail}|${password}`),
    role: 'member',
    emailVerified: true,
  };
  writeStorageJson(LOCAL_USERS_DB_KEY, [record, ...users]);
  const authUser: AuthUser = {
    uid: record.uid,
    email: record.email,
    displayName: record.displayName,
    role: record.role,
    emailVerified: record.emailVerified,
  };
  writeStorageJson(LOCAL_USER_KEY, authUser);
  return authUser;
}

export async function requestPasswordReset(email: string): Promise<void> {
  if (isApiConfigured()) {
    await apiRequest('/auth/forgot-password', {
      method: 'POST',
      body: { email: email.trim().toLowerCase() },
      auth: false,
    });
  }
}

/**
 * Selesaikan reset kata sandi dari tautan `/reset-password?token=...&email=...`.
 * Server memverifikasi token, mengganti hash sandi, dan mencabut seluruh token API lama.
 */
export async function confirmPasswordReset(input: {
  token: string;
  email: string;
  password: string;
}): Promise<void> {
  if (!isApiConfigured()) {
    throw new Error(
      'Reset kata sandi memerlukan koneksi ke server. Hubungi admisi untuk pengaturan manual.'
    );
  }
  await apiRequest('/auth/reset-password', {
    method: 'POST',
    body: {
      token: input.token.trim(),
      email: input.email.trim().toLowerCase(),
      password: input.password,
      password_confirmation: input.password,
    },
    auth: false,
  });
}

/**
 * Membaca parameter `?token=&email=` dari URL reset kata sandi.
 */
export function readResetPasswordParams(): { token: string; email: string } | null {
  try {
    if (typeof window === 'undefined') return null;
    const params = new URLSearchParams(window.location.search);
    const token = (params.get('token') || '').trim();
    const email = (params.get('email') || '').trim();
    if (!token || !email) return null;
    return { token, email };
  } catch {
    return null;
  }
}

export async function resendEmailVerification(): Promise<void> {
  if (isApiConfigured()) {
    await apiRequest('/auth/resend-verification', { method: 'POST' });
  }
}

export async function logoutSession(): Promise<void> {
  if (isApiConfigured()) {
    try {
      await apiRequest('/auth/logout', { method: 'POST' });
    } catch {
      // Clear local token even if server session already expired
    }
    setStoredAuthToken(null);
    return;
  }
  try {
    window.localStorage.removeItem(LOCAL_USER_KEY);
  } catch {
    // Ignore storage errors
  }
}

// ============================================================
// PROGRAMS
// ============================================================

/**
 * Ambil katalog program.
 *
 * `includeInactive` hanya dihormati server bila request membawa token admin
 * (ProgramController::index memakai guard `sanctum`). Saat admin login, panel
 * admin butuh program non-aktif agar tidak "hilang" dari katalog kelola.
 */
export async function fetchPrograms(options: { includeInactive?: boolean } = {}): Promise<Program[]> {
  if (isApiConfigured()) {
    const path = options.includeInactive ? '/programs?includeInactive=1' : '/programs';
    return apiRequest<Program[]>(path, { auth: false });
  }
  return readStorageJson<Program[]>(LOCAL_PROGRAMS_KEY, []);
}

export async function saveProgramToApi(program: Program, isNew: boolean): Promise<Program> {
  if (isApiConfigured()) {
    return apiRequest<Program>(
      isNew ? '/programs' : `/programs/${encodeURIComponent(program.id)}`,
      {
        method: isNew ? 'POST' : 'PUT',
        body: program,
      }
    );
  }
  const current = readStorageJson<Program[]>(LOCAL_PROGRAMS_KEY, []);
  const next = isNew
    ? [program, ...current.filter((p) => p.id !== program.id)]
    : current.map((p) => (p.id === program.id ? program : p));
  writeStorageJson(LOCAL_PROGRAMS_KEY, next);
  return program;
}

export async function deleteProgramFromApi(programId: string): Promise<void> {
  if (isApiConfigured()) {
    await apiRequest(`/programs/${encodeURIComponent(programId)}`, { method: 'DELETE' });
    return;
  }
  const current = readStorageJson<Program[]>(LOCAL_PROGRAMS_KEY, []);
  writeStorageJson(
    LOCAL_PROGRAMS_KEY,
    current.filter((p) => p.id !== programId)
  );
}

// ============================================================
// REGISTRATIONS
// ============================================================

export async function fetchMyRegistrations(userId: string): Promise<Registration[]> {
  if (isApiConfigured()) {
    return apiRequest<Registration[]>('/registrations/me');
  }
  return readStorageJson<Registration[]>(LOCAL_REGS_KEY, []).filter((r) => r.userId === userId);
}

export async function fetchAllRegistrations(): Promise<Registration[]> {
  if (isApiConfigured()) {
    return apiRequest<Registration[]>('/registrations');
  }
  return readStorageJson<Registration[]>(LOCAL_REGS_KEY, []);
}

export async function createRegistration(input: {
  program: Program;
  batchIndex: number;
  name: string;
  email: string;
  phone: string;
  affiliation: AffiliationType;
  userId: string;
}): Promise<Registration> {
  const batch = input.program.batches[input.batchIndex] ||
    input.program.batches[0] || {
      label: 'Jadwal Menyusul',
      mode: 'Teori online + uji tatap muka',
      place: 'Lab TUK Bantargebang',
      seats: 10,
    };

  const nowIso = new Date().toISOString();
  const payload: Registration = {
    regCode: generateRegistrationId(input.program.regCode),
    userId: input.userId,
    programId: input.program.id,
    programTitle: input.program.title,
    scheme: input.program.scheme,
    batchLabel: batch.label,
    batchPlace: batch.place,
    name: input.name.trim(),
    email: input.email.trim(),
    phone: input.phone.trim(),
    affiliation: input.affiliation,
    totalPrice: input.program.price,
    status: 'pending',
    adminNote: '',
    createdAt: nowIso,
    updatedAt: nowIso,
  };

  if (isApiConfigured()) {
    return apiRequest<Registration>('/registrations', {
      method: 'POST',
      body: {
        ...payload,
        batchIndex: input.batchIndex,
        // Server mewajibkan consent (PDP). Centang sudah dipaksa di UI lewat
        // validateRegistrationInput, jadi di sini diteruskan sebagai fakta.
        consent: true,
      },
    });
  }

  const current = readStorageJson<Registration[]>(LOCAL_REGS_KEY, []);
  writeStorageJson(LOCAL_REGS_KEY, [payload, ...current]);
  return payload;
}

export async function updateRegistrationByAdmin(
  regCode: string,
  status: RegistrationStatus,
  adminNote: string
): Promise<void> {
  if (isApiConfigured()) {
    await apiRequest(`/registrations/${encodeURIComponent(regCode)}`, {
      method: 'PATCH',
      body: { status, adminNote },
    });
    return;
  }
  const current = readStorageJson<Registration[]>(LOCAL_REGS_KEY, []);
  writeStorageJson(
    LOCAL_REGS_KEY,
    current.map((r) =>
      r.regCode === regCode
        ? { ...r, status, adminNote, updatedAt: new Date().toISOString() }
        : r
    )
  );
}

export async function cancelOwnRegistration(regCode: string): Promise<void> {
  if (isApiConfigured()) {
    await apiRequest(`/registrations/${encodeURIComponent(regCode)}/cancel`, {
      method: 'PATCH',
    });
    return;
  }
  const current = readStorageJson<Registration[]>(LOCAL_REGS_KEY, []);
  writeStorageJson(
    LOCAL_REGS_KEY,
    current.map((r) =>
      r.regCode === regCode
        ? { ...r, status: 'cancelled', updatedAt: new Date().toISOString() }
        : r
    )
  );
}

// ============================================================
// CERTIFICATES
// ============================================================

export async function lookupCertificateById(certId: string): Promise<Certificate | null> {
  const clean = certId.trim().toUpperCase();
  if (isApiConfigured()) {
    try {
      return await apiRequest<Certificate>(`/certificates/${encodeURIComponent(clean)}`, {
        auth: false,
      });
    } catch {
      return null;
    }
  }
  const local = readStorageJson<Certificate[]>(LOCAL_CERTS_KEY, []);
  return local.find((c) => c.certId.toUpperCase() === clean) || null;
}

export async function fetchAllCertificates(): Promise<Certificate[]> {
  if (isApiConfigured()) {
    return apiRequest<Certificate[]>('/certificates');
  }
  return readStorageJson<Certificate[]>(LOCAL_CERTS_KEY, []);
}

export async function issueCertificate(input: {
  certId: string;
  holder: string;
  scheme: string;
  unitGroup: string;
  issued: string;
  assessor: string;
  regBnsp: string;
  issuedByUid: string;
}): Promise<Certificate> {
  const nowIso = new Date().toISOString();
  const cert: Certificate = {
    certId: input.certId.trim().toUpperCase(),
    holder: input.holder.trim(),
    scheme: input.scheme.trim(),
    unitGroup: input.unitGroup.trim(),
    issued: input.issued.trim(),
    issuedLabel: formatIndonesianDate(input.issued),
    validLabel: formatIndonesianDate(addYearsIso(input.issued, 3)),
    assessor: input.assessor.trim(),
    regBnsp: input.regBnsp.trim(),
    tuk: 'TUK-2121-067 - PT Dharma Masagi Indonesia',
    lsp: 'LSP Media Informatika (BNSP-LSP-2121-ID)',
    status: 'active',
    issuedByUid: input.issuedByUid,
    createdAt: nowIso,
    updatedAt: nowIso,
  };

  if (isApiConfigured()) {
    return apiRequest<Certificate>('/certificates', {
      method: 'POST',
      body: cert,
    });
  }

  const current = readStorageJson<Certificate[]>(LOCAL_CERTS_KEY, []);
  writeStorageJson(LOCAL_CERTS_KEY, [cert, ...current.filter((c) => c.certId !== cert.certId)]);
  return cert;
}

export async function updateCertificateStatus(
  certId: string,
  status: CertificateStatus
): Promise<void> {
  if (isApiConfigured()) {
    await apiRequest(`/certificates/${encodeURIComponent(certId)}`, {
      method: 'PATCH',
      body: { status },
    });
    return;
  }
  const current = readStorageJson<Certificate[]>(LOCAL_CERTS_KEY, []);
  writeStorageJson(
    LOCAL_CERTS_KEY,
    current.map((c) =>
      c.certId === certId ? { ...c, status, updatedAt: new Date().toISOString() } : c
    )
  );
}

// ============================================================
// INQUIRIES
// ============================================================

export async function createInquiry(input: {
  name: string;
  email: string;
  topic: string;
  message: string;
}): Promise<Inquiry> {
  const nowIso = new Date().toISOString();
  const payload: Inquiry = {
    id: `inq_${Date.now().toString(36)}`,
    name: input.name.trim(),
    email: input.email.trim(),
    topic: input.topic.trim(),
    message: input.message.trim(),
    status: 'new',
    createdAt: nowIso,
    updatedAt: nowIso,
  };

  if (isApiConfigured()) {
    return apiRequest<Inquiry>('/inquiries', {
      method: 'POST',
      body: payload,
      auth: false,
    });
  }

  const current = readStorageJson<Inquiry[]>(LOCAL_INQUIRIES_KEY, []);
  writeStorageJson(LOCAL_INQUIRIES_KEY, [payload, ...current]);
  return payload;
}

export async function fetchAllInquiries(): Promise<Inquiry[]> {
  if (isApiConfigured()) {
    return apiRequest<Inquiry[]>('/inquiries');
  }
  return readStorageJson<Inquiry[]>(LOCAL_INQUIRIES_KEY, []);
}

export async function updateInquiryStatus(id: string, status: InquiryStatus): Promise<void> {
  if (isApiConfigured()) {
    await apiRequest(`/inquiries/${encodeURIComponent(id)}`, {
      method: 'PATCH',
      body: { status },
    });
    return;
  }
  const current = readStorageJson<Inquiry[]>(LOCAL_INQUIRIES_KEY, []);
  writeStorageJson(
    LOCAL_INQUIRIES_KEY,
    current.map((i) => (i.id === id ? { ...i, status, updatedAt: new Date().toISOString() } : i))
  );
}

// ============================================================
// ADMIN ALLOWLIST
// ============================================================

export async function fetchAdminAllowlist(): Promise<AdminRecord[]> {
  if (isApiConfigured()) {
    return apiRequest<AdminRecord[]>('/admins');
  }
  return [];
}

export async function addAdminRecord(input: {
  uid: string;
  email: string;
  label: string;
  addedBy: string;
}): Promise<AdminRecord> {
  if (isApiConfigured()) {
    return apiRequest<AdminRecord>('/admins', {
      method: 'POST',
      body: input,
    });
  }
  return {
    ...input,
    createdAt: new Date().toISOString(),
  };
}

export async function removeAdminRecord(uid: string): Promise<void> {
  if (isApiConfigured()) {
    await apiRequest(`/admins/${encodeURIComponent(uid)}`, { method: 'DELETE' });
  }
}
