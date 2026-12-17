import "dotenv/config";
import http from "node:http";
import { BlockList, isIP } from "node:net";
import { auth, trustedOrigins } from "./auth.ts";
import { isValidEmail, isValidName, isValidImage } from "./validation.ts";
import { closeAuthDatabase } from "./database.ts";

const port = Number(process.env.PORT || 3011);
// Default loopback. Di STB produksi service di-bind ke antarmuka lain lewat
// BETTER_AUTH_HOST (0.0.0.0) supaya browser bisa memanggil /api/auth/* di
// port 3011; introspeksi Laravel tetap lewat 127.0.0.1.
const host = (process.env.BETTER_AUTH_HOST || "127.0.0.1").trim();
const loopbackHost = host === "0.0.0.0" || host === "::" ? "127.0.0.1" : host;
const baseURL = process.env.BETTER_AUTH_URL || `http://${loopbackHost}:${port}`;
const MAX_BODY_BYTES = 64 * 1024; // 64 KB
const trustedOriginSet = new Set(trustedOrigins);

// OP-01: resolusi IP klien dilakukan di sini, bukan diserahkan ke header
// mentah. Hanya TCP peer yang ada di BETTER_AUTH_TRUSTED_PROXIES yang boleh
// memakai header BETTER_AUTH_IP_HEADERS; peer lain selalu memakai alamat
// socket. Hasilnya ditulis ke x-dmi-client-ip yang dibaca auth.ts.
const configuredIpHeaders = (process.env.BETTER_AUTH_IP_HEADERS || "")
  .split(",")
  .map((header) => header.trim().toLowerCase())
  .filter(Boolean);
const trustedProxyList = new BlockList();
let trustedProxyCount = 0;

for (const rawEntry of (process.env.BETTER_AUTH_TRUSTED_PROXIES || "").split(",")) {
  const entry = rawEntry.trim();
  if (!entry) continue;
  const slash = entry.indexOf("/");
  const rawAddress = slash === -1 ? entry : entry.slice(0, slash);
  const rawPrefix = slash === -1 ? null : entry.slice(slash + 1);
  const address = normalizeIpAddress(rawAddress);
  const family = isIP(address);
  if (!family) continue;
  const type = family === 4 ? "ipv4" : "ipv6";
  try {
    if (rawPrefix === null) {
      trustedProxyList.addAddress(address, type);
    } else {
      const prefix = Number(rawPrefix);
      if (!Number.isInteger(prefix) || prefix < 0 || prefix > (family === 4 ? 32 : 128)) continue;
      trustedProxyList.addSubnet(address, prefix, type);
    }
    trustedProxyCount += 1;
  } catch {
    // Entri tidak valid diabaikan; jangan pernah membuat semua peer trusted.
  }
}

function normalizeIpAddress(address: string): string {
  const bare = address.trim().split("%")[0]?.toLowerCase() ?? "";
  if (bare.startsWith("::ffff:")) {
    const mappedV4 = bare.slice(7);
    if (isIP(mappedV4) === 4) return mappedV4;
  }
  return bare;
}

function isTrustedProxy(address: string): boolean {
  const ip = normalizeIpAddress(address);
  const family = isIP(ip);
  if (trustedProxyCount === 0 || family === 0) return false;
  try {
    return trustedProxyList.check(ip, family === 4 ? "ipv4" : "ipv6");
  } catch {
    return false;
  }
}

function resolveClientIp(req: http.IncomingMessage, socketIp: string): string {
  if (!isTrustedProxy(socketIp)) return socketIp;

  // Peer adalah proxy tepercaya: baca header yang di-set proxy, dari kanan
  // (paling dekat proxy), lewati entri proxy lain. Nilai non-IP diabaikan.
  for (const header of configuredIpHeaders) {
    const raw = req.headers[header];
    const value = Array.isArray(raw) ? raw.join(",") : raw;
    if (!value) continue;
    const parts = value.split(",").map((part) => part.trim()).filter(Boolean);
    for (let index = parts.length - 1; index >= 0; index -= 1) {
      const candidate = normalizeIpAddress(parts[index] ?? "");
      if (isIP(candidate) === 0 || isTrustedProxy(candidate)) continue;
      return candidate;
    }
  }

  // Tanpa header proxy yang valid, fallback ke socket (loopback internal
  // Laravel). Operator wajib mengisi BETTER_AUTH_IP_HEADERS di belakang proxy.
  return socketIp;
}

function json(res: http.ServerResponse, status: number, payload: unknown): void {
  const body = JSON.stringify(payload);
  res.writeHead(status, {
    "Content-Type": "application/json; charset=utf-8",
    "Cache-Control": "no-store",
    "X-Content-Type-Options": "nosniff",
  });
  res.end(body);
}

function readBody(req: http.IncomingMessage): Promise<Buffer> {
  return new Promise((resolve, reject) => {
    const chunks: Buffer[] = [];
    let size = 0;
    let settled = false;
    req.on("data", (chunk: Buffer) => {
      if (settled) return;
      size += chunk.length;
      if (size > MAX_BODY_BYTES) {
        settled = true;
        reject(Object.assign(new Error("body too large"), { code: "BODY_TOO_LARGE" }));
        return;
      }
      chunks.push(chunk);
    });
    req.on("end", () => {
      if (settled) return;
      settled = true;
      resolve(Buffer.concat(chunks));
    });
    req.on("error", (err) => {
      if (settled) return;
      settled = true;
      reject(err);
    });
  });
}

// QA-14: endpoint yang divalidasi wrapper JSON harus benar-benar JSON.
// Tanpa ini, body JSON-polyglot ber-Content-Type form-urlencoded divalidasi
// sebagai JSON oleh server tetapi diparse sebagai form oleh better-auth,
// sehingga name/image yang ditolak validasi justru tersimpan.
function isJsonContentType(value: string | string[] | undefined): boolean {
  const raw = Array.isArray(value) ? value[0] : value;
  if (typeof raw !== "string") return false;
  return /^application\/(?:json|[a-z0-9.+-]+\+json)(?:\s*;.*)?$/i.test(raw.trim());
}

function validateAuthPayload(pathname: string, body: Buffer): { ok: true } | { ok: false; message: string } {
  const isSignUp = pathname === "/api/auth/sign-up/email";
  const isSignIn = pathname === "/api/auth/sign-in/email";
  const isUpdateUser = pathname === "/api/auth/update-user";
  if (!isSignUp && !isSignIn && !isUpdateUser) {
    return { ok: true };
  }

  let data: unknown;
  try {
    data = JSON.parse(body.toString("utf8"));
  } catch {
    return { ok: false, message: "Invalid JSON body." };
  }
  if (!data || typeof data !== "object" || Array.isArray(data)) {
    return { ok: false, message: "Invalid request body." };
  }
  const payload = data as Record<string, unknown>;

  if (isSignUp || isSignIn) {
    if (!isValidEmail(payload.email)) {
      return { ok: false, message: "Invalid email address." };
    }
  }

  if (isSignUp && !isValidName(payload.name)) {
    return { ok: false, message: "Name wajib diisi, tanpa karakter kontrol atau < >, dan maksimal 200 karakter." };
  }

  if (isUpdateUser) {
    if ("name" in payload && !isValidName(payload.name)) {
      return { ok: false, message: "Name wajib diisi, tanpa karakter kontrol atau < >, dan maksimal 200 karakter." };
    }
    if ("image" in payload && !(isValidImage(payload.image))) {
      return { ok: false, message: "Image harus URL HTTPS publik atau data:image base64 yang valid atau null, maksimal 2048 karakter." };
    }
  }

  if (isSignUp && "image" in payload && !(isValidImage(payload.image))) {
    return { ok: false, message: "Image harus URL HTTPS publik atau data:image base64 yang valid atau null, maksimal 2048 karakter." };
  }

  return { ok: true };
}

async function handleRequest(req: http.IncomingMessage, res: http.ServerResponse): Promise<void> {
  let pathname: string;
  try {
    pathname = new URL(req.url ?? "/", baseURL).pathname;
  } catch {
    json(res, 400, { message: "Invalid request target." });
    return;
  }

  const method = (req.method || "GET").toUpperCase();
  const originHeader = req.headers.origin;
  const origin = typeof originHeader === "string" ? originHeader : null;
  const originAllowed = origin !== null && trustedOriginSet.has(origin);

  // QA-05: hanya origin yang di-trust yang mendapat header CORS; tidak ada
  // wildcard, dan cookie lintas origin tetap butuh Allow-Credentials.
  if (originAllowed) {
    res.setHeader("Access-Control-Allow-Origin", origin);
    res.setHeader("Access-Control-Allow-Credentials", "true");
    res.setHeader("Vary", "Origin");
  }

  // QA-15: TRACE/TRACK bukan metode auth dan new Request() menolaknya dengan
  // TypeError (menjadi 500). Tolak eksplisit; /health juga tidak boleh 200.
  if (method === "TRACE" || method === "TRACK") {
    json(res, 405, { message: "Metode tidak didukung." });
    return;
  }

  if (method === "OPTIONS" && (pathname === "/api/auth" || pathname.startsWith("/api/auth/"))) {
    if (!origin) {
      json(res, 400, { message: "Origin header required." });
      return;
    }
    if (!originAllowed) {
      json(res, 403, { message: "Invalid origin." });
      return;
    }
    res.writeHead(204, {
      "Access-Control-Allow-Origin": origin,
      "Access-Control-Allow-Credentials": "true",
      "Access-Control-Allow-Methods": "GET, POST, OPTIONS",
      "Access-Control-Allow-Headers": "Accept, Authorization, Content-Type, X-Requested-With",
      "Access-Control-Max-Age": "600",
      "Cache-Control": "no-store",
      "Vary": "Origin",
    });
    res.end();
    return;
  }

  if (pathname === "/health") {
    res.writeHead(200, {
      "Content-Type": "text/plain; charset=utf-8",
      "Cache-Control": "no-store",
      "X-Content-Type-Options": "nosniff",
    });
    res.end("ok");
    return;
  }

  if (pathname !== "/api/auth" && !pathname.startsWith("/api/auth/")) {
    json(res, 404, { message: "Not found." });
    return;
  }

  const contentLength = Number(req.headers["content-length"] || 0);
  if (Number.isFinite(contentLength) && contentLength > MAX_BODY_BYTES) {
    req.resume();
    res.writeHead(413, {
      "Content-Type": "application/json; charset=utf-8",
      "Cache-Control": "no-store",
      "Connection": "close",
    });
    res.end(JSON.stringify({ message: "Request body too large." }));
    return;
  }

  const hasBody = !["GET", "HEAD", "OPTIONS"].includes((req.method || "GET").toUpperCase());
  let body: Buffer = Buffer.alloc(0);
  if (hasBody) {
    try {
      body = await readBody(req);
    } catch (err) {
      if ((err as { code?: string })?.code === "BODY_TOO_LARGE") {
        req.resume();
        res.writeHead(413, {
          "Content-Type": "application/json; charset=utf-8",
          "Cache-Control": "no-store",
          "Connection": "close",
        });
        res.end(JSON.stringify({ message: "Request body too large." }));
        return;
      }
      json(res, 400, { message: "Unable to read request body." });
      return;
    }

    if (body.length > MAX_BODY_BYTES) {
      res.writeHead(413, { "Content-Type": "application/json; charset=utf-8", "Connection": "close" });
      res.end(JSON.stringify({ message: "Request body too large." }));
      return;
    }

    if (
      (pathname === "/api/auth/sign-up/email"
        || pathname === "/api/auth/sign-in/email"
        || pathname === "/api/auth/update-user")
      && !isJsonContentType(req.headers["content-type"])
    ) {
      json(res, 415, {
        message: "Content-Type harus application/json.",
        code: "UNSUPPORTED_MEDIA_TYPE",
      });
      return;
    }

    const validation = validateAuthPayload(pathname, body);
    if (!validation.ok) {
      json(res, 400, { message: validation.message, code: "INVALID_REQUEST" });
      return;
    }
  }

  const url = new URL(pathname + (new URL(req.url ?? "/", baseURL).search || ""), baseURL);
  const headers = new Headers();
  // OP-09/OP-01: IP klien selalu ditetapkan server dari socket + proxy yang
  // benar-benar tepercaya. Header IP kiriman klien tidak pernah dipakai.
  const socketIp = normalizeIpAddress(req.socket.remoteAddress || "");
  const peerTrusted = isTrustedProxy(socketIp);
  const clientIp = resolveClientIp(req, socketIp);
  for (const [key, value] of Object.entries(req.headers)) {
    if (value === undefined) continue;
    const lowerKey = key.toLowerCase();
    if (lowerKey === "x-dmi-socket-ip" || lowerKey === "x-dmi-client-ip") continue;
    if (
      !peerTrusted &&
      (lowerKey === "x-forwarded-for" || lowerKey === "x-real-ip" || configuredIpHeaders.includes(lowerKey))
    ) {
      continue;
    }
    if (Array.isArray(value)) {
      for (const item of value) headers.append(key, item);
    } else {
      headers.set(key, value);
    }
  }
  if (socketIp) headers.set("x-dmi-socket-ip", socketIp);
  if (clientIp) headers.set("x-dmi-client-ip", clientIp);

  const webRequest = new Request(url, {
    method,
    headers,
    body: hasBody && body.length > 0 ? new Uint8Array(body) : undefined,
  });

  const webResponse = await auth.handler(webRequest);
  res.statusCode = webResponse.status;
  const setCookies = typeof webResponse.headers.getSetCookie === "function" ? webResponse.headers.getSetCookie() : [];
  webResponse.headers.forEach((value, key) => {
    const lower = key.toLowerCase();
    if (lower === "set-cookie") return;
    // Jangan expose token sesi bertanda tangan ke JavaScript lintas origin:
    // header set-auth-token tetap ada untuk klien non-browser, tetapi tidak
    // boleh terbaca lewat CORS dari origin SPA (HttpOnly cookie tidak boleh
    // berubah menjadi bearer token yang bisa diekstrak).
    if (lower === "access-control-expose-headers") {
      const filtered = value
        .split(",")
        .map((item) => item.trim())
        .filter((item) => item && item.toLowerCase() !== "set-auth-token")
        .join(", ");
      if (filtered) res.setHeader(key, filtered);
      return;
    }
    res.setHeader(key, value);
  });
  if (setCookies.length > 0) {
    res.setHeader("set-cookie", setCookies);
  }
  res.setHeader("X-Content-Type-Options", "nosniff");
  const responseBody = Buffer.from(await webResponse.arrayBuffer());
  res.end(responseBody);
}

const server = http.createServer((req, res) => {
  handleRequest(req, res).catch((err) => {
    console.error("auth-service request error:", err instanceof Error ? err.message : String(err));
    if (!res.headersSent) {
      json(res, 500, { message: "Internal server error." });
    } else {
      res.end();
    }
  });
});

// Koneksi HTTP rusak/malformed sebelum req.url diproses tetap dibalas 400.
server.on("clientError", (_err, socket) => {
  if (socket.writable) {
    socket.end("HTTP/1.1 400 Bad Request\r\nConnection: close\r\nContent-Type: application/json\r\n\r\n{\"message\":\"Bad request\"}");
  }
});

process.on("uncaughtException", (err) => {
  console.error("uncaughtException:", err instanceof Error ? err.message : String(err));
  shutdown(1);
});
process.on("unhandledRejection", (reason) => {
  console.error("unhandledRejection:", reason instanceof Error ? reason.message : String(reason));
  shutdown(1);
});

server.listen(port, host, () => {
  console.log(`better-auth service listening on http://${host}:${port}`);
});

let shuttingDown = false;

function shutdown(code: number): void {
  if (shuttingDown) return;
  shuttingDown = true;

  server.close(() => {
    void closeAuthDatabase()
      .catch((err) => {
        console.error("gagal menutup pool MariaDB:", err instanceof Error ? err.message : String(err));
        if (code === 0) code = 1;
      })
      .finally(() => process.exit(code));
  });
  server.closeIdleConnections();

  // Jangan menggantung selamanya bila ada koneksi keep-alive; tutup paksa
  // tetap menutup pool agar koneksi MariaDB tidak ditinggalkan.
  setTimeout(() => {
    void closeAuthDatabase()
      .catch(() => undefined)
      .finally(() => process.exit(code === 0 ? 1 : code));
  }, 5000).unref();
}
process.on("SIGINT", () => shutdown(0));
process.on("SIGTERM", () => shutdown(0));
