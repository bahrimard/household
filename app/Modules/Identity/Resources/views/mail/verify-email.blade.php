<x-mail::layout>
<x-slot:header>
<x-mail::header :url="config('app.url')">
{{ config('app.name') }}
</x-mail::header>
</x-slot:header>

# Verifikasi alamat email

Halo {{ $name }},

Terima kasih sudah mendaftar. Tekan tombol di bawah untuk memverifikasi alamat email Anda dan mulai menggunakan aplikasi.

<x-mail::button :url="$url">
Verifikasi email
</x-mail::button>

Tautan ini berlaku {{ $expireMinutes }} menit. Bila Anda tidak merasa membuat akun, abaikan email ini.

<x-slot:subcopy>
<x-mail::subcopy>
Bila tombol "Verifikasi email" tidak bisa ditekan, salin tautan berikut ke peramban Anda: [{{ $url }}]({{ $url }})
</x-mail::subcopy>
</x-slot:subcopy>

<x-slot:footer>
<x-mail::footer>
© {{ date('Y') }} {{ config('app.name') }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
