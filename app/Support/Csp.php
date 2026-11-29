<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Nonce Content-Security-Policy per request.
 *
 * Setiap respons HTML memakai nonce acak yang dicetak pada atribut
 * <script nonce="...">. Dengan begini `script-src` tidak perlu
 * 'unsafe-inline' dan seluruh script inline yang sah tetap berjalan.
 */
final class Csp
{
    public static function nonce(Request $request): string
    {
        $nonce = $request->attributes->get('csp_nonce');

        if (! is_string($nonce) || $nonce === '') {
            $nonce = base64_encode(random_bytes(18));
            $request->attributes->set('csp_nonce', $nonce);
        }

        return $nonce;
    }
}
