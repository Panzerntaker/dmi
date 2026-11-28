import type { Certificate, Program } from '../types/domain';
import { certDigest, generateCertificateId, groupHash } from './crypto';

export interface CertificateDocumentModel {
  certId: string;
  institutionName: string;
  tukLine: string;
  lspLine: string;
  documentTitle: string;
  documentSubtitle: string;
  holder: string;
  scheme: string;
  unitGroup: string;
  issuedLabel: string;
  validLabel: string;
  validityRange: string;
  assessor: string;
  regBnsp: string;
  directorName: string;
  directorTitle: string;
  cityAndDate: string;
  digest: string;
  groupedDigest: string;
  status: Certificate['status'];
  isRevoked: boolean;
}

export function buildCertificateModel(cert: Certificate): CertificateDocumentModel {
  const digest = certDigest(cert.certId, cert);
  return {
    certId: cert.certId.trim().toUpperCase(),
    institutionName: 'PT DHARMA MASAGI INDONESIA',
    tukLine: cert.tuk || 'TUK-2121-067 - PT Dharma Masagi Indonesia',
    lspLine: cert.lsp || 'LSP Media Informatika (BNSP-LSP-2121-ID)',
    documentTitle: 'SERTIFIKAT KOMPETENSI',
    documentSubtitle:
      'Diberikan sebagai pengakuan resmi atas pencapaian Standar Kompetensi Kerja Nasional Indonesia (SKKNI) kepada:',
    holder: cert.holder.trim(),
    scheme: cert.scheme.trim(),
    unitGroup: cert.unitGroup.trim(),
    issuedLabel: cert.issuedLabel,
    validLabel: cert.validLabel,
    validityRange: `${cert.issuedLabel} s/d ${cert.validLabel}`,
    assessor: cert.assessor.trim(),
    regBnsp: cert.regBnsp.trim(),
    directorName: 'Yulianawati, SE., M.Pd., C.DMP., Gr.',
    directorTitle: 'Direktur Utama · PT Dharma Masagi Indonesia',
    cityAndDate: `Kota Bekasi, ${cert.issuedLabel}`,
    digest,
    groupedDigest: groupHash(digest),
    status: cert.status,
    isRevoked: cert.status === 'revoked',
  };
}

export function sanitizeCertificateFilename(certId: string, ext: 'pdf' | 'webp'): string {
  const clean = certId
    .trim()
    .toUpperCase()
    .replace(/[^A-Z0-9_-]/g, '-')
    .replace(/-+/g, '-')
    .replace(/^-|-$/g, '');
  const base = clean || 'SERTIFIKAT-DMI';
  return `${base}.${ext}`;
}

export const MAX_CERTIFICATE_PREVIEW_BYTES = 70 * 1024; // 70 KB sharpness-balanced budget

export interface PreviewCompressionTier {
  width: number;
  height: number;
  qualities: readonly number[];
}

export const CERTIFICATE_PREVIEW_TIERS: readonly PreviewCompressionTier[] = [
  { width: 1400, height: 990, qualities: [0.86, 0.80, 0.74, 0.68, 0.62] },
  { width: 1260, height: 891, qualities: [0.82, 0.74, 0.66, 0.58] },
  { width: 1100, height: 778, qualities: [0.78, 0.68, 0.58, 0.48] },
];

export function estimateDataUrlBytes(dataUrl: string): number {
  const commaIdx = dataUrl.indexOf(',');
  if (commaIdx === -1) return 0;
  const base64Body = dataUrl.slice(commaIdx + 1);
  if (!base64Body) return 0;
  const padding = base64Body.endsWith('==') ? 2 : base64Body.endsWith('=') ? 1 : 0;
  return Math.max(0, Math.floor((base64Body.length * 3) / 4) - padding);
}

export function formatPreviewSizeKb(bytes: number): number {
  if (bytes <= 0) return 0;
  return Math.round((bytes / 1024) * 10) / 10;
}

export function inferSchemeRegCode(
  schemeTitle: string,
  programs: readonly Pick<Program, 'title' | 'regCode'>[]
): string {
  const normalized = schemeTitle.trim().toLowerCase();
  if (!normalized) return 'SK';

  const matched = programs.find((p) => p.title.trim().toLowerCase() === normalized);
  if (matched) {
    const cleanMatched = matched.regCode.replace(/[^A-Za-z]/g, '').toUpperCase().slice(0, 4);
    if (cleanMatched.length >= 2) return cleanMatched;
  }

  const words = schemeTitle
    .trim()
    .split(/[^A-Za-z]+/)
    .filter(Boolean);
  if (words.length >= 2) {
    return `${words[0][0]}${words[1][0]}`.toUpperCase();
  }
  const letters = schemeTitle.replace(/[^A-Za-z]/g, '').toUpperCase();
  if (letters.length >= 2) {
    return letters.slice(0, 2);
  }
  return 'SK';
}

export function computeNextCertificateId(
  existingCertificates: readonly Pick<Certificate, 'certId'>[],
  schemeCode: string,
  issuedIso: string
): string {
  const yearMatch = /^(\d{4})/.exec(issuedIso.trim());
  const year = yearMatch ? Number(yearMatch[1]) : new Date().getFullYear();
  const cleanCode = (schemeCode.replace(/[^A-Za-z]/g, '').toUpperCase().slice(0, 4) || 'SK');
  const safeCode = cleanCode.length >= 2 ? cleanCode : `${cleanCode}X`.slice(0, 2);

  const pattern = new RegExp(`^DMI-BNSP-${year}-${safeCode}-(\\d{4})$`, 'i');
  let maxSeq = 0;
  for (const cert of existingCertificates) {
    const m = pattern.exec(cert.certId.trim());
    if (m) {
      const seq = Number(m[1]);
      if (Number.isFinite(seq) && seq > maxSeq) {
        maxSeq = seq;
      }
    }
  }

  return generateCertificateId(safeCode, year, maxSeq + 1);
}

export function mergeAssessorOptions(
  defaultNames: readonly string[],
  customNames: readonly string[],
  existingCertificates: readonly Pick<Certificate, 'assessor'>[]
): string[] {
  const seen = new Set<string>();
  const merged: string[] = [];
  const pushUnique = (raw: string) => {
    const clean = raw.trim();
    if (!clean) return;
    const key = clean.toLowerCase();
    if (seen.has(key)) return;
    seen.add(key);
    merged.push(clean);
  };

  for (const name of defaultNames) pushUnique(name);
  for (const name of customNames) pushUnique(name);
  for (const cert of existingCertificates) pushUnique(cert.assessor);
  return merged;
}

export type AuthFormMode = 'login' | 'register' | 'reset' | 'reset-confirm';

export interface AuthFormInput {
  displayName?: string;
  email: string;
  password?: string;
  confirmPassword?: string;
}

const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;

export function validateAuthForm(mode: AuthFormMode, input: AuthFormInput): string | null {
  const email = input.email.trim();
  if (!EMAIL_RE.test(email)) {
    return 'Masukkan alamat email yang valid.';
  }

  if (mode === 'reset') {
    return null;
  }

  // Reset-confirm: email berasal dari tautan (?email=...), sandi baru wajib 8+ karakter.
  if (mode === 'reset-confirm') {
    const newPassword = input.password || '';
    if (newPassword.length < 8) {
      return 'Kata sandi baru minimal 8 karakter untuk keamanan akun.';
    }
    if (newPassword !== (input.confirmPassword || '')) {
      return 'Konfirmasi kata sandi tidak cocok.';
    }
    return null;
  }

  const password = input.password || '';
  if (mode === 'login') {
    if (password.length < 6) {
      return 'Kata sandi minimal 6 karakter.';
    }
    return null;
  }

  // Register mode
  const name = (input.displayName || '').trim();
  if (name.length < 3 || name.length > 120) {
    return 'Nama lengkap wajib diisi (3-120 karakter).';
  }
  if (password.length < 8) {
    return 'Kata sandi minimal 8 karakter untuk keamanan akun.';
  }
  if (password !== (input.confirmPassword || '')) {
    return 'Konfirmasi kata sandi tidak cocok.';
  }
  return null;
}

export function mapAuthError(codeOrMessage: string): string {
  const clean = codeOrMessage.trim();
  const lower = clean.toLowerCase();
  if (
    lower.includes('invalid credential') ||
    lower.includes('invalid-credential') ||
    lower.includes('wrong password') ||
    lower.includes('unauthorized') ||
    lower.includes('401') ||
    lower.includes('unauthenticated') ||
    lower.includes('user-not-found')
  ) {
    return 'Email atau kata sandi tidak sesuai. Periksa kembali data masuk Anda.';
  }
  if (
    lower.includes('already been taken') ||
    lower.includes('already registered') ||
    lower.includes('email-already-in-use') ||
    lower.includes('409')
  ) {
    return 'Email tersebut sudah terdaftar. Silakan masuk menggunakan tab Masuk atau reset kata sandi.';
  }
  if (lower.includes('weak-password') || lower.includes('password must be')) {
    return 'Kata sandi terlalu lemah. Gunakan minimal 8 karakter dengan kombinasi huruf dan angka.';
  }
  if (lower.includes('invalid-email') || lower.includes('valid email')) {
    return 'Format alamat email tidak valid.';
  }
  if (lower.includes('too-many-requests') || lower.includes('429') || lower.includes('throttle')) {
    return 'Terlalu banyak percobaan masuk. Tunggu beberapa menit lalu coba kembali.';
  }
  if (
    lower.includes('failed to fetch') ||
    lower.includes('network') ||
    lower.includes('econnrefused')
  ) {
    return 'Koneksi ke server API terganggu. Periksa konfigurasi VITE_API_BASE_URL atau koneksi jaringan Anda.';
  }
  if (clean && !lower.includes('error (') && clean.length <= 180) {
    return clean;
  }
  return 'Terjadi kendala saat memproses autentikasi. Silakan coba kembali.';
}
