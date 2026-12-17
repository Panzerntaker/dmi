import "dotenv/config";
import http from "node:http";
import { auth, trustedOrigins } from "./auth.ts";

const port = Number(process.env.PORT || 3011);
// Default loopback. Di STB produksi service di-bind ke antarmuka lain lewat
// BETTER_AUTH_HOST (0.0.0.0) supaya browser bisa memanggil /api/auth/* di
// port 3011; introspeksi Laravel tetap lewat 127.0.0.1.
const host = (process.env.BETTER_AUTH_HOST || "127.0.0.1").trim();
const loopbackHost = host === "0.0.0.0" || host === "::" ? "127.0.0.1" : host;
const baseURL = process.env.BETTER_AUTH_URL || `http://${loopbackHost}:${port}`;
const MAX_BODY_BYTES = 64 * 1024; // 64 KB
const trustedOriginSet = new Set(trustedOrigins);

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

function isValidEmail(value: unknown): value is string {
  if (typeof value !== "string") return false;
  if (value.length < 3 || value.length > 254) return false;
  if (/[\u0000-\u001F\u007F\s]/.test(value)) return false;
  return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value);
}

function isValidName(value: unknown): value is string {
  if (typeof value !== "string") return false;
  if (value.length === 0 || value.length > 200) return false;
  if (/[\u0000-\u001F\u007F]/.test(value)) return false; // control chars termasuk newline/tab/NUL
  // R2-02: nama adalah teks murni; tolak markup agar tidak tersimpan sebagai HTML.
  if (/[<>]/.test(value)) return false;
  // QA-12: tolak bidi/format yang bisa menyamarkan nama; nama yang hanya
  // berisi zero-width/spasi tidak dianggap terisi.
  if (/[\u202A-\u202E\u2066-\u2069\u200E\u200F\u061C]/.test(value)) return false;
  if (value.replace(/[\p{Cf}\s]/gu, "").length === 0) return false;
  return value.trim().length > 0;
}

// QA-12/R2-02: image profil hanya data:image base64 wajar atau URL HTTPS
// publik. HTTP polos, IP literal, localhost/internal, dan kredensial URL
// ditolak. Bila BETTER_AUTH_IMAGE_HOSTS diisi, host juga harus ada di allowlist
// (entri ".example.com" berarti subdomain example.com).
const MAX_IMAGE_CHARS = 2048;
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

function isValidImage(value: unknown): boolean {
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
    if ("image" in payload && !isValidImage(payload.image)) {
      return { ok: false, message: "Image harus URL HTTPS publik atau data:image base64 yang valid atau null, maksimal 2048 karakter." };
    }
  }

  if (isSignUp && "image" in payload && !isValidImage(payload.image)) {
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
    res.setHeader("Access-Control-Expose-Headers", "set-auth-token");
    res.setHeader("Vary", "Origin");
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

    const validation = validateAuthPayload(pathname, body);
    if (!validation.ok) {
      json(res, 400, { message: validation.message, code: "INVALID_REQUEST" });
      return;
    }
  }

  const url = new URL(pathname + (new URL(req.url ?? "/", baseURL).search || ""), baseURL);
  const headers = new Headers();
  for (const [key, value] of Object.entries(req.headers)) {
    if (value === undefined) continue;
    if (Array.isArray(value)) {
      for (const item of value) headers.append(key, item);
    } else {
      headers.set(key, value);
    }
  }
  // OP-09: rate limit default harus per klien, bukan satu bucket global.
  // Nilai dari socket selalu menimpa header kiriman klien (anti-spoof).
  const socketIp = req.socket.remoteAddress || "";
  if (socketIp) headers.set("x-dmi-socket-ip", socketIp);

  const webRequest = new Request(url, {
    method,
    headers,
    body: hasBody && body.length > 0 ? new Uint8Array(body) : undefined,
  });

  const webResponse = await auth.handler(webRequest);
  res.statusCode = webResponse.status;
  const setCookies = typeof webResponse.headers.getSetCookie === "function" ? webResponse.headers.getSetCookie() : [];
  webResponse.headers.forEach((value, key) => {
    if (key.toLowerCase() === "set-cookie") return;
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
});
process.on("unhandledRejection", (reason) => {
  console.error("unhandledRejection:", reason instanceof Error ? reason.message : String(reason));
});

server.listen(port, host, () => {
  console.log(`better-auth service listening on http://${host}:${port}`);
});

const shutdown = () => {
  server.close(() => process.exit(0));
  setTimeout(() => process.exit(0), 2000).unref();
};
process.on("SIGINT", shutdown);
process.on("SIGTERM", shutdown);
