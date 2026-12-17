import { lookup } from "node:dns/promises";
import { isIP } from "node:net";

export function isValidEmail(value: unknown): value is string {
  if (typeof value !== "string") return false;
  if (value.length < 3 || value.length > 254) return false;
  if (/[\u0000-\u001F\u007F\s]/.test(value)) return false;
  return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value);
}

export function isValidName(value: unknown): value is string {
  if (typeof value !== "string") return false;
  if (value.length === 0 || value.length > 200) return false;
  if (/[\p{Cc}\u2028\u2029]/u.test(value)) return false; // C0/C1 + line/paragraph separators
  // R2-02: nama adalah teks murni; tolak markup agar tidak tersimpan sebagai HTML.
  if (/[<>]/.test(value)) return false;
  // QA-12/QA-16: tolak bidi dan karakter format tak terlihat (kecuali ZWJ
  // yang dipakai urutan emoji); nama yang tampak kosong tidak dianggap terisi.
  if (/[\u202A-\u202E\u2066-\u2069\u200E\u200F\u061C]/.test(value)) return false;
  if (/\p{Cf}/u.test(value.replace(/\u200D/g, ""))) return false;
  if (value.replace(/[\p{Cf}\p{Mn}\p{Me}\s\u3164\uFFA0]/gu, "").length === 0) return false;
  return value.trim().length > 0;
}

// QA-12/R2-02: image profil hanya data:image base64 wajar atau URL HTTPS
// publik. HTTP polos, IP literal, localhost/internal, dan kredensial URL
// ditolak. Bila BETTER_AUTH_IMAGE_HOSTS diisi, host juga harus ada di allowlist
// (entri ".example.com" berarti subdomain example.com); allowlist hanya
// mempersempit, tetap harus resolve ke alamat publik (menolak DNS alias ke
// loopback/link-local/private termasuk pada host yang di-allowlist).
const MAX_IMAGE_CHARS = 2048;
const DNS_TIMEOUT_MS = 1500;
const imageHostAllowlist = (process.env.BETTER_AUTH_IMAGE_HOSTS || "")
  .split(",")
  .map((entry) => entry.trim().toLowerCase().replace(/\.$/, ""))
  .filter(Boolean);

function isAllowedImageHost(host: string): boolean {
  if (imageHostAllowlist.length === 0) return true;
  return imageHostAllowlist.some((allowed) =>
    allowed.startsWith(".") ? host.endsWith(allowed) : host === allowed
  );
}

function isPrivateIPv4(address: string): boolean {
  const parts = address.split(".").map((part) => Number(part));
  if (parts.length !== 4 || parts.some((part) => !Number.isInteger(part) || part < 0 || part > 255)) {
    return true;
  }
  const [a, b] = parts;
  return (
    a === 0 ||
    a === 10 ||
    a === 127 ||
    (a === 100 && b >= 64 && b <= 127) ||
    (a === 169 && b === 254) ||
    (a === 172 && b >= 16 && b <= 31) ||
    (a === 192 && b === 168) ||
    (a === 192 && b === 0) ||
    (a === 198 && (b === 18 || b === 19)) ||
    a >= 224
  );
}

function isPrivateIPv6(address: string): boolean {
  const lower = address.toLowerCase();
  if (lower === "::" || lower === "::1") return true;
  if (lower.startsWith("::ffff:")) return isPrivateIPv4(lower.slice(7));
  const firstSegment = parseInt(lower.split(":")[0] || "0", 16);
  if (!Number.isFinite(firstSegment)) return true;
  if ((firstSegment & 0xfe00) === 0xfc00) return true; // fc00::/7 unique local
  if ((firstSegment & 0xffc0) === 0xfe80) return true; // fe80::/10 link-local
  if ((firstSegment & 0xffc0) === 0xfec0) return true; // site-local (deprecated)
  return false;
}

function isPublicAddress(address: string): boolean {
  const family = isIP(address);
  if (family === 4) return !isPrivateIPv4(address);
  if (family === 6) return !isPrivateIPv6(address);
  return false;
}

async function resolvesToPublicAddresses(host: string): Promise<boolean> {
  let timer: ReturnType<typeof setTimeout> | undefined;
  try {
    const addresses = await Promise.race([
      lookup(host, { all: true, verbatim: true }),
      new Promise<never>((_, reject) => {
        timer = setTimeout(() => reject(new Error("dns timeout")), DNS_TIMEOUT_MS);
      }),
    ]);
    if (!Array.isArray(addresses) || addresses.length === 0) return false;
    return addresses.every((entry) => isPublicAddress(entry.address));
  } catch {
    return false;
  } finally {
    if (timer) clearTimeout(timer);
  }
}

export function isValidImage(value: unknown): boolean {
  if (value === null || value === "") return true;
  if (typeof value !== "string") return false;
  if (value.length > MAX_IMAGE_CHARS) return false;
  if (/[\u0000-\u001F\u007F\s]/.test(value)) return false;
  if (/^data:image\/(png|jpe?g|gif|webp);base64,[A-Za-z0-9+/=]+$/.test(value)) return true;

  let parsed: URL;
  try {
    parsed = new URL(value);
  } catch {
    return false;
  }
  if (parsed.protocol !== "https:") return false;
  if (parsed.username || parsed.password) return false;
  if (!parsed.hostname) return false;

  const host = parsed.hostname.toLowerCase().replace(/\.$/, "");
  if (
    host === "localhost" ||
    host.endsWith(".localhost") ||
    host.endsWith(".local") ||
    host.endsWith(".internal") ||
    !host.includes(".")
  ) {
    return false;
  }
  // URL parser menormalkan IPv4 desimal/oktal/hex ke bentuk dotted, tetapi
  // tetap tolak literal IP (termasuk IPv6) agar metadata/internal tidak lolos.
  if (host.includes(":") || /^\d{1,3}(?:\.\d{1,3}){3}$/.test(host)) return false;
  return isAllowedImageHost(host);
}

/** Versi async (dipakai setelah autentikasi/rate limit): hostname tanpa
 * allowlist harus resolve ke alamat publik, bukan hanya lolos cek literal. */
export async function isValidImageHostPublic(value: unknown): Promise<boolean> {
  if (!isValidImage(value)) return false;
  if (value === null || value === "" || typeof value !== "string") return true;
  if (/^data:image\/(png|jpe?g|gif|webp);base64,[A-Za-z0-9+/=]+$/.test(value)) return true;
  try {
    const host = new URL(value).hostname.toLowerCase().replace(/\.$/, "");
    return resolvesToPublicAddresses(host);
  } catch {
    return false;
  }
}
