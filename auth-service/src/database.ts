import "dotenv/config";
import { chmodSync, existsSync, mkdirSync } from "node:fs";
import { dirname, resolve } from "node:path";
import type BetterSqlite3 from "better-sqlite3";
// mysql2 = library klien Node untuk protokol MariaDB (bukan server MySQL).
// better-auth + Kysely memakai pool mysql2 untuk bicara ke server MariaDB.
import mysql2 from "mysql2/promise";

export type AuthDbDriver = "mariadb" | "sqlite";

type AuthDatabase = mysql2.Pool | BetterSqlite3.Database;

let activeDatabase: AuthDatabase | null = null;
let activeDriver: AuthDbDriver | null = null;

export type AuthDatabaseHandle = {
  database: AuthDatabase;
  driver: AuthDbDriver;
  target: string;
};

function resolveDriver(): AuthDbDriver {
  const raw = (process.env.AUTH_DB_DRIVER || "mariadb").trim().toLowerCase();
  if (raw === "mariadb" || raw === "sqlite") return raw;
  throw new Error(
    `AUTH_DB_DRIVER=${raw} tidak didukung. Pakai mariadb (default) atau sqlite (khusus test lokal).`
  );
}

/**
 * Database auth-service: MariaDB adalah default produksi.
 * SQLite hanya dipakai bila AUTH_DB_DRIVER=sqlite (test/e2e lokal) dan
 * memakai file sementara; tidak ada file SQLite default di repo.
 */
export async function createAuthDatabase(): Promise<AuthDatabaseHandle> {
  const driver = resolveDriver();

  if (driver === "sqlite") {
    const { default: Database } = await import("better-sqlite3");
    const dbPath = resolve(
      process.cwd(),
      process.env.AUTH_DB_PATH || "../storage/better-auth/test.sqlite"
    );

    // File DB/.env/outbox hanya untuk user proses (600/700).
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

    activeDatabase = database;
    activeDriver = driver;
    return { database, driver, target: dbPath };
  }

  const host = (process.env.AUTH_DB_HOST || "127.0.0.1").trim();
  const port = Number(process.env.AUTH_DB_PORT || 3306);
  const databaseName = (process.env.AUTH_DB_NAME || "dharmasagi_auth").trim();
  const user = (process.env.AUTH_DB_USER || "dharmasagi_auth").trim();
  const password = process.env.AUTH_DB_PASSWORD || "";
  const poolSize = Math.max(1, Number(process.env.AUTH_DB_POOL_SIZE || 5));

  if (!Number.isInteger(port) || port < 1 || port > 65535) {
    throw new Error(`AUTH_DB_PORT=${process.env.AUTH_DB_PORT} tidak valid.`);
  }

  const pool = mysql2.createPool({
    host,
    port,
    user,
    password,
    database: databaseName,
    waitForConnections: true,
    connectionLimit: poolSize,
    queueLimit: 0,
    charset: "utf8mb4",
    timezone: "Z",
  });

  try {
    await pool.query("SELECT 1");
  } catch (error) {
    await pool.end().catch(() => {});
    const message = error instanceof Error ? error.message : String(error);
    throw new Error(
      `Koneksi ${driver} gagal (${host}:${port}/${databaseName}): ${message}. ` +
        "Pastikan server MariaDB berjalan dan kredensial AUTH_DB_* benar."
    );
  }

  activeDatabase = pool;
  activeDriver = driver;
  return {
    database: pool,
    driver,
    target: `${host}:${port}/${databaseName}`,
  };
}

export async function closeAuthDatabase(): Promise<void> {
  const database = activeDatabase;
  const driver = activeDriver;
  activeDatabase = null;
  activeDriver = null;
  if (!database) return;
  if (driver === "sqlite") {
    (database as BetterSqlite3.Database).close();
    return;
  }
  await (database as mysql2.Pool).end();
}
