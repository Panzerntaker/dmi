# TODO100 — backlog DMI @814a7df (dibuat 2026-12-10, diminta Hans: "make a 100 to do list n do it")
Legenda: [ ] terbuka · [x] selesai-di-sesi-ini · [H] blokir keputusan Hans · [V] verifikasi saja (fix diklaim gelombang lalu, butuh bukti ulang @HEAD)
Sumber: laporan 10-13
M-1/M-5 (wave-11): store() Web vs Api SUDAH terunifikasi lewat RegistrationIntakeService::register (satu service; hanya findOrFail program yang duplikat sepele); docblock yatim forgotStartedAt dibersihkan di Api+Web AuthController., 20-23, 52-62, 70-84, 90-92, 100-104, 110-112 + TEMUAN_TERBUKA.csv + round10-plan.md. 339 ID unik terdedupe -> 100 item di bawah (gelombang fix 647b056/84f7033/814a7df menutup mayoritas HIGH).

## A. AUTH & EMAIL (1-14)
1. [x] AUTH-01 (sesi TODO100: job database) AUTH-01 forgot API sinkron (Api/AuthController:354 sendResetLink inline) -> job `database` seperti register; tutup sisa 80-05/100-04
2. [x] AUTH-02 AUTH-02 forgot WEB sinkron (:340) -> job database, samakan
3. [x] AUTH-03 (sub-suite 72->16 dtk; pad 2300->200) AUTH-03 ukur ulang floor paratest setelah 1-2 (forgot test tak lagi bayar SMTP+pad penuh?) — catat angka
4. [x] [V] gmail-only baru: googlemail.com ditolak + test web/api (keputusan Hans yg ada) — OrchGmailOnlyRegistrationTest
5. [x] [V] delivery_configured: smtp dgn kredensial kosong = false (token tak dibuat) — bukti test @HEAD — OrchSmtpDeliveryConfigTest + OrchUninstalledMailerDeliveryTest + OrchPasswordResetAvailabilityTest
6. [H] [H] APP_URL publik tetap (named tunnel) — reset link tak bisa dibuka dari IP Tailscale; keputusan Hans
7. [x] [V] OrchSanctumExpiryOptionalLinkTest: token 8 hari ditolak guest-link, fresh lolos [V] B-04/80-04 Sanctum expiry optional sudah FIXED_PROVEN (91) — spot-check token 8 hari = guest
8. [x] OPFOR120-01 wave-7: EnsureTokenAbility di grup admin API — token []/programs:read -> 403, token login [*] tetap lolos; OrchTokenAbilitiesTest. Test lama Sanctum::actingAs() diperbarui abilities [*] (PartnerApiTest, OrchOrphanUploadCleanupTest) token abilities tak dicek (100-05 residual INFO) — beri scope admin token terpisah?
9. [x] OPFOR120-02 wave-7: register API+web membayar ResponseFloor::pad lantai yang sama kedua cabang — OrchRegisterTimingFloorTest (elapsed >= floor deterministik) [V] 100-01 register-web timing +15-27ms HTTP sisa — terima terdokumentasi atau dummy-hash web register
10. [x] 100-06 lockout counter file-cache lost-update (database store aman) — prod CACHE_STORE=database TERVERIFIKASI AKTIF di STB (wave-15 cutover 2026-12-11)
11. [x] [V] OrchResetLinkAndSessionTest: sesi+remember lama dicabut pasca-reset web/api/admin [V] B-01 sesi dicabut pasca-reset (forgetCurrentHash wired 6f98281) — spot-check
12. [x] [V] B-02 link reset /reset-password/{token} dibangun ResetPasswordNotification — spot-check 302 bukan 404 — OrchResetLinkAndSessionTest (200)
13. [x] queue worker STB/systemd: job register/forgot menumpuk di `jobs` tanpa worker — TERPASANG & AKTIF di STB (wave-15: dmi-queue-worker.service enabled+active, QUEUE_CONNECTION=database)
[x] [V] Brevo docs lengkap + dry-run scratch wave-11: delivery_configured matriks (log/array/smtp-tanpa-kredensial/resend-native/failover/From-gratis = false; smtp-lengkap-fake = true) + array-send ok; tak ada email nyata

## B. ADMIN (15-28)
15. [x] V [V] 101-02 overdue 500 fixed (chunkByIdDesc reg_code) — HTTP scratch ?filter=overdue = 200
16. [x] cert lookup enrolled di-scope ke peserta halaman ini (OrchEnrolledCertScopeTest); grup>500 tetap trade-off cap 500/halaman [V] 101-03 enrolled memori: patcher-2 SQL agregat 20k=1.87MB — ukur ulang @HEAD
17. [x] [V] Security2Admin111Test: delete super-admin-bootstrap 422; seeder audit delta=1; expire 1 baris/run [V] 101-04 API delete super-admin-bootstrap 422; 101-05 seeder audit; 101-06 expire audit — re-run test 111
18. [x] label-case API 73-08/W62-NEW-03 label batch case-insensitive vs unique index MySQL — cek jalur API syncBatches collision (web sudah strtolower)
19. [x] IP allowlist API F-13/71-06 IP allowlist hanya web; API admin lolos dari IP mana pun — tegakkan di grup api/admin juga?
20. [x] dedupe audit: AuditLogger set atribut, middleware skip generik bila eksplisit tercatat (OrchAuditDedupeTest, AdminAuditTest diperbarui) 71-02 audit double-record + aksi gagal tercatat — dedupe middleware vs manual
21. [x] Web/AdminController 1620 baris dipecah per domain (TODO100 wave-9B): Dashboard, RegistrationAdmin, CertificateAdmin, InquiryAdmin, AdminAccess, ProgramAdmin, PartnerAdmin — blok metode verbatim, route table identik (26 routes JSON diff kosong), catch-all notFound jadi closure abort(404). Suite 528/2640/2sk sebelum&sesudah. Lanjutan wave-12 lane 2+6: AuthController Web 507->321 & Api 565->283 dengan bisnis bersama AuthFlowService (323 baris) — register/forgot/reset/login/resend/syncAdminRole, divergensi transport didokumentasikan di docblock service; RegistrationAdminController 714->361 dengan EnrolledGroupService + RegistrationExportService. nol-duplikasi-tersisa di antrean besar selain ProgramAdmin/CertificateAdmin (tak disentuh wave ini)
22. [x] capacity CRUD admin web dipisah dari seats (wave-26 keputusan owner): input batch_capacity eksplisit terpisah dari batch_seats (sisa), capacity<held ditolak 422 paritas API syncBatches, effective capacity=max(capacity, seats+held); test OrchWave26AuthRegistrationTest::test_admin_web_capacity_*
23. [x] [V] capacity tak pernah turun di bawah held: API syncBatches 422 eksplisit (wave-6 OrchCapacityBelowHeldTest), web updateProgram full capacity=max(seats+held, capacityLama) — terbaca @HEAD updateByAdmin: turunkan capacity di bawah terdaftar harus ditolak/dikunci
24. [ ] [H] M2FA/TOTP admin (round10 §3) — keputusan Hans, jangan implement tanpa go
[x] [V] EnsureAdmin uid-authoritative terverifikasi @80d623b: AdminAuthorityTest hijau; prod admins cocok uid+email+role (tak disentuh, read-only)
26. [x] web register kirim verifikasi via job database seperti API (OrchWebRegisterVerifyParityTest) F-06 registrasi web tak kirim email verif vs API kirim — samakan (pasca queue: keduanya job)
27. [x] [V] demote admin uid-only web+api (destroyAdmin/destroy match uid saja) F-08 demote admin web uid-OR-email vs API uid-only — samakan uid-authoritative
28. [x] sama #20 — aksi gagal tetap dicatat middleware; sukses eksplisit tepat 1 baris F-14 audit aksi gagal + double-record (lihat #20) — pisahkan

## C. SEAT / INTAKE (29-38)
29. [x] SEAT-HOARD-DENIAL (plafon lintas kohort, wave-2) SEAT-HOARD-DENIAL: 1 IP tahan 1 seat semua kohort terbuka (limiter 4/min+40/jam, hold 15mnt) — plafon lintas kohort/produk?
30. [ ] NAT-HOLD-LOCKOUT: orang kedua satu IP terkunci 15 mnt — longgarkan per (IP+email)?
31. [x] EMAIL-SQUAT-BLOCK trade-off tercatat (fix intake mematahkan klaim guest sah via kode — 6 test AccountLink merah saat dicoba) EMAIL-SQUAT-BLOCK: guest pakai email orang lain menahan seat — guest tak boleh block email akun terdaftar
32. [x] [V] lockBatchRow kini SEBELUM ketiga cek aplikasi di RegistrationIntakeService::persist (OPFOR102-01) — ordering benar @HEAD; bukti burst paralel MySQL tetap residual harness, belum diulang [V] 102-01 IP-hold race MySQL lockBatchRow — burst paralel MySQL scratch (belum diulang, hanya SQLite)
33. [ ] phone-duplicate lintas kohort (#74): lockBatchRow hanya menserialisasi PER BATCH — dua kohort berbeda satu program mengunci baris berbeda sehingga cek phone lintas kohort tak saling menunggu (bukti konstruksi @HEAD e453b5a). Fix benar = unique parsial (program_id,phone_norm) status aktif pola migrasi 000014 — BUTUH dedupe data prod dulu (keputusan Hans sebelum migrasi)
34. [x] [V] tak ada jalur renew publik: hold_expires_at hanya ditulis saat create (grep routes/controllers) + OrchHoldExpiryRenewTest hold-extension: renew berulang tanpa plafon (82 STILL_OPEN) — probe HTTP + plafon total hold
35. [x] [V] by-design: email sama daftar ulang setelah expired -> 201 (OrchHoldExpiryRenewTest) [V] 102-04 renew post-expire email sama 201 (perilaku kini) — dokumentasikan by-design
[x] batch end WIB (wave-11): ProgramBatch isFinished + RegistrationIntakeService assertBatchSelectable + RegistrationRequest withValidator endOfDay(WIB); RED->GREEN OrchBatchWibCloseTest (stash-proven); window 00:00-06:59 WIB kini tertutup konsisten dgn classifyBatchPhase
37. [x] ProgramDeletionGuard hitung SEMUA status registrasi -> 409 untuk expired/cancelled-only (OrchProgramDeleteNonTerminalTest, ProgramDeletionTest diperbarui) M6 hapus program: guard hanya HOLDING — registrations expired/paid yatim?
38. [x] V verified tanpa edit F-03 capacity 0 batch aplikasi -> over-release guard inert — isi capacity dari seats saat create?

## D. CERT / VERIFY (39-48)
39. [ ] [H] 73-05/83-06 ASSESSOR-NAME-PUBLIC plaintext — keputusan bisnis (masking?)
40. [x] [H] 103-02/73-01 VERIFY_CHALLENGE_LEGACY_IDS ON di prod — terverifikasi STB runtime bool(true) di services.turnstile.challenge_legacy_ids (wave-26, /var/www/dharmasagi/.env VERIFY_CHALLENGE_LEGACY_IDS=true)
[x] [V] NFKC re-probe wave-11: OrchLegacyCertUnicodeGateTest hijau @80d623b (FE63/fullwidth terblokir di gate legacy)
42. [x] cache header programs 103-04/73-06 programs scrape 47KB/30 tanpa throttle/cache — Cache-Control + throttle ringan
43. [x] PoW token diikat certId sha1 (makeFallbackChallenge/verifyChallenge cert param, API+Web) (OrchPowCertBindingTest) B-07 PoW token tak terikat certId (stateless HMAC, panen tantangan) — ikat token->certId?
44. [x] [V] Cache::add used-key + clearMisses decrement tertutup test lama + OrchPowCertBindingTest clearMisses cases 83-02 sisa: Cache::add used-key + decrement<=threshold fixed — verifikasi fan-out PoW scratch HTTP
45. [x] [V] payload publik tepat 18 key; admin-only via when($isAdmin) [V] masking payload 18 key utuh (103-05) — re-inventaris @HEAD
46. [x] D-08/F-05 digest cert: README formula SHA256 vs HMAC v2 — betulkan dokumentasi (manifest + README bundle: HMAC v2)
47. [x] token path diredaksi LogWebTraffic + regresi path — WebTrafficLoggingTest
48. [x] [V] grep docs/app/resources: tak ada klaim PoW intake; PoW hanya verifikasi sertifikat 82-Q1 koreksi tercatat: intake tanpa PoW sama sekali — pastikan tak ada klaim PoW intake di docs

## E. UPLOAD / DEPLOY (49-60)
49. [x] CSS escape 104-01 CSS escape lolos sanitizer (@\69mport, u\72l) — strip backslash-escape sebelum cek CSS
50. [x] 104-02 xml:base eksternal — atribut dibuang dari allowlist + test
51. [x] [V] 104-03 CSP /storage/partners/ di deploy/nginx.conf:68 ada — verifikasi deploy.sh memasang & runtime STB (deploy Hans) — WAVE28: live /storage/partners=301 (tidak 500/403), deployed-commit 8ed2b32 terpasang via deploy.sh
52. [x] dimensi 104-07 gerbang dimensi gambar (PNG 12000² diterima) — max px di storage service
53. [x] expire chunk 104-06/C-11 expire-holds ->get() semua @34 — chunk(500) atau limit per run + ukur 20k ulang
54. [x] urutan deploy 84-05 urutan deploy.sh migrate/cache SEBELUM composer + LOCK_HASH tree kotor — pindah composer install dulu
55. [x] [V] --prune kini DEFAULT di deploy.sh (--no-prune opt-out); exclude ditutup sidecar SQLite WAL (-wal/-shm/-journal)+.phpunit.result.cache — simulasi rsync scratch: file basi terhapus, .env/sqlite+wal/logo/cache selamat [V] 104-04 deploy.sh rsync tanpa --delete: file basi persisten — putuskan --delete terbatas (exclude uploads/.env)
56. [x] routes/console.php everyFiveMinutes+withoutOverlapping(10); timer menit hanya trigger schedule:run — sudah selaras 84-07 scheduler timer tiap menit vs withoutOverlapping(10) — interval 5 mnt selaras timer
57. [x] [V] doc DEPLOY.md §7 sudah benar (ln -s + test -L); deploy.sh kini cek baca-saja di stage 7: symlink + hash sites-available vs repo, hanya peringatan nginx sites-enabled masih file biasa — symlink di deploy script/doc
58. [x] [V] stale /tests di prod — deploy exclude terverifikasi script; cek STB saat deploy Hans — WAVE28: live GET /tests=404, /.git/HEAD=403, /.env=403 di STB 8ed2b32
59. [x] kompensasi orphan: create gagal hapus file logo baru sesi ini, API+Web (OrchOrphanUploadCleanupTest) C-08 upload-before-create yatim permanen bila create gagal — transaksi/kompensasi hapus file
60. [ ] scheduler MemoryMax 192M vs expire 20k — cukup setelah chunk (#53)

## F. WEB / UX / PERF (61-72)
61. [x] [V] OrchKatalogFlashTest @HEAD hijau (9 tests): error validasi daftar tampil sekali di katalog/program via partials.flash [V] WEB-DAFTAR-SILENT-ERROR katalog $errors — browser-check scratch
62. [x] katalog array (TERNYATA masih 500 -> fixed) 73-07 katalog ?q[]=x,(string)cast aman @41-42 — verifikasi HTTP array = 200 bukan 500
[x] lihat #36 (selesai wave-11)
64. [x] V (topic required+allowlist kedua transport) INQUIRY-TOPIC: API topic sometimes vs web required allowlist — samakan
[x] katalog: catCounts kini dari koleksi cache controller (query Program::active() di blade dihapus); composer utama: agregat COUNT tergrup menggantikan full-row get() semua paid (kolom resolver cocok persis)
[x] pow-solver/cert-renderer hanya di home+katalog+verifikasi via @push('scripts') (stack sebelum site.js); layout tak lagi muat unconditional — Fase 1; admin CSS defer = fase 2 (butuh browser check, belum)
[x] footer logo PNG loading=lazy decoding=async + width/height (hindari CLS)
68. [x] deploy/nginx.conf: gzip on + gzip_vary on eksplisit di repo (tak lagi bergantung /etc/nginx server), +text/javascript N5 gzip_types saja, tanpa gzip on/vary — tambah gzip on di nginx.conf repo
69. [x] migrasi indeks perf N7 index hilang: programs(title), certs(issued/assessor), LIKE columns — migrasi index
70. [x] BatchScheduleService::parseBatchLabelDates dimemo per instance/request — OrchBatchScheduleMemoTest pengaman semantik 6 kasus C-03 query di Blade katalog isFinished per batch — eager/precompute
71. [ ] 100-01 timing web register (lihat #9)
[x] speculation rules: excluded href menambah /daftar-akun /masuk /akun /lupa-password /reset-password /email/* /verifikasi (JSON + fallback site.js) — endpoint stateful/auth tak lagi di-prerender

## G. DATA / MIGRASI (73-82)
73. [ ] migrasi dedupe unique(program_id,label) 6f98281: bila terpicu di prod, seat count manual check
74. [ ] M2 unique(program_id,phone_norm) — lihat #33
[x] migrasi penyeimbang wave-11: 2026_12_12_000017_set_default_tuk_certificates — default certs.tuk diselaraskan DB lama/baru
76. [x] penjaga seeder production: trait GuardsProductionSeed di Programs/Certificates/Partners — menolak di app.env=production kecuali dmi.allow_prod_seed (ALLOW_PROD_SEED); AdminSeeder dikecualikan. OrchProdSeedGuardTest + DEPLOY.md/.env.example H2 seeder destruktif di prod — penjaga environment (hanya local/testing)
[x] [V] pindah batch: tujuan dipilih findNextAvailableBatch di dalam DB::transaction + lockForUpdate; null -> ValidationException rollback (tak ada kursi hantu); test_existing BatchMoveSeatAccountingTest (unknown label, expired/cancelled, pending) hijau — tak perlu patch
78. [x] web cancel = API D-14 cancel paid/confirmed beda API vs Web — samakan semantik
79. [x] V (LoginLockout 5/600 tunggal) D-15 lockout ambang beda web/API (5/600 vs 10/900) — seragamkan
80. [x] capacity eksplisit < held -> 422 di syncBatches API (OrchCapacityBelowHeldTest); form edit seats-vs-capacity tetap #22 [H] F-09/D-13 form edit menulis seats bukan capacity — pisahkan field
81. [x] skip batch penuh F-10 findNextAvailableBatch abaikan sisa kursi — cek seats>0
82. [x] V verified tanpa edit [V] seat `!== CANCELLED` -> HOLDING_STATUSES (H3 lama) — grep @HEAD

## H. TEST & OPS (83-92)
83. [x] [V] full suite @814a7df hijau 475 — jaga paratest p4 tiap commit (SPEED.md) — WAVE28: full lokal + STB MariaDB terisolasi dijalankan ulang tiap wave (wave-27: 658 lokal/635 STB 0 failures); paratest tetap speed-only, gate resmi tetap artisan test serial
84. [x] CI gate: .github/workflows/tests.yml ditulis (paratest -p4 push/PR security-update+main, tes saja tak deploy) — PUSH DITOLAK GitHub: token lokal tanpa scope workflow, file tertahan untracked menunggu token Hans. Gate lokal deploy.sh tetap aktif T-02 CI/deploy gate belum ada — GitHub Actions paratest pada push security-update?
85. [x] V (fakeDomainResolver dipakai) T-17 EmailValidationTest DNS asli — fake resolver di setUp
[x] upload test fake: PartnerLogoStorageService kini lewat Storage::disk('public')->put (hasPut seam); OrchOrphanUploadCleanupTest + WebRegressionTest + BatchAndPrerenderTest pakai Storage::fake('public') — tak lagi menulis storage/app/public nyata
87. [x] V (nol file multi-class) T-12 dua kelas satu file tak terkoleksi — pastikan kini terpisah (cek)
88. [x] [H] push round10-plan.md + TODO100 ini ke repo (audit/) — wave-26 commit 1efc987 ikut ter-push ke origin/security-update (tetap tanpa .github/)
89. [x] [H] junk prod dibersihkan (wave-26): backup terenkripsi dmi-20261213-112541.tar.gz.enc EXIT:0 dulu, lalu 261 users @example.* + 7 regs tertaut + 4 regs expired legacy dihapus 1 transaksi (guard role<>'admin'); tersisa users=14 (2 admin), seats sum 159=159 tak berubah, @example users=0
90. [x] [V] storage/app/deployed-commit MISSING lokal — cek marker di STB — WAVE28: STB /var/www/dharmasagi/storage/app/deployed-commit=8ed2b32 (terbaca live); lokal tidak ada marker by-design (marker hanya ditulis deploy)
[x] runbook insiden mail di DEPLOY.md (wave-11): budget habis, rotasi key Brevo/Resend, bounce/DKIM-DMARC, urutan diagnosa reset tak sampai 8 langkah
92. [x] .env.example: MAX_API_TOKENS 5->3 (*** default), tambah ADMIN_IP_ALLOWLIST/REGISTRATION_IP_ALLOWLIST/MAX_HOLDS_PER_IP_ALL/VERIFY_SUCCESS_THRESHOLD + blok SQLite STB [V] 104-05 deploy drift .env.example (sqlite STB vs mysql, token 5/3) — selaraskan contoh

## I. DOCS & KEBERSIHAN (93-100)
93. [x] README.md dibuat README.md repo ada? (M-01 lama) — pastikan setup paratest tercatat
94. [x] FINDINGS.md ditandai ARSIP M-03 FINDINGS.md root stale — arsipkan/arahkah ke audit_dmi
95. [x] dead branch dmi.team dibuang C-15 config dmi.team tak ada (dead branch) — hapus atau definisikan
96. [x] sama #92 (drift config vs example ditutup satu putaran) C-13 drift config vs .env.example (MAX_API_TOKENS dll) — audit satu putaran
[x] dead code wave-11: VITE_API_BASE_URL dihapus dari .env.example/DEPLOY.md/laravel-api-spec.md; 4 kunci config tak terpakai (founded/partnership/brand_mark/footer_logo) dihapus dari config/dmi.php (grep 0 pemakai)
98. [x] [V] N-08 payload PII 24 jam di cache idempotensi — TTL 1 jam + regresi SeatHoldAndLockoutTest
99. [x] D-26 APP_DEBUG di .env aktif — pastikan prod false (cek STB saat deploy) — WAVE28: STB APP_DEBUG=false terverifikasi SSH read-only
[x] watch-log wave-11 + ringkasan sesi 100-item ini (penutup wave-11, lihat watch-log 2026-12-11)

Total: 100. Dikerjakan per lane; item [H] tidak dieksekusi tanpa keputusan Hans.

## Wave-14 @cda0959+ (8 subagent deleg_aa518831 + deleg_b4fd0b2d, koordinator integrasi)
- Lane1 Config: default DB_CONNECTION mariadb (database.php), queue batching/failed fallback mariadb, engine InnoDB, .env.example DB_CONNECTION=mariadb + blok alternatif sqlite commented.
- Lane2 Query/DbRetry: DbRetry kenali MariaDB 1213/1205/40001 via errorInfo + pola pesan (+3 unit test); 4 site LIKE server-side -> ESCAPE '!' eksplisit (Site katalog/CertificateAdmin/Dashboard audit/RegistrationAdmin; katalog sebelumnya backslash-escape = rusak di MariaDB NO_BACKSLASH_ESCAPES); RegistrationAdmin reschedule release(old) sebelum claim(new) — urutan kanonik API, anti deadlock 1213.
- Lane3 Tool: app/Console/Commands/MigrateSqliteToMariaDb.php (whitelist FK-safe, chunk 500, skip generated aktif_email_key + deteksi dinamis, reset AUTO_INCREMENT, --dry-run/--verify-only fail-closed COUNT+MAX+sampel JSON/UTF-8/tanggal/hash, FOREIGN_KEY_CHECKS=0 saat load, target wajib kosong) + MigrateSqliteToMariaDbTest (sqlite->sqlite selalu; leg MariaDB opt-in env, SUDAH dijalankan nyata di Docker 10.11: 1 passed/5 assertions).
- Lane4 Backup: deploy/dmi-backup.sh dua jalur — mariadb|mysql: mariadb-dump/mysqldump --single-transaction --routines --triggers --quick --defaults-extra-file=/etc/dmi-backup.my.cnf (password tidak di CLI), gzip+AES-256-enc, manifest row-count, verifikasi dekripsi+header dump; sqlite: jalur .backup lama utuh. BACKUP-RESTORE.md bab jalur MariaDB.
- Lane5 STB/systemd/deploy: deploy/mariadb-stb.cnf (bind 127.0.0.1, utf8mb4_unicode_ci, STRICT_TRANS_TABLES, perf_schema OFF, pool 64M, log 32M, max_connections 30, flush=1, skip-log-bin, slowlog 1s); After+Wants mariadb di queue-worker/scheduler/backup; deploy.sh preflight ssh: bila .env server mariadb|mysql dan pdo_mysql absen -> die SEBELUM migrate (bash -n OK).
- Lane6 Migrasi: migrate/rollback/migrate:fresh hijau sqlite (000020 dicek roll+up); MariaDB 10.11 migrate:fresh+seed di verify-mysql lolos; down() 000012 sudah diperbaiki wave-13, 000014/000018/000019/000020 terverifikasi di suite MariaDB.
- Lane7 Verifikasi nyata: verify-mysql.sh kini bind 127.0.0.1:${port} + mariadb:10.11 (override VERIFY_MARIADB_IMAGE). Docker tersedia lokal. Hasil AWAL 9 gagal (1406 scheme/reg_code fixture sah, 1064 MAX skalar di 2 test, 1 deteksi query-log backtick SQLite) -> migrasi forward 000020 widen programs/registrations.scheme 16->32 + reg_code 6->16 (data prod seed max 7/2 char, aman) + fixture MAX->GREATEST + deteksi driver-agnostik. Hasil FINAL: MariaDB 10.11.20 suite penuh 544 passed/2685 assertions/1 skipped (skip opt-in migration leg, dijalankan terpisah lolos); 2 skipped lama ActiveEmailIndex KINI HIJAU di MariaDB (bukan lagi skipped).
- Lane8 Runbook: DEPLOY.md §Cutover (paket, cnf, user dmi_app/dmi_backup least-privilege, migrate+command, flip .env, smoke, rollback instan <60 dtk via .env.pre-mariadb-*, syarat jujur data-loss) + deploy/stb-armbian.md §10. STB prod TIDAK disentuh; cutover menunggu keputusan+jendela Hans.
- Gate wave-14: paratest sqlite 545 tests/2683? assertions/3 skipped (2 pre-existing + 1 leg MariaDB opt-in) — lihat commit; MariaDB 10.11 nyata 544 passed; bash -n deploy/*.sh exit 0; migrate:fresh+rollback sqlite exit 0.
- TIDAK disentuh: [H] #6/#22/#24/#33/#74/#39/#40/#88/#89, .github/, prod STB 100.79.26.53.

## Wave-7 @d2edb15+ (swarm 120-OPFOR auth4)
- 120-01 abilities (item 8 di atas), 120-02 timing register (item 9), 120-05 remember rotation: BindSessionToPassword memutar remember_token pada hop recaller + cookie baru (OrchRememberRotationTest). 120-03/04/06/07 GAGAL sebagai serangan (login/forgot timing setara, lockout varian habis, BindSession utuh, reset edges aman) — laporan `120-opfor-auth4.md`.

## Wave-13 @a7e2e7f+ (8 subagent read-only, koordinator integrasi)
- Lane1 FE: theme toggle delegation (head sync), cert payload admin lengkap (digest/validUntil/expired), copy-b64 selector, expired cert fail-closed (site.js+blade stamp), addslashes dibuang.
- Lane2 Auth: limiter auth per-uid/IP (bukan global auth:invalid), /keluar di luar verified.if_enforced, EmailVerification send() gate delivery_configured, EnsureTokenAbility null-user 401 sebelum method_exists.
- Lane3 Privilege/PoW/SVG: PoW generik ditolak untuk lookup sertifikat + SiteController tak terbitkan token tanpa cert; SVG image-set/cross/unclosed-url ditolak; inquiry strip_tags SEBELUM validasi (Web+API); web storeAdmin wajib akun ada + cek uid saja; setTemporaryPassword bootstrap ditolak.
- Lane4 Concurrency: AuthFlow register race -> cabang duplikat; MailBudget refund kunci hari reservasi; ProgramDeletionGuard TOCTOU re-check dalam transaksi+lock; ExpireRegistrationHolds per-baris DbRetry.
- Lane5 Admin: Enrolled LIKE escape ESCAPE '!' + cap jalur-search + chunk cert lookup; ekspor lazy streaming + LIKE escape; csvCell newline-formula; filter expired diizinkan; ProgramResource batches +id/capacity; POLICY CHANGE paid-cancel ditolak web+API (flash bohong diperbaiki; OrchTodo100RegressionTest dibalik sadar).
- Lane6 Deploy: backup .timeout 15000, retensi if/fi, arsip parsial dibuang saat enkripsi gagal.
- Lane7 Infra: nginx /api,/api/auth,/up direct fastcgi_pass (try_files bypass params mati); tunnel buang AmbientCapabilities.
- Lane8 Migrasi/Seeder: 000012 down() urutan FK->indeks->kolom; 102843 dedupe tak pindah registrations + repair forward 000019; 000016 backfill max(seed,live); 000018 widen batch_place/audit + recreate partial-unique SQLite (change() mengikisnya); AdminSeeder env()+fallback, guard user-null, transaksi; Programs/Partners created_at insert-only.
- Test sadar diubah: OrchBatchLabelUniqueMigrationTest (registrasi tetap di label dasar), OrchBootstrapAdminApiDeleteTest (seeder yatim via model), OrchTodo100RegressionTest (paid-cancel POLICY).
- Gate: migrate:fresh sqlite exit 0; bash -n deploy OK; paratest lihat commit.
- TIDAK disentuh: [H] #6/#22/#24/#33/#74/#39/#40/#88/#89, .github/, prod STB.

## Wave-16 Lane8 @2026-12-11 — Purge total SQLite STB
- Off-box archive ke /home/hansa/backups-stb-archive/ (chmod 600): dmi-20261211-135054.tar.gz.enc sha256 ff405ed8.. + pre-mariadb-frozen.sqlite sha256 4e7bca01.. — sumber=tujuan cocok.
- Terhapus STB: database.sqlite, pre-mariadb-final.sqlite, pre-mariadb-frozen.sqlite, backup era SQLite dmi-20261210-023208 + dmi-20261211-023040. Backup MariaDB 132638/134423/135054/135333 utuh.
- Purge php8.3-sqlite3+sqlite3 (737kB freed); autoremove 0 remove; libsqlite3-0:arm64 TETAP ii. Post-purge: php -m sqlite kosong, find *.sqlite* kosong, smoke origin 7/7 200, schedule:run+backup exit 0, laravel/journal sqlite error 0. immediateSqliteConnection & MigrateSqliteToMariaDb tetap di repo.

## Wave-19 @2026-12-11 — Tutup sisa temuan wave-18 (L1-F2, L1-F3, L1-F4, L3-3b, logrotate)
- L1-F2 TOCTOU lockout: registerFailureLocked() kini return MAX_FAILURES tanpa menyentuh counter bila sudah terkunci (sebelumnya counter di-forget lalu increment ke 1 = jendela evaluasi baru tak terbatas di burst). Unit: failure sesudah kunci tidak me-restart counter; 12 evaluasi berurutan berhenti tepat di 5.
- L1-F3 timing/500 hash: semua Hash::check login lewat checkHashSafe() (RuntimeException hash asing/korup -> gagal generik + dummy check, tidak pernah cocok); jalur locked SESLalu dummy (sebelumnya hash akun membocorkan parameter via timing legacy m65536t4 ~575ms vs dummy ~28ms); needsRehash dibungkus try. Test: bcrypt di bawah driver argon2id dan hash korup -> status failed, bukan 500.
- L1-F4 MailBudget refund: reserve() mengembalikan token reservasi sekali pakai (string|null); refund(?token) tanpa token sah = no-op, token terikat hari reservasi (tokenKey), tetap clamp used>0. Token diserahkan eksplisit ke SendVerificationEmailJob/SendPasswordResetLinkJob (worker proses lain) dan ke cabang gagal-dispatch/reset. Test lama assertTrue/False reserve -> assertNotNull/Null (semantik sama, dicatat).
- L3-3b streaming bundle: CertificateBundleService::buildZipBundle menerima Builder|Collection|iterable; Builder -> lazy() + orderByDesc(cert_id) penstabil di controller; manifest certificates + data.csv ditulis streaming satu lintasan (php://temp), count dikembalikan di bundle['count'] untuk log/audit. Format ZIP (manifest/data.csv/README) tidak berubah.
- L8-4 logrotate: deploy/logrotate-dmi (daily, maxsize 10M, rotate 7, compress, delaycompress, copytruncate, missingok, notifempty) untuk storage/logs/*.log dan /var/log/mysql/{slow.log,dmi-slow.log}; dipasang ke /etc/logrotate.d/dmi di STB + logrotate -d dry-run exit 0.
- Wave-20 (MARIA-*): P1-1/P1-4 konvensi UTC end-to-end opsi B (connection timezone '+00:00' di database.php mariadb+mysql, default-time-zone cnf, AuditLogger set created_at PHP-UTC eksplisit, cabut useCurrent() audit_logs; koreksi data STB = 0 baris diverifikasi, audit id=99 lahir dari literal PHP-UTC bukan CURRENT_TIMESTAMP). P1-2 verify-mysql TZ=Asia/Jakarta + driver 'mariadb' produksi dan gate deploy.sh TZ WIB. P1-3 deploy.sh cek pending migration -> backup penuh + artisan down --retry=60 + trap selalu up+reload FPM. P1-5 urutan lock kanonik batch->registrasi di semua jalur tulis kursi (SeatQuotaService::lockBatchByLabel baru) + DbRetry di admin update/reschedule, API cancel/update, web cancel peserta; ExpireRegistrationHolds batch dulu. P1-6 ActiveEmailIndexTest helper kenal driver mariadb. P2-1 hapus database/mysql-schema.sql (sumber kebenaran = migrations). P2-2/P2-3 cnf max_connections=40, innodb_lock_wait_timeout=20, default-time-zone. P2-4 TestCase guard production+unknown connection. P2-5 dok sinkron (DEPLOY.md grant ALL dharmasagi.* + backup tunggal, BACKUP-RESTORE.md restore database.sql + DROP/CREATE + down/up, stb-armbian.md MariaDB bukan sqlite3/touch). P2-6 chown database dihapus dari deploy.sh+stb-armbian.md, exclude sqlite dihapus. P2-12 LOWER/UPPER(TRIM) dibuang (kolasi ci) kecuali TRIM batch_label enrolled. Guard down() migrasi 000018/000020. Test Wave20RegressionTest 6/6; SQLite penuh 575/3skip OK; verify-mysql mariadb (driver mariadb + TZ WIB) 574 pass/1 skip LULUS EXIT=0.
- Wave-20B (integrasi Hermes swarm deleg_43216109 atas spec dsh): (a) LOCKOUT-VARIANT-BYPASS no-intl: normalizeEmail 3 tier (Transliterator -> iconv -> pure-PHP combining-mark strip + Latin accent map 180 entri); STB php8.3-intl tetap absen sehingga tier iconv/pure yang jalan di prod; php8.3-intl ditambah ke dok instalasi sbg defense-in-depth. Sisa jujur: aksen Yunani/Kiril/Vietnam tidak terfold bila intl+iconv sama-sama absen; divergensi antar-tier fail-safe (merge bucket). (b) MARIA-P1-4 Opsi B AKHIR: pin '+00:00' mysql+mariadb + default-time-zone cnf SHIPPED BERSAMA migrasi 000021 backfill per kelas dalam satu transaksi terverifikasi (recount + delta 25200 + guard future-rows); audit_logs per-baris via AUDIT_CLASS_D_IDS (kosong utk dharmasagi: id 1..98 salinan SQLite kelas-P, id 99 kelas-P; baris kelas-D di masa depan wajib didaftarkan manual); failed_jobs + kolom int epoch tidak disentuh. Test pin di Wave20RegressionTest dibalik semantiknya secara sadar (670fe02 -> Opsi B), bukan dihapus diam-diam. (c) P2-7 000015 guard hasColumn/hasIndex (guard-only); P2-8 102843 preflight assertNoDuplicateLabels sebelum DDL di MariaDB + satu transaksi di SQLite (preflight-only di jalur sukses; TERBUKTI interleaving, hipotesis ci-blindness GUGUR); P2-9 000016 capacity=seats+active dari DB, seed JSON + dead code dibuang — EDIT SEMANTIK pada migrasi yang sudah Ran di prod (jalur fresh saja; prod nol efek; bila kebijakan no-semantic-edit ketat, kembalikan hunk 000016 ke guard-only). Fixture OrchMariaP14TimezoneBackfillTest diperbaiki koordinator (seedCatalog + unverified + tanggal seed historis) tanpa mengubah assertion kontrak. Gate: SQLite penuh 585 pass/3 skip (2814 assertions), MariaDB verify 584 pass/1 skip EXIT=0, bash -n OK.
- Wave-20B deploy STB (12 Des 22:52 WIB, ref 45be173): cnf kanonik 99-dmi-stb.cnf terpasang (max_connections=40, lockwait=20, default-time-zone '+00:00'; 60- dihapus; restart mariadb OK, @@global/session=+00:00). deploy.sh pending-path terbukti live: backup pra-migrasi dmi-20261212-225204.tar.gz.enc + maintenance mode + migrasi 000021 Ran + trap up/FPM reload. Pasca-deploy: smoke origin 7/7 200, service 6/6 active, sqlite modules 0 + file 0, counts utuh (users 274/registrations 8/certificates 2/audit_logs 97/failed_jobs 0), audit id99 epoch 1797081902 (+7h dari 1797056702 = kelas-P ter-shift), future-rows audit = 0, tinker live intl=no normalizeEmail Récon->recon (tier iconv/pure jalan), backup pasca-deploy exit 0 (225351, 60944B). Ledger TEMUAN_TERBUKA.csv: 15 MARIA-* + LOCKOUT-VARIANT-BYPASS -> FIXED-VERIFIED (backup .bak-w20b-20261212). Sisa: CI .github/ belum push (token workflow scope), re-run R13 hunter 703b atas bypass aksen pasca-deploy, cleanup tunnel 127.0.0.1:13306 + DB test dharmasagi_test*.
