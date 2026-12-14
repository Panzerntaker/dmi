@extends('layouts.site')

@section('title', 'Kebijakan Privasi · PT Dharma Masagi Indonesia')

@section('content')
@php($dmi ??= config('dmi'))
<section class="section section--plain legal-content">
    <div class="wrap">
        <div class="section__head">
            <div class="section__head-copy">
                <span class="mono">Dokumen Resmi</span>
                <h2>Kebijakan Privasi</h2>
                <p>PT. Dharma Masagi Indonesia menghormati privasi pengunjung dan peserta. Halaman ini menjelaskan data apa yang kami proses melalui situs ini, untuk tujuan apa, berapa lama disimpan, serta hak Anda sebagai subjek data — disusun selaras dengan Undang-Undang No. 27 Tahun 2022 tentang Pelindungan Data Pribadi (UU PDP).</p>
            </div>
        </div>

        <div class="legal-stack">
        <div class="panel">
            <h3>Pengendali Data</h3>
            <ul class="detail-list">
                <li><span>PT. Dharma Masagi Indonesia — Jatiasih &amp; Bantargebang, Kota Bekasi.</span></li>
                <li><span>Email resmi: <a href="mailto:{{ $dmi['contact']['email'] }}">{{ $dmi['contact']['email'] }}</a></span></li>
                <li><span>WhatsApp admisi: {{ $dmi['contact']['whatsapp_label'] }} ({{ $dmi['contact']['hours'] }})</span></li>
            </ul>
        </div>

        <div class="panel">
            <h3>Data yang Kami Proses</h3>
            <ul class="detail-list">
                <li><span><strong>Data akun peserta</strong> — nama tampilan Anda, alamat email <code class="inline-code">@gmail.com</code>, dan kata sandi yang tersimpan sebagai hash modern Argon2id (tidak pernah tersimpan dalam bentuk teks asli).</span></li>
                <li><span><strong>Formulir pendaftaran TUK</strong> — nama, email, nomor telepon, dan afiliasi/institusi yang Anda isi saat mendaftar program (nama, email, telepon, dan afiliasi).</span></li>
                <li><span><strong>Formulir pesan masuk</strong> — isi pesan dan data kontak yang Anda kirim melalui halaman Kontak.</span></li>
                <li><span><strong>Data verifikasi sertifikat</strong> — nomor dan nama yang dicari melalui halaman Verifikasi tampil dengan penyamaran sebagian nama sesuai ketentuan UU PDP bila fitur masking aktif; tim admin yang berwenang dapat melihat nama lengkap untuk keperluan verifikasi resmi.</span></li>
                <li><span><strong>Cookie dan log keamanan</strong> — cookie sesi, cookie keamanan CSRF (<code class="inline-code">XSRF-TOKEN</code>), dan cookie ingat-saya bila Anda mencentang &ldquo;ingat saya&rdquo; saat masuk, agar Anda tetap masuk dan formulir terlindungi. Preferensi tema terang/gelap disimpan di penyimpanan lokal peramban Anda (<code class="inline-code">localStorage</code>), tidak meninggalkan perangkat. Kami juga menyimpan log audit/keamanan server untuk pencegahan penyalahgunaan.</span></li>
            </ul>
            <p>Situs ini <strong>tidak</strong> memakai tracker iklan atau analitik pihak ketiga. Tidak ada penawaran data Anda kepada pengiklan.</p>
        </div>

        <div class="panel">
            <h3>Tujuan Pemrosesan</h3>
            <ul class="detail-list">
                <li><span>Membuat dan mengamankan akun peserta, termasuk verifikasi email dan mekanisme anti-bot CAPTCHA.</span></li>
                <li><span>Memproses pendaftaran program, penahanan kursi sementara, dan penerbitan serta verifikasi sertifikat kompetensi.</span></li>
                <li><span>Menjawab pesan melalui formulir kontak dan menyampaikan informasi admisi yang relevan.</span></li>
                <li><span>Menjaga keamanan layanan: pembatasan laju percobaan masuk, perlindungan CSRF, dan pencatatan audit tindakan administratif.</span></li>
            </ul>
        </div>

        <div class="panel">
            <h3>Masa Simpan</h3>
            <p>Data pendaftaran dan sertifikasi disimpan selama diperlukan untuk penyelenggaraan pelatihan kerja, pelaksanaan uji kompetensi oleh LSP, dan pemenuhan kewajiban arsip sertifikasi yang berlaku. Data akun yang tidak lagi diperlukan dapat dihapus sesuai prosedur di bawah. Log audit disimpan paling lama 365 hari, lalu dibersihkan otomatis oleh sistem.</p>
        </div>

        <div class="panel">
            <h3>Hak Anda sebagai Subjek Data</h3>
            <p>Sesuai UU PDP, Anda berhak mengakses, memperbarui, dan meminta koreksi atau penghapusan data pribadi Anda. Anda dapat menghapus akun dan menganonimkan data pendaftaran non-lunas secara mandiri melalui halaman <a href="{{ route('account') }}">Portal Akun</a> (<code class="inline-code">/akun</code>), atau menyampaikan permintaan melalui email resmi <a href="mailto:{{ $dmi['contact']['email'] }}">{{ $dmi['contact']['email'] }}</a> dengan subjek yang jelas. Kami akan memverifikasi identitas pemohon sebelum menindaklanjuti, dan memproses permintaan sepanjang tidak bertentangan dengan kewajiban arsip sertifikasi LSP/BNSP yang wajib disimpan oleh peraturan. Perubahan kebijakan ini akan diumumkan pada halaman ini.</p>
        </div>
        </div>
    </div>
</section>
@endsection
