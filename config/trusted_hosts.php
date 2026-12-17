<?php

/*
|--------------------------------------------------------------------------
| Trusted Host allowlist (S-06)
|--------------------------------------------------------------------------
| Host header diverifikasi terhadap daftar PERSIS berikut oleh middleware
| App\Http\Middleware\TrustHosts (turunan Illuminate TrustHosts, subdomains
| dimatikan). Nilai `hosts` adalah regex pola yang dipakai
| Symfony Request::setTrustedHosts(); setiap host di-escape sehingga tidak
| ada wildcard/subdomain yang ikut tepercaya.
|
| Sumber host:
|   - host APP_URL (hanya skema + host yang dipakai; path diabaikan)
|   - default loopback/Tailscale + alias nginx STB: localhost, 127.0.0.1,
|     [::1], 100.79.26.53, stb-print, 192.168.1.19
|   - env TRUSTED_HOSTS (dipisah koma), mis. host Cloudflare tunnel publik.
|     Tunnel quick berubah tiap restart: perbarui env + config:cache, atau
|     pakai named tunnel dengan host tetap.
|
| Tidak membutuhkan database. Bila config di-cache, jalankan ulang
| `php artisan config:cache` setelah mengubah TRUSTED_HOSTS/APP_URL.
*/

$parseHost = static function (string $value): ?string {
    $value = trim($value);

    // Wildcard tidak didukung: allowlist harus host persis.
    if ($value === '' || str_contains($value, '*')) {
        return null;
    }

    $candidate = str_contains($value, '://') ? $value : 'http://'.$value;

    // IPv6 literal tanpa kurung (mis. ::1) harus diberi kurung untuk parse_url().
    if (! str_contains($value, '://')
        && substr_count($value, ':') > 1
        && ! str_starts_with($value, '[')) {
        $candidate = 'http://['.$value.']';
    }

    $host = parse_url($candidate, PHP_URL_HOST);

    if (! is_string($host) || $host === '') {
        return null;
    }

    $host = strtolower($host);

    // Hanya hostname, IPv4, atau IPv6 berkurung; tolak karakter aneh/path/spasi.
    if (! preg_match('/^(?:\[[0-9a-f:.]+\]|[a-z0-9](?:[a-z0-9._-]*[a-z0-9])?)$/', $host)) {
        return null;
    }

    return $host;
};

$hosts = [];

$add = static function (string $value) use (&$hosts, $parseHost): void {
    $host = $parseHost($value);

    if ($host !== null && ! in_array($host, $hosts, true)) {
        $hosts[] = $host;
    }
};

// Host nginx/STB yang didokumentasikan ikut diizinkan: nama host LAN dan IP
// LAN selain Tailscale. Tambahan publik (Cloudflare tunnel/domain) tetap
// lewat TRUSTED_HOSTS; tunnel quick berubah tiap restart sehingga harus
// diperbarui manual + config:cache.
foreach (['localhost', '127.0.0.1', '[::1]', '100.79.26.53', 'stb-print', '192.168.1.19'] as $defaultHost) {
    $add($defaultHost);
}

// APP_URL boleh berupa URL lengkap (https://domain) atau host polos.
$add((string) env('APP_URL', ''));

// Host tambahan, mis. domain tunnel publik; dipisah koma.
foreach (explode(',', (string) env('TRUSTED_HOSTS', '')) as $trustedHost) {
    $add($trustedHost);
}

return [
    // Daftar host persis yang diizinkan (tanpa regex), untuk dokumentasi/uji.
    'allowed' => $hosts,

    // Pola regex untuk Illuminate\Http\Middleware\TrustHosts.
    'hosts' => array_map(
        static fn (string $host): string => '^'.preg_quote($host).'$',
        $hosts
    ),
];
