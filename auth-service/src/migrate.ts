import "dotenv/config";
import { getMigrations } from "better-auth/db/migration";
import { authOptions } from "./auth.ts";

const { runMigrations, unsafeChanges, schemaProblems } = await getMigrations(authOptions);
if (unsafeChanges.length > 0) {
  console.error("Unsafe migration changes:", unsafeChanges);
  process.exit(1);
}
if (schemaProblems.length > 0) {
  console.error("Schema problems:", schemaProblems);
  process.exit(1);
}
await runMigrations();
console.log("better-auth schema migrated (SQLite):", process.env.AUTH_DB_PATH || "../storage/better-auth/auth.sqlite");
