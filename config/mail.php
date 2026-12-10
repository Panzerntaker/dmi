<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Mailer
    |--------------------------------------------------------------------------
    |
    | This option controls the default mailer that is used to send all email
    | messages unless another mailer is explicitly specified when sending
    | the message. All additional mailers can be configured within the
    | "mailers" array. Examples of each type of mailer are provided.
    |
    */

    'default' => env('MAIL_MAILER', 'log'),

    /*
    |--------------------------------------------------------------------------
    | Mailer Configurations
    |--------------------------------------------------------------------------
    |
    | Here you may configure all of the mailers used by your application plus
    | their respective settings. Several examples have been configured for
    | you and you are free to add your own as your application requires.
    |
    | Laravel supports a variety of mail "transport" drivers that can be used
    | when delivering an email. You may specify which one you're using for
    | your mailers below. You may also add additional mailers if needed.
    |
    | Supported: "smtp", "sendmail", "mailgun", "ses", "ses-v2",
    |            "postmark", "resend", "log", "array",
    |            "failover", "roundrobin"
    |
    */

    'mailers' => [

        'smtp' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'url' => env('MAIL_URL'),
            'host' => env('MAIL_HOST', '127.0.0.1'),
            'port' => env('MAIL_PORT', 2525),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            // Timeout EKSPLISIT. Tanpa ini Symfony memakai default yang jauh
            // lebih panjang; di FPM STB (1,8 GB, 24 worker) satu SMTP yang
            // menggantung menahan satu worker dan memperlambat seluruh situs.
            // Dipakai juga oleh Resend (smtp.resend.com).
            'timeout' => (int) env('MAIL_TIMEOUT', 10),
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        'ses' => [
            'transport' => 'ses',
        ],

        'postmark' => [
            'transport' => 'postmark',
            // 'message_stream_id' => env('POSTMARK_MESSAGE_STREAM_ID'),
            // 'client' => [
            //     'timeout' => 5,
            // ],
        ],

        'resend' => [
            'transport' => 'resend',
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i'),
        ],

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

        /*
         * Failover TIDAK boleh berisi `log`/`array`.
         *
         * Konfigurasi lama `['smtp', 'log']` menelan kegagalan SMTP: bila
         * kredensial provider salah atau domain pengirim belum terverifikasi,
         * email "terkirim" ke berkas log dan — karena LOG_LEVEL=warning sementara
         * LogTransport menulis di level debug — isinya bahkan tidak tercatat.
         * Pengguna melihat "tautan telah dikirim" padahal tidak ada apa pun,
         * dan token reset menumpuk tanpa pernah terpakai.
         *
         * Failover hanya masuk akal antar transport NYATA. `mail.delivery_configured`
         * juga menolak mailer `failover` (lihat blok di bawah), jadi bila
         * daftar ini kosong, reset dinyatakan tidak tersedia alih-alih berpura-pura.
         */
        'failover' => [
            'transport' => 'failover',
            'mailers' => [],
            'retry_after' => 60,
        ],

        'roundrobin' => [
            'transport' => 'roundrobin',
            'mailers' => [
                'ses',
                'postmark',
            ],
            'retry_after' => 60,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Global "From" Address
    |--------------------------------------------------------------------------
    |
    | You may wish for all emails sent by your application to be sent from
    | the same address. Here you may specify a name and address that is
    | used globally for all emails that are sent by your application.
    |
    */

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'hello@example.com'),
        'name' => env('MAIL_FROM_NAME', env('APP_NAME', 'Laravel')),
    ],


    /*
    |--------------------------------------------------------------------------
    | Apakah pengiriman email benar-benar berjalan
    |--------------------------------------------------------------------------
    | Nilai ini dipakai untuk tiga hal yang harus konsisten satu sama lain:
    |   1. `passwordResetAvailable` di UI/API — jangan menjanjikan tautan reset
    |      bila emailnya tidak mungkin berangkat;
    |   2. guard yang mencegah pembuatan baris `password_reset_tokens` percuma;
    |   3. `EnsureEmailVerifiedWhenEnforced` — gerbang verifikasi email hanya
    |      masuk akal bila email benar-benar terkirim.
    |
    | PROVIDER-AGNOSTIC: blok ini tidak menyebut nama provider mana pun dan
    | tidak boleh menyebutnya. Keputusan Hans: Brevo sebagai target utama
    | (smtp-relay.brevo.com, login + SMTP key) dan Resend sebagai alternatif
    | setara (smtp.resend.com, username `resend` + API key) — keduanya lewat
    | SMTP, dan hanya SATU yang aktif pada satu waktu. Mengganti provider
    | cukup dengan mengubah MAIL_* di .env; tidak ada kode yang berubah.
    | Transport native `resend` sengaja tidak dipakai: paket
    | `resend/resend-laravel` tidak ada di composer.json.
    |
    | TRUE hanya bila mailer adalah transport nyata DAN kredensialnya lengkap.
    | Alasan tiap penolakan:
    |
    |   - `log`/`array`  : email ditulis ke berkas / ditelan. Dengan
    |                      LOG_LEVEL=warning isinya bahkan tidak tercatat,
    |                      karena LogTransport menulis di level `debug`.
    |   - `failover`     : smtp lalu log. Kegagalan SMTP berubah menjadi email
    |                      yang hilang diam-diam tanpa error ke pengguna —
    |                      persis kondisi yang membuat reset "terlihat
    |                      berhasil" padahal tautan tidak pernah sampai.
    |   - kredensial kosong (username/password/host) atau From kosong:
    |                      transport akan gagal saat runtime; lebih jujur
    |                      menyatakan belum terkonfigurasi.
    |   - From di domain surel publik (gmail.com dll): SPF/DKIM domain
    |                      pengirim tidak akan cocok, email masuk spam atau
    |                      ditolak provider penerima.
    */
    'delivery_configured' => (static function (): bool {
        $mailer = strtolower(trim((string) env('MAIL_MAILER', 'log')));

        // Transport yang menelan email atau menyembunyikan kegagalan.
        if (in_array($mailer, ['log', 'array', 'failover'], true)) {
            return false;
        }

        $from = strtolower(trim((string) env('MAIL_FROM_ADDRESS', '')));

        if ($from === '' || ! str_contains($from, '@')) {
            return false;
        }

        // From di domain surel gratis: SPF/DKIM pengirim tidak akan cocok.
        $fromDomain = substr($from, strrpos($from, '@') + 1);
        if (in_array($fromDomain, ['gmail.com', 'googlemail.com', 'yahoo.com', 'outlook.com', 'hotmail.com'], true)) {
            return false;
        }

        // Untuk SMTP, semua bagian koneksi wajib terisi. Berlaku sama untuk
        // Brevo (MAIL_HOST=smtp-relay.brevo.com, MAIL_USERNAME=<login SMTP>,
        // MAIL_PASSWORD=<SMTP key Brevo>) maupun Resend
        // (MAIL_HOST=smtp.resend.com, MAIL_USERNAME=resend,
        // MAIL_PASSWORD=<RESEND_API_KEY>). Kredensial kosong = belum siap,
        // apa pun nama providernya.
        if ($mailer === 'smtp') {
            $host = trim((string) env('MAIL_HOST', ''));
            $username = trim((string) env('MAIL_USERNAME', ''));
            $password = (string) env('MAIL_PASSWORD', '');

            return $host !== '' && $username !== '' && $password !== '';
        }

        // Transport API native (ses/postmark/mailgun/resend): butuh kuncinya
        // DAN paketnya. Paket yang belum terpasang di composer.json/composer.lock
        // TIDAK boleh dinyatakan terkonfigurasi (OPFOR84-08): sebelum paketnya
        // ada, jalur yang dipakai adalah SMTP di atas.
        $nativeKeyEnvs = [
            'ses' => ['AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY'],
            'ses-v2' => ['AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY'],
            'postmark' => ['POSTMARK_TOKEN'],
            'mailgun' => ['MAILGUN_KEY'],
            'resend' => ['RESEND_API_KEY'],
        ];
        if (isset($nativeKeyEnvs[$mailer])) {
            foreach ($nativeKeyEnvs[$mailer] as $keyEnv) {
                if (trim((string) env($keyEnv, '')) === '') {
                    return false;
                }
            }
            return false; // paket transport native belum di composer: fail-closed
        }

        // Mailer harus terdefinisi di blok 'mailers' berkas ini (nama statis,
        // supaya evaluasi config tanpa aplikasi tetap bekerja): fail-closed.
        $definedMailers = ['smtp', 'ses', 'postmark', 'resend', 'sendmail', 'log', 'array', 'failover', 'roundrobin'];
        if (! in_array($mailer, $definedMailers, true)) {
            return false;
        }

        // sendmail + roundrobin terdefinisi lokal: sah bila ada binary/from.
        if ($mailer === 'sendmail') {
            return trim((string) env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i')) !== '';
        }
        if ($mailer === 'roundrobin') {
            return false; // anggota ses+postmark belum terpasang
        }

        return true;
    })(),

];
