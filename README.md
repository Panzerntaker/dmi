# Dharma Masagi Web (Laravel 12)

Aplikasi situs + API DMI: katalog program, pendaftaran, verifikasi sertifikat,
panel admin. Detail operasional: DEPLOY.md. Riwayat audit: audit/TODO100.md,
audit/round*.md.

## Menjalankan test

```bash
composer install
php -d opcache.enable_cli=1 vendor/bin/paratest -p 4 --no-coverage
```

Serial `php artisan test` juga jalan (~64 dtk); paratest p4 ~12-20 dtk.
Jangan skip/delete test untuk mempercepat — sebagian biaya adalah pad
anti-oracle ResponseFloor yang disengaja.

## Deploy

Lihat DEPLOY.md + deploy/deploy.sh. Deploy hanya lewat skrip itu
(jangan rsync manual).
