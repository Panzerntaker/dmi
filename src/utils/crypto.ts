import type { Certificate, Program, Registration } from '../types/domain';

const K256 = [
  0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
  0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
  0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
  0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
  0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
  0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
  0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
  0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
];

export function sha256(message: string): string {
  const rotr = (x: number, n: number) => (x >>> n) | (x << (32 - n));
  const bytes = new TextEncoder().encode(message);
  const bitLen = bytes.length * 8;
  const total = ((bytes.length + 9 + 63) >> 6) << 6;
  const buf = new Uint8Array(total);
  buf.set(bytes);
  buf[bytes.length] = 0x80;
  const view = new DataView(buf.buffer);
  view.setUint32(total - 8, Math.floor(bitLen / 4294967296));
  view.setUint32(total - 4, bitLen >>> 0);

  let H = [
    0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a,
    0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19,
  ];
  const w = new Uint32Array(64);

  for (let off = 0; off < total; off += 64) {
    for (let t = 0; t < 16; t++) w[t] = view.getUint32(off + t * 4);
    for (let t = 16; t < 64; t++) {
      const a = w[t - 15];
      const b = w[t - 2];
      const s0 = rotr(a, 7) ^ rotr(a, 18) ^ (a >>> 3);
      const s1 = rotr(b, 17) ^ rotr(b, 19) ^ (b >>> 10);
      w[t] = (w[t - 16] + s0 + w[t - 7] + s1) >>> 0;
    }
    let [a, b, c, d, e, f, g, h] = H;
    for (let t = 0; t < 64; t++) {
      const S1 = rotr(e, 6) ^ rotr(e, 11) ^ rotr(e, 25);
      const ch = (e & f) ^ (~e & g);
      const t1 = (h + S1 + ch + K256[t] + w[t]) >>> 0;
      const S0 = rotr(a, 2) ^ rotr(a, 13) ^ rotr(a, 22);
      const maj = (a & b) ^ (a & c) ^ (b & c);
      const t2 = (S0 + maj) >>> 0;
      h = g;
      g = f;
      f = e;
      e = (d + t1) >>> 0;
      d = c;
      c = b;
      b = a;
      a = (t1 + t2) >>> 0;
    }
    H = [
      (H[0] + a) >>> 0,
      (H[1] + b) >>> 0,
      (H[2] + c) >>> 0,
      (H[3] + d) >>> 0,
      (H[4] + e) >>> 0,
      (H[5] + f) >>> 0,
      (H[6] + g) >>> 0,
      (H[7] + h) >>> 0,
    ];
  }

  return H.map((x) => x.toString(16).padStart(8, '0')).join('');
}

export const CERT_ID_PATTERN = /^DMI-BNSP-\d{4}-[A-Z]{2}-\d{4}$/;
export const EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;

export function isValidCertificateId(id: string): boolean {
  return CERT_ID_PATTERN.test(id.trim().toUpperCase());
}

/**
 * Cap integritas v2 datang dari server sebagai HMAC-SHA256 berkunci atas
 * payload yang memuat nama pemegang, masa berlaku, dan status.
 *
 * Klien TIDAK memegang kunci itu, jadi tidak boleh menghitung sendiri. Fungsi
 * ini dulu menghitung SHA-256 v1 dari 5 field publik; nilai itu tidak akan
 * pernah cocok dengan cap resmi dan bisa dipakai menyajikan sertifikat tanpa
 * cap sah. Sekarang ia hanya meneruskan nilai dari server (atau string kosong).
 */
export function certDigest(cert: { digest?: string } | null | undefined): string {
  const digest = String(cert?.digest ?? '').trim();
  return /^[0-9a-f]{64}$/i.test(digest) ? digest.toUpperCase() : '';
}

export function groupHash(hash: string): string {
  return hash.replace(/(.{8})/g, '$1 ').trim();
}

export function formatRupiah(amount: number): string {
  return 'Rp ' + Number(amount || 0).toLocaleString('id-ID');
}

const MONTHS_ID = [
  'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
  'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
];

export function formatIndonesianDate(isoDate: string): string {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(isoDate.trim());
  if (!m) return isoDate;
  const year = Number(m[1]);
  const monthIdx = Number(m[2]) - 1;
  const day = Number(m[3]);
  if (monthIdx < 0 || monthIdx > 11 || day < 1 || day > 31) return isoDate;
  return `${day} ${MONTHS_ID[monthIdx]} ${year}`;
}

export function addYearsIso(isoDate: string, years: number): string {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(isoDate.trim());
  if (!m) return isoDate;
  return `${Number(m[1]) + years}-${m[2]}-${m[3]}`;
}

export function generateRegistrationId(regCode: string, now: Date = new Date(), randomSeed?: number): string {
  const ym = `${now.getFullYear()}${String(now.getMonth() + 1).padStart(2, '0')}`;
  let num: number;
  if (typeof randomSeed === 'number') {
    num = (Math.abs(Math.floor(randomSeed)) % 9000) + 1000;
  } else if (typeof globalThis.crypto !== 'undefined' && typeof globalThis.crypto.getRandomValues === 'function') {
    const arr = new Uint32Array(1);
    globalThis.crypto.getRandomValues(arr);
    num = (arr[0] % 9000) + 1000;
  } else {
    num = Math.floor(Math.random() * 9000) + 1000;
  }
  const cleanCode = regCode.replace(/[^A-Z0-9]/gi, '').toUpperCase().slice(0, 6) || 'DM';
  return `DMI-REG-${ym}-${cleanCode}-${num}`;
}

/**
 * Alfabet Crockford Base32 (tanpa I, L, O, U) supaya tidak tertukar dengan
 * 1/0 saat dibaca ulang dari lembar cetak. Harus sama dengan
 * IdentifierService::CERT_SUFFIX_ALPHABET di sisi server.
 */
const CERT_SUFFIX_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

export function randomCertSuffix(length = 8): string {
  const bytes = new Uint8Array(length);
  if (typeof globalThis.crypto?.getRandomValues === 'function') {
    globalThis.crypto.getRandomValues(bytes);
  } else {
    for (let i = 0; i < length; i++) bytes[i] = Math.floor(Math.random() * 256);
  }
  let out = '';
  for (let i = 0; i < length; i++) out += CERT_SUFFIX_ALPHABET[bytes[i] % CERT_SUFFIX_ALPHABET.length];
  return out;
}

export function generateCertificateId(
  regCode: string,
  year: number,
  sequence: number,
  suffix: string = randomCertSuffix()
): string {
  const code = regCode.replace(/[^A-Z]/gi, '').toUpperCase().padEnd(2, 'X').slice(0, 2);
  const seq = String(Math.max(1, Math.floor(sequence))).padStart(4, '0');
  return `DMI-BNSP-${year}-${code}-${seq}-${suffix}`;
}

export function filterPrograms(
  programs: Program[],
  filter: 'all' | 'bnsp' | 'data' | 'rpl' | 'bisnis',
  query: string
): Program[] {
  const q = query.trim().toLowerCase();
  return programs.filter((p) => {
    if (!p.active) return false;
    const byFilter =
      filter === 'all' || (filter === 'bnsp' ? p.scheme === 'bnsp' : p.cat === filter);
    if (!byFilter) return false;
    if (!q) return true;
    const haystack = [
      p.title,
      p.schemeCode,
      p.catLabel,
      p.outcome,
      p.audience,
      p.delivery,
      p.unitGroup,
      ...p.units.map((u) => `${u.code} ${u.title}`),
    ]
      .join(' ')
      .toLowerCase();
    return haystack.includes(q);
  });
}

export interface RegistrationValidationResult {
  valid: boolean;
  errors: {
    name?: string;
    email?: string;
    phone?: string;
    agree?: string;
  };
}

export function validateRegistrationInput(input: {
  name: string;
  email: string;
  phone: string;
  agree: boolean;
}): RegistrationValidationResult {
  const errors: RegistrationValidationResult['errors'] = {};
  if (input.name.trim().length < 3) {
    errors.name = 'Nama lengkap minimal 3 karakter.';
  }
  if (!EMAIL_PATTERN.test(input.email.trim())) {
    errors.email = 'Masukkan alamat email yang valid.';
  }
  const digits = input.phone.replace(/\D/g, '');
  if (digits.length < 10 || digits.length > 14) {
    errors.phone = 'Nomor WhatsApp Indonesia 10 sampai 14 digit.';
  }
  if (!input.agree) {
    errors.agree = 'Persetujuan penggunaan data wajib dicentang.';
  }
  return { valid: Object.keys(errors).length === 0, errors };
}

export interface InquiryValidationResult {
  valid: boolean;
  errors: {
    name?: string;
    email?: string;
    message?: string;
  };
}

export function validateInquiryInput(input: {
  name: string;
  email: string;
  message: string;
}): InquiryValidationResult {
  const errors: InquiryValidationResult['errors'] = {};
  if (input.name.trim().length < 2) {
    errors.name = 'Nama minimal 2 karakter.';
  }
  if (!EMAIL_PATTERN.test(input.email.trim())) {
    errors.email = 'Alamat email belum valid.';
  }
  if (input.message.trim().length < 10) {
    errors.message = 'Pesan minimal 10 karakter agar admisi dapat menindaklanjuti.';
  }
  return { valid: Object.keys(errors).length === 0, errors };
}

function escapeCsvCell(val: string | number): string {
  const raw = String(val ?? '');
  // Neutralize spreadsheet formula injection (=, +, -, @)
  const safe = /^[=+\-@\t\r]/.test(raw) ? `'${raw}` : raw;
  return `"${safe.replace(/"/g, '""')}"`;
}

export function toRegistrationsCsv(rows: Registration[]): string {
  const headers = [
    'No. Registrasi',
    'Nama Peserta',
    'Email',
    'WhatsApp',
    'Afiliasi',
    'Program',
    'Skema',
    'Batch',
    'Lokasi',
    'Biaya (IDR)',
    'Status',
    'Catatan Admin',
  ];
  const lines = [headers.map(escapeCsvCell).join(',')];
  for (const r of rows) {
    lines.push(
      [
        r.regCode,
        r.name,
        r.email,
        r.phone,
        r.affiliation,
        r.programTitle,
        r.scheme.toUpperCase(),
        r.batchLabel,
        r.batchPlace,
        r.totalPrice,
        r.status,
        r.adminNote,
      ]
        .map(escapeCsvCell)
        .join(',')
    );
  }
  return lines.join('\n');
}
