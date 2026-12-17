import "dotenv/config";
import Database from "better-sqlite3";
import { chmodSync, existsSync, mkdirSync } from "node:fs";
import { dirname, resolve } from "node:path";
import { betterAuth } from "better-auth";
import { bearer, customSession } from "better-auth/plugins";

// PoC: file DB/.env hanya untuk user proses (600/700).
process.umask(0o077);
const envPath = resolve(process.cwd(), ".env");
if (existsSync(envPath)) {
  try {
    chmodSync(envPath, 0o600);
  } catch {
    // abaikan: permission bisa jadi bukan milik proses
  }
}

const port = Number(process.env.PORT || 3011);
const baseURL = process.env.BETTER_AUTH_URL || `http://127.0.0.1:${port}`;
const laravelOrigin = process.env.LARAVEL_APP_URL || "http://127.0.0.1:8011";
const rawDbPath = process.env.AUTH_DB_PATH || "../storage/better-auth/auth.sqlite";
const dbPath = resolve(process.cwd(), rawDbPath);
mkdirSync(dirname(dbPath), { recursive: true, mode: 0o700 });
try {
  chmodSync(dirname(dbPath), 0o700);
} catch {
  // abaikan bila filesystem/direktori induk tidak mengizinkan chmod
}

const database = new Database(dbPath);
database.pragma("journal_mode = WAL");
database.pragma("foreign_keys = ON");
for (const p of [dbPath, `${dbPath}-wal`, `${dbPath}-shm`]) {
  if (existsSync(p)) {
    try {
      chmodSync(p, 0o600);
    } catch {
      // abaikan
    }
  }
}

const secret = (process.env.BETTER_AUTH_SECRET || "").trim();
const placeholderSecret =
  !secret ||
  secret.length < 32 ||
  /^(replace[-_]?with|change[-_]?me|changeme|your[-_]?secret|placeholder|example|secret|password)/i.test(
    secret
  ) ||
  /(replace[-_]?with|change[-_]?me|placeholder|example)/i.test(secret) ||
  /^([A-Za-z0-9])\1{31,}$/.test(secret);
if (placeholderSecret) {
  throw new Error(
    "BETTER_AUTH_SECRET wajib di-set dengan nilai acak >= 32 karakter dan BUKAN placeholder. " +
      "Salin .env.example -> .env lalu isi: openssl rand -hex 32"
  );
}

// Strip token sesi mentah dari respons get-session agar tidak bocor ke klien
// yang memanggil endpoint auth-service langsung. Laravel hanya butuh
// id/userId/expiresAt untuk introspeksi.
const sessionPrivacy = customSession(async ({ user, session }) => {
  const { token: _token, ...safeSession } = session as Record<string, unknown>;
  return { user, session: safeSession };
});

export const authOptions = {
  database,
  secret,
  baseURL,
  trustedOrigins: [laravelOrigin, baseURL],
  emailAndPassword: {
    enabled: true,
    // PoC: tidak butuh SMTP/verifikasi email; akun langsung bisa sign-in.
    autoSignIn: true,
  },
  rateLimit: {
    // Default better-auth hanya aktif saat NODE_ENV=production. PoC ini
    // dijalankan tanpa itu, jadi aktifkan eksplisit.
    enabled: true,
    window: 60,
    max: 60,
    storage: "memory" as const,
    customRules: {
      "/sign-in/email": { window: 60, max: 10 },
      "/sign-up/email": { window: 60, max: 10 },
    },
  },
  // list-sessions mengembalikan token mentah semua sesi pengguna; endpoint
  // itu ditolak di PoC. get-session sudah di-strip oleh customSession di atas.
  disabledPaths: ["/list-sessions"],
  plugins: [bearer(), sessionPrivacy],
};

export const auth = betterAuth(authOptions);
