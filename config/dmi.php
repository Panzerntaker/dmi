<?php

/*
|--------------------------------------------------------------------------
| Konten institusional PT Dharma Masagi Indonesia
|--------------------------------------------------------------------------
| Data statis profil lembaga, empat pilar layanan, mitra institusi, dan
| personel bersertifikat sesuai desain asli PT Dharma Masagi Indonesia.
*/

return [
    'name' => 'PT. Dharma Masagi Indonesia',
    'short' => 'Dharma Masagi',
    'tuk' => 'PT Dharma Masagi Indonesia',
    'lsp' => 'BNSP-LSP-2121-ID',
    'parent_lsp' => 'LSP Media Informatika',
    'tagline' => 'Sahabat Kompetenmu',
    'headline' => 'Lembaga Pelatihan Kerja dan Tempat Uji Kompetensi BNSP.',
    'intro' => 'PT. Dharma Masagi Indonesia bergerak di bidang pelatihan vokasi, sertifikasi kompetensi BNSP berbasis SKKNI, dan penyediaan infrastruktur Computer Based Test (CBT). Didirikan pada tahun 2024 untuk memfasilitasi peningkatan kualifikasi dan pengakuan keahlian secara transparan, akurat, dan objektif.',
    'leader' => 'Yulianawati, SE., M.Pd., C.DMP., Gr.',

    'contact' => [
        'email' => 'dharmamasagi@gmail.com',
        'whatsapp' => '+6285161781194',
        'whatsapp_label' => '+62 851-6178-1194',
        'hours' => 'Sen-Jum 08.00-17.00 WIB',
        'office' => 'Perumahan Asabri Indah Blok J1/8A RT.001/RW.011, Jatiluhur, Kec. Jatiasih, Kota Bekasi, Jawa Barat 17425',
        'office_note' => 'Pendaftaran, administrasi, dan penerbitan sertifikat.',
        'office_maps' => 'https://www.openstreetmap.org/search?query=Asabri%20Indah%20Jatiasih%20Bekasi',
        'lab' => 'Jl. Mustikasari No. 50 RT 001/004, Kel. Bantargebang, Kec. Bantargebang, Kota Bekasi 17151',
        'lab_note' => 'Uji kompetensi tatap muka dilaksanakan di lokasi ini.',
        'lab_maps' => 'https://www.openstreetmap.org/search?query=Mustikasari%20Bantargebang%20Bekasi',
    ],

    'identity' => [
        ['label' => 'Lisensi Induk', 'value' => 'BNSP-LSP-2121-ID · LSP Media Informatika', 'code' => 'BNSP-LSP-2121-ID', 'rest' => ' · LSP Media Informatika'],
        ['label' => 'Kemitraan', 'value' => 'LSP TIBD'],
        ['label' => 'Tahun Berdiri', 'value' => '2024 · Kota Bekasi'],
        ['label' => 'Pimpinan', 'value' => 'Yulianawati, SE., M.Pd., C.DMP., Gr.'],
    ],

    'vision' => 'Menjadi mitra terpercaya dalam mengukur dan mengakui keahlian individu serta memberikan layanan uji kompetensi yang berkualitas tinggi untuk mendukung perkembangan profesional dan pertumbuhan industri.',

    'missions' => [
        'Memberikan layanan pelatihan dan uji kompetensi yang adil, akurat, dan andal bagi individu dan organisasi.',
        'Memfasilitasi peningkatan kualifikasi dan keterampilan melalui sertifikasi kompetensi BNSP.',
        'Mendukung pertumbuhan industri dengan memastikan tenaga kerja yang berkualitas tinggi.',
    ],

    'services' => [
        [
            'no' => '01',
            'icon' => 'monitor',
            'title' => 'Pelayanan Pelatihan Kerja TIK',
            'body' => 'Pelatihan komprehensif di bidang Teknologi Informasi dan Komunikasi untuk meningkatkan keterampilan kerja di era digital.',
            'tag' => 'Pelatihan teknis',
            'lead' => false,
        ],
        [
            'no' => '02',
            'icon' => 'briefcase',
            'title' => 'Pelatihan Kerja Bisnis dan Manajemen',
            'body' => 'Pelatihan praktis untuk pengembangan keterampilan bisnis, manajemen, dan kepemimpinan di dunia kerja.',
            'tag' => 'Pengembangan SDM',
            'lead' => false,
        ],
        [
            'no' => '03',
            'icon' => 'award',
            'title' => 'Jasa Sertifikasi Kompetensi BNSP',
            'body' => 'Layanan sertifikasi kompetensi BNSP untuk individu dan organisasi, memastikan pengakuan resmi atas keterampilan kerja berbasis SKKNI.',
            'tag' => 'Pengakuan resmi',
            'lead' => true,
        ],
        [
            'no' => '04',
            'icon' => 'cpu',
            'title' => 'Jasa Penyedia Aplikasi CBT',
            'body' => 'Penyediaan dan pengelolaan infrastruktur aplikasi Computer Based Test (CBT) untuk pelaksanaan uji kompetensi yang efisien dan akurat bagi institusi mitra.',
            'tag' => 'Infrastruktur ujian',
            'lead' => false,
        ],
    ],

    'partners' => [
        ['no' => '01', 'shortCode' => 'SMKN 7', 'name' => 'SMK Negeri 7 Kota Bekasi', 'scope' => 'Kolaborasi Pengembangan Aplikasi CBT', 'logo' => '/images/partners/smkn-7.webp'],
        ['no' => '02', 'shortCode' => 'PHI', 'name' => 'SMK Persada Husada Indonesia', 'scope' => 'Kolaborasi Uji Kompetensi', 'logo' => '/images/partners/phi.webp'],
        ['no' => '03', 'shortCode' => 'NH', 'name' => 'SMK Nurul Huda', 'scope' => 'Kolaborasi Uji Kompetensi', 'logo' => '/images/partners/nh.webp'],
        ['no' => '04', 'shortCode' => 'SMKN 1', 'name' => 'SMK Negeri 1 Kota Bekasi', 'scope' => 'Kolaborasi Uji Kompetensi', 'logo' => '/images/partners/smkn-1.webp'],
        ['no' => '05', 'shortCode' => 'SMKN 14', 'name' => 'SMK Negeri 14 Kota Bekasi', 'scope' => 'Kolaborasi Uji Kompetensi', 'logo' => '/images/partners/smkn-14.webp'],
        ['no' => '06', 'shortCode' => 'IK', 'name' => 'SMK Industri Kreatif Kota Bekasi', 'scope' => 'Kolaborasi Uji Kompetensi', 'logo' => '/images/partners/ik.webp'],
        ['no' => '07', 'shortCode' => 'SMKN 46', 'name' => 'SMK Negeri 46 Jakarta', 'scope' => 'Kolaborasi Uji Kompetensi', 'logo' => '/images/partners/smkn-46.webp'],
        ['no' => '08', 'shortCode' => 'SMKN 50', 'name' => 'SMK Negeri 50 Jakarta', 'scope' => 'Kolaborasi Uji Kompetensi', 'logo' => '/images/partners/smkn-50.webp'],
        ['no' => '09', 'shortCode' => 'PPI', 'name' => 'SMK Putra Perdana Indonesia', 'scope' => 'Kolaborasi Uji Kompetensi', 'logo' => '/images/partners/ppi.webp'],
        ['no' => '10', 'shortCode' => 'YPF', 'name' => 'SMK YP Fatahillah 2 Cilegon', 'scope' => 'Kolaborasi Uji Kompetensi', 'logo' => '/images/partners/ypf.webp'],
        ['no' => '11', 'shortCode' => 'JW2', 'name' => 'SMK Jayawisata 2', 'scope' => 'Kolaborasi Uji Kompetensi', 'logo' => '/images/partners/jw2.webp'],
        ['no' => '12', 'shortCode' => 'STEBIS', 'name' => 'Sekolah Tinggi Ekonomi Bisnis Syariah', 'scope' => 'Kolaborasi Uji Kompetensi', 'logo' => '/images/partners/stebis.webp'],
        ['no' => '13', 'shortCode' => 'POLBK', 'name' => 'Politeknik Bhakti Kartini', 'scope' => 'Kolaborasi Uji Kompetensi', 'logo' => '/images/partners/polbk.webp'],
        ['no' => '14', 'shortCode' => 'BGN', 'name' => 'Badan Gizi Nasional', 'scope' => 'Kolaborasi Uji Kompetensi', 'logo' => '/images/partners/bgn.webp'],
    ],

    'personnel' => [
        [
            'id' => 'yulianawati',
            'name' => 'Yulianawati, SE., M.Pd., C.DMP., Gr.',
            'initials' => 'YW',
            'role' => 'Asesor Kompetensi · Pimpinan Lembaga',
            'bio' => 'Guru Kewirausahaan · Ketua BKK · Trainer Digital Marketing · Trainer Manajemen Data · CEO PT Dharma Masagi Indonesia',
            'photo' => '/images/aistudio/yulianawati_84dee95d.jpeg',
            'focal' => '50% 28%',
            'email' => 'yulianawati.yi@gmail.com',
            'instagram' => 'https://instagram.com/yulianawati.m.pd',
        ],
        [
            'id' => 'yusvian',
            'name' => 'Yusvian Prasetia Eri, S.Kom., M.Pd., Gr., C.Tr., C.MT.',
            'initials' => 'YP',
            'role' => 'Master Trainer BNSP · Asesor',
            'bio' => 'Master Trainer BNSP · Trainer Lisensi BNSP · Pendampingan Asesmen SKKNI · Guru Vokasi',
            'photo' => '/images/assessors/yusvian.webp',
            'focal' => '50% 8%',
            'email' => 'yusvian89@gmail.com',
            'instagram' => 'https://instagram.com/yusvian89',
        ],
        [
            'id' => 'suciati',
            'name' => 'Suciati, SE.',
            'initials' => 'SC',
            'role' => 'Asesor Kompetensi',
            'bio' => 'Guru Produktif Akuntansi · Asesor Kompetensi BNSP · Supervisor Finance & Accounting · Administrasi & Pergudangan',
            'photo' => '/images/assessors/suciati.webp',
            'focal' => '50% 48%',
            'email' => 'suciati2913@gmail.com',
            'instagram' => 'https://instagram.com/suciatisaidinah',
        ],
        [
            'id' => 'astri',
            'name' => 'Astri Yenny, SE.',
            'initials' => 'AY',
            'role' => 'Asesor Kompetensi · Trainer Akuntansi',
            'bio' => 'Asesor Kompetensi BNSP · Trainer Akuntansi · Aplikasi Komputer Akuntansi · Asesmen Portofolio & Observasi',
            'photo' => '/images/assessors/astri.webp',
            'focal' => '55% 58%',
            'email' => 'astriyenny09@gmail.com',
            'instagram' => 'https://instagram.com/astriyenny',
        ],
        [
            'id' => 'ajeng',
            'name' => 'Ajeng Ratna Putri, S.Pd., Gr',
            'initials' => 'AR',
            'role' => 'Trainer Vokasi · Bimbingan Konseling',
            'bio' => 'Koordinator BK SMKN 7 Bekasi · Pengurus MGBK Kota Bekasi · Fasilitator Daerah Layanan BK · Pendampingan Kesiswaan',
            'photo' => '/images/aistudio/ajeng_40c30f3d.jpeg',
            'focal' => '46% 30%',
            'email' => 'ajengratnaputri11@gmail.com',
            'instagram' => 'https://instagram.com/a_ratnaputri',
        ],
        [
            'id' => 'ikhsan',
            'name' => 'Khaerul Ikhsan, S.T., Gr',
            'initials' => 'KI',
            'role' => 'Trainer Vokasi · TJKT & Infrastruktur',
            'bio' => 'Guru Produktif TJKT · Kaprodi Desain Komunikasi Visual · Jaringan & Server (MTCNA · MTCRE · Linux) · Database & Web Development · IT Support & Infrastruktur',
            'photo' => '/images/aistudio/ikhsan_ea0736bb.jpeg',
            'focal' => '50% 25%',
            'email' => 'ikhsank047@gmail.com',
            'instagram' => 'https://instagram.com/khrlikhsan25',
        ],
    ],

    'inquiry_topics' => [
        'Pelatihan Kerja TIK',
        'Pelatihan Bisnis & Manajemen',
        'Sertifikasi Kompetensi BNSP',
        'Aplikasi CBT untuk Institusi',
        'Kerja Sama Institusi',
    ],

    // Allowlist IP panel admin (opsional). Kosong = semua IP boleh, dengan
    // autentikasi + kunci akun sebagai pertahanan utama.
    'admin_ip_allowlist' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('ADMIN_IP_ALLOWLIST', ''))
    ))),

    // UID yang dipaksa menjadi Super Admin (otoritas penuh allowlist admin),
    // terpisah dari flag admins.is_super_admin. Isi dipisahkan koma.
    'super_admin_uids' => array_values(array_filter(array_map(
        'trim',
        explode(',', strtolower((string) env('SUPER_ADMIN_UIDS', '')))
    ))),

    // ID contoh yang ditampilkan sebagai tombol "Uji" di halaman verifikasi.
    // SENGAJA kosong secara default: mempublikasikan ID nyata memberi penyerang
    // titik awal yang valid dan membocorkan sertifikat terbaru. Isi hanya dengan
    // sertifikat demo bila memang ingin memamerkan alurnya.
    'verify_samples' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('VERIFY_SAMPLES', ''))
    ))),

    // Masa tenggang hold kursi pendaftaran (menit). Pendaftaran `pending`
    // memegang kursi selama ini; setelah lewat, `registrations:expire-holds`
    // mengembalikannya ke kuota batch. Mencegah kuota terbakar oleh pendaftar
    // anonim beremail palsu.
    'registration_hold_minutes' => (int) env('REGISTRATION_HOLD_MINUTES', 60),

    /*
     * Ambang waktu minimum respons /lupa-password (API & web). Dipakai untuk
     * menyamakan lama respons antara email terdaftar dan email asing supaya
     * tidak bisa dipakai menebak keberadaan akun. Naikkan bila server lambat.
     */
    'forgot_response_floor_ms' => (int) env('FORGOT_RESPONSE_FLOOR_MS', 400),

    /*
     * Anggaran email keluar per hari. Plan Resend: 3.000/bulan, batas keras
     * 100/hari. Default 90 menyisakan ruang untuk email operasional lain.
     * Dipakai App\Support\MailBudget; bila habis, pengiriman dilewati dan UI
     * menyatakan pengiriman tidak tersedia (tidak ada failover ke log).
     */
    'mail_daily_budget' => (int) env('MAIL_DAILY_BUDGET', 90),

    // Batas token API aktif per akun. Setiap login menerbitkan token Sanctum
    // baru dan token lama TIDAK pernah kedaluwarsa sendiri (expiration hanya
    // berlaku bila diset), sehingga akun yang login berulang menumpuk token
    // valid tanpa batas. Yang tertua dicabut otomatis saat melewati batas.
    'max_api_tokens_per_user' => (int) env('MAX_API_TOKENS_PER_USER', 3),

    // Batas pendaftaran aktif (memegang kursi) dari SATU alamat IP pada
    // program+batch yang sama. Hold melindungi dari overbooking, tetapi juga
    // bisa dipakai membakar seluruh kuota: 11 request dari 11 IP mengunci
    // batch 11 kursi selama satu jam. Dengan batas 1 per IP per batch,
    // serangan itu butuh satu IP per kursi — jauh lebih mahal, dan rotasi IP
    // tetap dibatasi limiter per IP 10/jam.
    'max_holds_per_ip_batch' => (int) env('MAX_HOLDS_PER_IP_BATCH', 1),
    // Plafon holds aktif per IP di SEMUA kohort terbuka (TODO100 #29).
    // 0 = nonaktif. Satu IP tak bisa menahan kursi tiap kohort sekaligus.
    'max_holds_per_ip_all' => (int) env('MAX_HOLDS_PER_IP_ALL', 3),

    // Izinkan seeder katalog (Programs/Certificates/Partners) menulis di
    // production (TODO100 #76). Default false: `db:seed` deploy tidak boleh
    // menimpa perubahan katalog yang dibuat admin di panel. Set true HANYA
    // untuk bootstrap server kosong, lalu matikan lagi. AdminSeeder tidak
    // ikut dijaga (idempoten + teraudit, dibutuhkan deploy pertama).
    'allow_prod_seed' => (bool) env('ALLOW_PROD_SEED', false),

    // IP institusi (lab sekolah, kantor) yang berbagi satu alamat publik dan
    // wajar mengirim banyak pendaftaran. Untuk IP ini kuota per-IP dilonggarkan;
    // kuota per email TETAP berlaku sehingga tidak menjadi jalan pintas burn.
    'registration_ip_allowlist' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('REGISTRATION_IP_ALLOWLIST', ''))
    ))),

    'default_inquiry_template' => "Halo Tim Admisi PT Dharma Masagi Indonesia,\n\nNama / Instansi: \nKeperluan: Pelatihan Vokasi / Sertifikasi BNSP / Aplikasi CBT\nSkema yang Diminati: \nPerkiraan Jumlah Peserta: ",
];
