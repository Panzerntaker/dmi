@extends('layouts.site')

@section('title', 'Syarat & Ketentuan · PT Dharma Masagi Indonesia')

@section('content')
@php($dmi ??= config('dmi'))
<section class="section section--plain">
    <div class="wrap">
        <div class="section__head">
            <div class="section__head-copy">
                <span class="mono">Syarat &amp; Ketentuan</span>
                <h2>Syarat &amp; Ketentuan Layanan</h2>
                <p>Ketentuan ini mengatur penggunaan situs dan layanan PT. Dharma Masagi Indonesia, termasuk pendaftaran program pelatihan kerja dan uji kompetensi sebagai Tempat Uji Kompetensi (TUK) untuk LSP Media Informatika (<span class="mono">BNSP-LSP-2121-ID</span>). Dengan memakai situs ini dan mendaftar program, Anda menyetujui ketentuan berikut.</p>
            </div>
        </div>

        <div class="panel" style="margin-bottom:20px">
            <h3>1. Akun Peserta</h3>
            <ul class="detail-list">
                <li>Pendaftaran program wajib menggunakan akun peserta yang dibuat dengan email <span class="mono">@gmail.com</span> dan kata sandi yang kuat.</li>
                <li>Satu akun digunakan untuk satu identitas; Anda bertanggung jawab menjaga kerahasiaan kata sandi dan seluruh aktivitas dalam akun Anda.</li>
                <li>Formulir pendaftaran dilindungi CAPTCHA (proof-of-work, atau Turnstile bila terkonfigurasi): setiap pengiriman memerlukan tantangan verifikasi yang sah, dan tantangan yang sudah berhasil dipakai tidak dapat digunakan kembali.</li>
                <li>Anda wajib menggunakan nama dan data yang benar sesuai identitas resmi, karena data tersebut tercantum pada administrasi sertifikat.</li>
            </ul>
        </div>

        <div class="panel" style="margin-bottom:20px">
            <h3>2. Pendaftaran dan Penahanan Kursi</h3>
            <ul class="detail-list">
                <li>Pengiriman formulir akan menahan kursi (<em>holding</em>) untuk sementara agar tempat pada batch yang dipilih tidak terisi pihak lain selama proses Anda berjalan.</li>
                <li>Penahanan kursi bersifat sementara dan otomatis dilepas bila masa tunggu melewati batas waktu tanpa penyelesaian pembayaran.</li>
                <li>Status resmi terdaftar (<em>Enrolled</em>) baru berlaku setelah pembayaran terverifikasi dan dikonfirmasi oleh admin DMI; sebelum itu pendaftaran belum menjamin kursi.</li>
                <li>Data pada formulir pendaftaran (nama, email, telepon, dan afiliasi) harus sesuai dengan data akun dan dapat dipertanggungjawabkan.</li>
            </ul>
        </div>

        <div class="panel" style="margin-bottom:20px">
            <h3>3. Jadwal, Batch, dan Perubahan</h3>
            <ul class="detail-list">
                <li>Setiap program dilaksanakan dalam batch terjadwal; kapasitas kursi per batch terbatas dan penahanan kursi mengurangi sisa kuota batch tersebut.</li>
                <li>Perubahan jadwal atau pemindahan batch hanya dapat dilakukan melalui admisi resmi DMI dan tunduk pada ketersediaan kursi batch tujuan.</li>
                <li>Batch dengan label penanda jadwal menyusul tetap dapat menahan kursi holding, namun jadwal pastinya diumumkan kemudian melalui kanal resmi.</li>
            </ul>
        </div>

        <div class="panel" style="margin-bottom:20px">
            <h3>4. Sertifikat dan Verifikasi</h3>
            <ul class="detail-list">
                <li>Sertifikat kompetensi yang diterbitkan melalui LSP dapat diverifikasi keasliannya kapan saja melalui halaman Verifikasi Sertifikat.</li>
                <li>Masa berlaku sertifikat adalah 3 tahun sejak diterbitkan; setelah melewati masa berlaku, status sertifikat tidak lagi aktif.</li>
                <li>Status sertifikat dapat berubah menjadi dicabut apabila ditemukan pelanggaran ketentuan penerbitan atau penyalahgunaan sertifikat.</li>
                <li>Hasil pencarian verifikasi publik menampilkan nama dengan penyamaran sebagian sesuai perlindungan data pribadi bila fitur masking aktif; tim admin yang berwenang dapat melihat nama lengkap untuk keperluan verifikasi resmi.</li>
            </ul>
        </div>

        <div class="panel">
            <h3>5. Penggunaan yang Dilarang &amp; Kontak</h3>
            <ul class="detail-list">
                <li>Dilarang melakukan <em>scraping</em>, enumerasi otomatis, atau pengambilan massal data dari situs ini, termasuk memanen registry sertifikat.</li>
                <li>Dilarang menyalahgunakan akses akun orang lain, mengisi data palsu, dan mengakali mekanisme keamanan (CAPTCHA, pembatasan laju, atau sesi).</li>
                <li>Pelanggaran dapat berakibat pembatalan pendaftaran, penonaktifan akun, atau pencabutan sertifikat.</li>
                <li>Pertanyaan mengenai ketentuan ini dapat disampaikan ke <a href="mailto:{{ $dmi['contact']['email'] }}">{{ $dmi['contact']['email'] }}</a> atau WhatsApp admisi {{ $dmi['contact']['whatsapp_label'] }}.</li>
            </ul>
        </div>
    </div>
</section>
@endsection
