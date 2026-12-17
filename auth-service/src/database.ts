import "dotenv/config";
// mysql2 = library klien Node untuk protokol MariaDB (bukan server MySQL).
// better-auth + Kysely memakai pool mysql2 untuk bicara ke server MariaDB.
import mysql2 from "mysql2/promise";

type AuthDatabase = mysql2.Pool;

let activeDatabase: AuthDatabase | null = null;

export type AuthDatabaseHandle = {
  database: AuthDatabase;
  target: string;
};

/**
 * Database auth-service hanya MariaDB (production DMI). Tidak ada driver
 * alternatif: kredensial lewat AUTH_DB_HOST/PORT/NAME/USER/PASSWORD.
 */
export async function createAuthDatabase(): Promise<AuthDatabaseHandle> {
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
      `Koneksi MariaDB gagal (${host}:${port}/${databaseName}): ${message}. ` +
        "Pastikan server MariaDB berjalan dan kredensial AUTH_DB_* benar."
    );
  }

  activeDatabase = pool;
  return {
    database: pool,
    target: `${host}:${port}/${databaseName}`,
  };
}

export async function closeAuthDatabase(): Promise<void> {
  const database = activeDatabase;
  activeDatabase = null;
  if (!database) return;
  await database.end();
}
