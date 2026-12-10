<?php

namespace App\Http\Middleware;

use App\Services\AuditLogger;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mencatat setiap aksi tulis administrator (POST/PUT/PATCH/DELETE) pada grup
 * rute admin — baik panel web maupun API. Aksi baca (GET/HEAD) tidak dicatat
 * agar log tetap fokus pada perubahan data.
 *
 * Dipasang SETELAH middleware otorisasi, jadi permintaan yang ditolak (404/403)
 * tidak pernah sampai ke sini dan tidak mengotori log.
 *
 * Dedupe (TODO100 #20/#28, OPFOR121): controller tertentu mencatat audit
 * eksplisit kaya-before/after (registration.status_changed,
 * admin.granted/revoked/password_reset). {@see AuditLogger::record()} menandai
 * request yang sudah tercatat itu; middleware kemudian melewatkan pencatatan
 * generiknya untuk request yang sama, sehingga satu aksi sukses = satu baris.
 * Aksi gagal (tidak sempat record eksplisit) dan aksi tanpa record eksplisit
 * tetap tercatat di sini.
 */
class AuditAdminAction
{
    public const EXPLICIT_AUDIT_ATTRIBUTE = 'audit.explicit_recorded';
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $response;
        }

        if ($request->attributes->get(self::EXPLICIT_AUDIT_ATTRIBUTE)) {
            return $response;
        }

        $route = $request->route();
        $params = $route?->parameters() ?? [];

        $this->audit->record(
            action: $route?->getName() ?: (strtoupper($request->method()).' /'.$request->path()),
            targetType: $this->targetType($params),
            targetId: $this->targetId($params),
            meta: [
                'method' => $request->method(),
                'path' => $request->path(),
                'status' => $response->getStatusCode(),
                'input' => $this->audit->sanitizeInput($request->all()),
            ],
        );

        return $response;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function targetType(array $params): ?string
    {
        foreach (['regCode', 'certId', 'uid', 'id'] as $key) {
            if (array_key_exists($key, $params)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function targetId(array $params): ?string
    {
        foreach (['regCode', 'certId', 'uid', 'id'] as $key) {
            if (array_key_exists($key, $params) && is_scalar($params[$key])) {
                return (string) $params[$key];
            }
        }

        return null;
    }
}
