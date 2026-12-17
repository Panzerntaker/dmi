import "dotenv/config";
import http from "node:http";
import { toNodeHandler } from "better-auth/node";
import { auth } from "./auth.ts";

const port = Number(process.env.PORT || 3011);
const host = "127.0.0.1";
const handler = toNodeHandler(auth);

const server = http.createServer((req, res) => {
  const pathname = new URL(req.url ?? "/", `http://${host}:${port}`).pathname;

  if (pathname === "/health") {
    res.writeHead(200, { "Content-Type": "text/plain; charset=utf-8", "Cache-Control": "no-store" });
    res.end("ok");
    return;
  }

  if (pathname === "/api/auth" || pathname.startsWith("/api/auth/")) {
    Promise.resolve(handler(req, res)).catch((err) => {
      console.error("better-auth handler error:", err);
      if (!res.headersSent) {
        res.writeHead(500, { "Content-Type": "application/json" });
      }
      res.end(JSON.stringify({ message: "internal auth error" }));
    });
    return;
  }

  res.writeHead(404, { "Content-Type": "application/json" });
  res.end(JSON.stringify({ message: "not found" }));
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
