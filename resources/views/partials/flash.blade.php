@if (session('status'))
    <div class="alert" role="status">
        <strong>Tersimpan</strong>
        {{ session('status') }}
    </div>
@endif

@if ($errors->any())
    <div class="alert alert--error" role="alert">
        <strong>Periksa kembali isian berikut</strong>
        <ul style="margin:6px 0 0 18px;padding:0">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif
