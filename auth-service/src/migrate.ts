import "dotenv/config";
import { getMigrations } from "better-auth/db/migration";
import { authDbTarget, authOptions } from "./auth.ts";
import { closeAuthDatabase } from "./database.ts";

try {
  const { runMigrations, unsafeChanges, schemaProblems } = await getMigrations(authOptions);
  if (unsafeChanges.length > 0) {
    console.error("Unsafe migration changes:", unsafeChanges);
    process.exitCode = 1;
  } else if (schemaProblems.length > 0) {
    console.error("Schema problems:", schemaProblems);
    process.exitCode = 1;
  } else {
    await runMigrations();
    console.log("better-auth schema migrated (mariadb):", authDbTarget);
  }
} finally {
  await closeAuthDatabase();
}
