import "dotenv/config";
import Database from "better-sqlite3";
import { mkdirSync } from "node:fs";
import { dirname, resolve } from "node:path";
import { betterAuth } from "better-auth";
import { bearer } from "better-auth/plugins";

const port = Number(process.env.PORT || 3011);
const baseURL = process.env.BETTER_AUTH_URL || `http://127.0.0.1:${port}`;
const laravelOrigin = process.env.LARAVEL_APP_URL || "http://127.0.0.1:8011";
const rawDbPath = process.env.AUTH_DB_PATH || "../storage/better-auth/auth.sqlite";
const dbPath = resolve(process.cwd(), rawDbPath);
mkdirSync(dirname(dbPath), { recursive: true });

const database = new Database(dbPath);
database.pragma("journal_mode = WAL");
database.pragma("foreign_keys = ON");

const secret = process.env.BETTER_AUTH_SECRET;
if (!secret || secret.length < 32) {
  throw new Error("BETTER_AUTH_SECRET wajib di-set (min 32 karakter). Salin .env.example -> .env dan isi secret.");
}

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
  plugins: [bearer()],
};

export const auth = betterAuth(authOptions);
