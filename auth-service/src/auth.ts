import "dotenv/config";
import { appendFileSync, chmodSync, existsSync, mkdirSync } from "node:fs";
import { dirname, resolve } from "node:path";
import { betterAuth } from "better-auth";
import type { User } from "better-auth";
import {
  APIError,
  createAuthEndpoint,
  createAuthMiddleware,
  isAPIError,
  sensitiveSessionMiddleware,
} from "better-auth/api";
import { z } from "zod";
import { bearer, customSession } from "better-auth/plugins";
import { createAuthDatabase } from "./database.ts";
import { isValidImageHostPublic, isValidName } from "./validation.ts";

// PoC: file DB/.env/outbox hanya untuk user proses (600/700).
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
const outboxPath = resolve(
  process.cwd(),
  process.env.AUTH_OUTBOX_PATH || "../storage/better-auth/outbox.jsonl"
);
mkdirSync(dirname(outboxPath), { recursive: true, mode: 0o700 });
try {
  chmodSync(dirname(outboxPath), 0o700);
} catch {
  // abaikan
}

const { database, target: authDbTarget } = await createAuthDatabase();
export { authDbTarget };

const secret = (process.env.BETTER_AUTH_SECRET || "").trim();

function secretHasLowEntropy(value: string): boolean {
  const normalized = value.toLowerCase();

  // Tolak secret yang merupakan awalan pengulangan blok pendek
  // (mis. "abcabc..." atau blok 12 karakter yang diulang).
  for (let period = 1; period <= normalized.length / 2; period += 1) {
    let repeated = true;
    for (let i = period; i < normalized.length; i += 1) {
      if (normalized[i] !== normalized[i % period]) {
        repeated = false;
        break;
      }
    }
    if (repeated) return true;
  }

  // Tolak rangkaian naik/turun yang panjang ("0123456789", "abcdef").
  let ascending = 1;
  let descending = 1;
  for (let i = 1; i < normalized.length; i += 1) {
    const delta = normalized.charCodeAt(i) - normalized.charCodeAt(i - 1);
    ascending = delta === 1 ? ascending + 1 : 1;
    descending = delta === -1 ? descending + 1 : 1;
    if (ascending >= 6 || descending >= 6) return true;
  }

  // Secret acak 64-hex/43-base64 punya variasi karakter jauh di atas 12.
  if (new Set(normalized).size < 12) return true;

  // Pola/kata yang jelas dapat ditebak.
  if (
    /(0123456789|abcdef|qwerty|letmein|welcome|password|passw0rd|secret|changeme|admin|iloveyou)/i.test(
      normalized
    )
  ) {
    return true;
  }

  return false;
}

const secretIsHex = /^[0-9a-fA-F]+$/.test(secret);
const minSecretLength = secretIsHex ? 64 : 43;
const invalidSecret =
  !secret ||
  secret.length < minSecretLength ||
  /\s/.test(secret) ||
  /^(replace[-_]?with|change[-_]?me|changeme|your[-_]?secret|placeholder|example|secret|password)/i.test(
    secret
  ) ||
  /(replace[-_]?with|change[-_]?me|placeholder|example)/i.test(secret) ||
  /^([A-Za-z0-9])\1{31,}$/.test(secret) ||
  secretHasLowEntropy(secret);
if (invalidSecret) {
  throw new Error(
    "BETTER_AUTH_SECRET wajib di-set dengan nilai acak berentropi tinggi: 64+ karakter hex " +
      "(openssl rand -hex 32) atau 43+ karakter base64/URL-safe (openssl rand -base64 32). " +
      "Placeholder, pengulangan, dan rangkaian karakter yang mudah ditebak ditolak."
  );
}

function normalizeOrigin(value: string): string | null {
  const trimmed = value.trim().replace(/\/+$/, "");
  if (!trimmed) return null;
  try {
    const parsed = new URL(trimmed);
    // Hanya HTTP(S); menolak nilai aneh seperti "localhost:8028" yang
    // diparse WHATWG menjadi origin literal "null".
    if (parsed.protocol !== "http:" && parsed.protocol !== "https:") return null;
    return parsed.origin;
  } catch {
    return null;
  }
}

// Origin browser yang diizinkan: Laravel, baseURL service, plus daftar
// tambahan lewat BETTER_AUTH_TRUSTED_ORIGINS (dipisah koma). Tanpa wildcard.
const extraTrustedOrigins = (process.env.BETTER_AUTH_TRUSTED_ORIGINS || "").split(",");
export const trustedOrigins = Array.from(
  new Set(
    [
      laravelOrigin,
      baseURL,
      ...extraTrustedOrigins,
    ]
      .map(normalizeOrigin)
      .filter((origin): origin is string => Boolean(origin))
  )
);
// Better Auth membaca BETTER_AUTH_TRUSTED_ORIGINS mentah dari process.env dan
// menambahkannya lagi (termasuk wildcard). Daftar yang sudah dinormalisasi di
// atas adalah sumber tunggal; kosongkan env agar raw wildcard tidak dipakai.
delete process.env.BETTER_AUTH_TRUSTED_ORIGINS;

// Outbox lokal pengganti SMTP: verifikasi email dan notifikasi sign-up
// duplikat ditulis ke file JSONL (mode 600, folder 700), bukan ke stdout.
function appendOutbox(entry: Record<string, unknown>): void {
  const line = JSON.stringify({ at: new Date().toISOString(), ...entry }) + "\n";
  appendFileSync(outboxPath, line, { mode: 0o600 });
  try {
    chmodSync(outboxPath, 0o600);
  } catch {
    // abaikan
  }
}

const COMMON_PASSWORDS = new Set([
  "password",
  "password1",
  "password12",
  "password123",
  "password1234",
  "passw0rd",
  "p@ssw0rd",
  "123456",
  "1234567",
  "12345678",
  "123456789",
  "1234567890",
  "123456789012",
  "qwerty",
  "qwerty123",
  "qwertyuiop",
  "abc123",
  "letmein",
  "welcome",
  "welcome1",
  "admin",
  "admin123",
  "iloveyou",
  "monkey",
  "dragon",
  "football",
  "baseball",
  "sunshine",
  "princess",
  "login",
  "master",
  "shadow",
  "superman",
  "trustno1",
  "changeme",
  "secret",
  "secret123",
  "rahasia",
  "sandi",
  "sandi123",
  "indonesia",
  "jakarta",
  "bismillah",
  "111111111111",
  "000000000000",
  "aaaaaaaaaaaa",
  "passwordpassword",
]);

function weakPasswordReason(password: string): string | null {
  // Panjang di luar 12..128 ditolak better-auth dengan kode
  // PASSWORD_TOO_SHORT / PASSWORD_TOO_LONG; hook ini menangani kualitas.
  if (password.length < 12 || password.length > 128) return null;
  if (/[\p{Cc}\p{Cf}\u2028\u2029]/u.test(password)) {
    return "Password tidak boleh memuat karakter kontrol atau format.";
  }
  if (password.trim().length === 0) return "Password tidak boleh hanya spasi.";
  if (/^\s|\s$/.test(password)) {
    return "Password tidak boleh diawali atau diakhiri spasi.";
  }

  const lower = password.toLowerCase();
  const normalized = lower.replace(/[^a-z0-9]/g, "");
  // Substitusi leet yang umum (P@ssw0rd1234, P@ssword123!) sebelum cocok
  // kamus/substring; tanpa ini simbol dibuang dan password umum lolos.
  const deLeet = lower
    .replace(/[013457@$!]/g, (ch) => {
      const map: Record<string, string> = {
        "0": "o", "1": "l", "3": "e", "4": "a", "5": "s", "7": "t",
        "@": "a", "$": "s", "!": "i",
      };
      return map[ch] ?? ch;
    })
    .replace(/[^a-z0-9]/g, "");
  const variants = normalized === deLeet ? [normalized] : [normalized, deLeet];
  if (variants.some((variant) => variant.length > 0 && COMMON_PASSWORDS.has(variant))) {
    return "Password terlalu umum. Gunakan password yang tidak mudah ditebak.";
  }
  if (
    variants.some((variant) =>
      /(password|passw0rd|qwerty|123456|abcdef|letmein|welcome|admin|iloveyou)/.test(variant)
    )
  ) {
    return "Password terlalu umum. Gunakan password yang tidak mudah ditebak.";
  }
  if (/^([a-z0-9])\1{11,}$/.test(normalized)) {
    return "Password terlalu lemah (karakter berulang).";
  }

  const classes = [
    /[a-z]/.test(password),
    /[A-Z]/.test(password),
    /[0-9]/.test(password),
    /[^A-Za-z0-9]/.test(password),
  ].filter(Boolean).length;
  if (classes < 2) {
    return "Password terlalu lemah: gunakan campuran huruf, angka, atau simbol.";
  }
  if (classes < 3 && password.length < 20) {
    return "Password terlalu lemah: gunakan minimal 12 karakter dengan huruf besar/kecil, angka, dan simbol, atau frasa minimal 20 karakter.";
  }
  return null;
}

// Terapkan kebijakan yang sama pada sign-up, ganti password, set, dan reset.
const passwordPolicyHook = createAuthMiddleware(async (ctx) => {
  const body = ctx.body as Record<string, unknown> | undefined;
  if (!body || typeof body !== "object") return;
  let candidate: unknown;
  switch (ctx.path) {
    case "/sign-up/email":
      candidate = body.password;
      break;
    case "/reset-password":
    case "/change-password":
    case "/set-password":
      candidate = body.newPassword;
      break;
    default:
      return;
  }
  if (typeof candidate !== "string") return;
  const reason = weakPasswordReason(candidate);
  if (reason) {
    throw APIError.from("BAD_REQUEST", { message: reason, code: "WEAK_PASSWORD" });
  }
});

// QA-06: ganti password wajib mencabut semua sesi lain, sambil
// mempertahankan sesi yang dipakai untuk mengganti password.
const revokeOtherSessionsHook = createAuthMiddleware(async (ctx) => {
  if (ctx.path !== "/change-password") return;
  // QA-12: hook after tetap dipanggil walau handler gagal (mis. current
  // password salah). Jangan mencabut sesi lain bila password TIDAK berubah.
  if (isAPIError(ctx.context.returned)) return;
  const body = ctx.body as Record<string, unknown> | undefined;
  // Bila klien meminta rotasi penuh, handler better-auth sudah menghapus
  // semua sesi lama dan membuat sesi baru; jangan hapus sesi baru itu.
  if (body?.revokeOtherSessions === true) return;
  const current = ctx.context.session;
  if (!current?.session?.token || !current.user?.id) return;
  const sessions = await ctx.context.internalAdapter.listSessions(current.user.id);
  for (const session of sessions) {
    if (session.token !== current.session.token) {
      await ctx.context.internalAdapter.deleteSession(session.token);
    }
  }
});

// OP-06: revoke-session lintas user/nonexistent tidak boleh membalas sukses
// palsu. Endpoint core diganti: hanya sesi milik user yang sedang login yang
// boleh dicabut; selain itu 404 seragam (tidak membocorkan keberadaan token).
const safeRevokeSession = createAuthEndpoint(
  "/revoke-session",
  {
    method: "POST",
    body: z.object({ token: z.string() }),
    use: [sensitiveSessionMiddleware],
    requireHeaders: true,
  },
  async (ctx) => {
    const token = ctx.body.token;
    const target = await ctx.context.internalAdapter.findSession(token);
    if (!target || target.session.userId !== ctx.context.session.user.id) {
      throw APIError.from("NOT_FOUND", {
        message: "Session not found.",
        code: "SESSION_NOT_FOUND",
      });
    }
    await ctx.context.internalAdapter.deleteSession(token);
    return ctx.json({ status: true });
  }
);

const hardeningPlugin = {
  id: "dmi-hardening",
  version: "1.0.0",
  endpoints: { revokeSession: safeRevokeSession },
};

// Strip token sesi mentah dari respons get-session agar tidak bocor ke klien
// yang memanggil endpoint auth-service langsung. Laravel hanya butuh
// id/userId/expiresAt untuk introspeksi.
const sessionPrivacy = customSession(async ({ user, session }) => {
  const { token: _token, ...safeSession } = session as Record<string, unknown>;
  return { user, session: safeSession };
});

// OP-01: server.ts yang menetapkan alamat IP klien terpercaya. Ia selalu
// menimpa x-dmi-client-ip; header proxy (mis. cf-connecting-ip) hanya dibaca
// bila TCP peer ada di BETTER_AUTH_TRUSTED_PROXIES. better-auth sendiri tidak
// boleh membaca header proxy mentah (getIPFromHeader tidak tahu siapa peer-nya).
const trustedIpHeaders = ["x-dmi-client-ip"];

// Google OAuth opsional: aktif hanya bila client ID dan secret dua-duanya diisi.
const googleClientId = (process.env.GOOGLE_CLIENT_ID || "").trim();
const googleClientSecret = (process.env.GOOGLE_CLIENT_SECRET || "").trim();
const googleConfigured = Boolean(googleClientId && googleClientSecret);

// Tanpa kredensial, endpoint social sign-in ditolak jelas (400), bukan crash.
const requireGoogleConfiguredHook = createAuthMiddleware(async (ctx) => {
  if (ctx.path !== "/sign-in/social") return;
  const body = ctx.body as { provider?: unknown } | undefined;
  if (body?.provider === "google" && !googleConfigured) {
    throw APIError.from("BAD_REQUEST", {
      message:
        "Google sign-in belum dikonfigurasi: set GOOGLE_CLIENT_ID dan GOOGLE_CLIENT_SECRET di auth-service/.env.",
      code: "GOOGLE_NOT_CONFIGURED",
    });
  }
});

// OP-08/OP-14: tolak karakter kontrol, C1, line separator, dan non-ASCII pada
// field redirect URL (callbackURL/redirectTo dkk.) sebelum origin check; new
// URL() men-strip CR/LF sehingga origin check bisa meloloskan nilai yang
// kemudian membuat Headers.set 500 atau menulis byte mentah ke Location.
const REDIRECT_URL_FIELDS = [
  "callbackURL",
  "redirectTo",
  "errorCallbackURL",
  "newUserCallbackURL",
] as const;
const CONTROL_CHAR_PATTERN = /[^\x20-\x7E]/;
const redirectControlGuardHook = createAuthMiddleware(async (ctx) => {
  const sources = [ctx.body, ctx.query] as Array<Record<string, unknown> | undefined>;
  for (const source of sources) {
    if (!source || typeof source !== "object") continue;
    for (const field of REDIRECT_URL_FIELDS) {
      const value = source[field];
      if (typeof value === "string" && CONTROL_CHAR_PATTERN.test(value)) {
        throw APIError.from("BAD_REQUEST", {
          message: "Invalid callback URL.",
          code: "INVALID_CALLBACK_URL",
        });
      }
    }
  }
});

const beforeAuthHooks = createAuthMiddleware(async (ctx) => {
  await passwordPolicyHook(ctx);
  await requireGoogleConfiguredHook(ctx);
  await redirectControlGuardHook(ctx);
});

async function userPolicyError(
  user: Record<string, unknown>
): Promise<{ code: string; message: string } | null> {
  if (user.name !== undefined && !isValidName(user.name)) {
    return { code: "INVALID_NAME", message: "Nama tidak valid." };
  }
  if (user.image !== undefined && !(await isValidImageHostPublic(user.image))) {
    return { code: "INVALID_IMAGE", message: "Image tidak valid." };
  }
  return null;
}

export const authOptions = {
  database,
  secret,
  baseURL,
  trustedOrigins,
  // Google hanya terdaftar bila GOOGLE_CLIENT_ID + GOOGLE_CLIENT_SECRET diisi.
  socialProviders: googleConfigured
    ? {
        google: {
          clientId: googleClientId,
          clientSecret: googleClientSecret,
          // Google adalah sumber email_verified tepercaya; sesi baru hanya
          // dibuat bila Google menyatakan email terverifikasi.
          requireEmailVerification: true,
        },
      }
    : {},
  // Linking otomatis hanya bila email lokal DAN email Google terverifikasi
  // (requireLocalEmailVerified + email_verified dari Google).
  account: {
    accountLinking: {
      enabled: true,
      requireLocalEmailVerified: true,
    },
  },
  // Validasi yang sama untuk semua provider (termasuk Google OAuth); server.ts
  // hanya memvalidasi payload sign-up/update-user email+password.
  user: {
    validateUserInfo: async ({ user }: { user: Record<string, unknown> }) => {
      const error = await userPolicyError(user);
      return error ? { error: error.code, errorDescription: error.message } : undefined;
    },
  },
  // update-user tidak selalu melewati validateUserInfo; validasi setelah
  // autentikasi + rate limit lewat database hook (termasuk DNS cek image).
  databaseHooks: {
    user: {
      update: {
        before: async (user: Record<string, unknown>) => {
          const error = await userPolicyError(user);
          if (error) {
            throw APIError.from("BAD_REQUEST", {
              code: error.code,
              message: error.message,
            });
          }
        },
      },
    },
  },
  emailAndPassword: {
    enabled: true,
    // SEC-09/OP-05: email wajib terverifikasi sebelum sign-in; response
    // sign-up dibuat seragam (tidak membocorkan email terdaftar).
    autoSignIn: false,
    requireEmailVerification: true,
    minPasswordLength: 12,
    maxPasswordLength: 128,
    revokeSessionsOnPasswordReset: true,
    // SEC-08/QA-10: email terdaftar mendapat notifikasi lokal, bukan 422.
    onExistingUserSignUp: async ({ user }: { user: User }) => {
      appendOutbox({ type: "existing-user-sign-up", email: user.email, userId: user.id });
    },
  },
  emailVerification: {
    // Link/token verifikasi ditulis ke outbox lokal (tanpa SMTP eksternal).
    sendVerificationEmail: async ({
      user,
      url,
      token,
    }: {
      user: User;
      url: string;
      token: string;
    }) => {
      appendOutbox({
        type: "verification",
        email: user.email,
        userId: user.id,
        token,
        url,
      });
    },
    sendOnSignUp: true,
    sendOnSignIn: true,
    autoSignInAfterVerification: false,
    expiresIn: 3600,
  },
  hooks: {
    before: beforeAuthHooks,
    after: revokeOtherSessionsHook,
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
      // OP-11: introspeksi Laravel memakai bearer dari loopback; jangan biarkan
      // bucket global 60/menit mengubah sesi valid menjadi 503. Token bearer
      // 32+ karakter acak tidak bisa ditebak, jadi request ber-Authorization
      // dikecualikan dari limit per-IP; cookie flow tetap dibatasi.
      "/get-session": (request: Request) => {
        // x-dmi-client-ip sudah di-resolve server.ts: socket IP bila peer bukan
        // proxy tepercaya, atau IP klien asli dari header proxy bila peer
        // tepercaya. Introspeksi Laravel langsung datang dari loopback sehingga
        // tetap dikecualikan; klien luar lewat reverse proxy tidak lagi.
        const ip = (request.headers.get("x-dmi-client-ip") || "").trim();
        const loopback = ip === "127.0.0.1" || ip === "::1" || ip === "::ffff:127.0.0.1";
        const internalIntrospection =
          loopback && !request.headers.get("origin") && Boolean(request.headers.get("authorization"));
        return internalIntrospection ? false : { window: 60, max: 60 };
      },
    },
  },
  // list-sessions mengembalikan token mentah semua sesi pengguna; endpoint
  // itu ditolak di PoC. get-session sudah di-strip oleh customSession di atas.
  disabledPaths: ["/list-sessions"],
  advanced: {
    ipAddress: {
      // Server sudah memvalidasi peer proxy dan menulis x-dmi-client-ip.
      ipAddressHeaders: trustedIpHeaders,
    },
  },
  plugins: [bearer(), sessionPrivacy, hardeningPlugin],
};

export const auth = betterAuth(authOptions);
