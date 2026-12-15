# Keamanan Data Absensi

Catatan ini menjelaskan apa yang sudah dikunci di aplikasi, apa yang **tidak bisa** dikunci, dan kebiasaan yang perlu dijalankan supaya data absensi tidak gampang diubah orang.

## 1. Yang sudah diperketat di aplikasi

- **Password tidak disimpan sebagai teks biasa.** Password baru (tambah siswa, tambah admin, ganti password) disimpan dengan `password_hash()` (bcrypt). Password lama yang masih teks biasa hanya dibaca, tidak ditulis ulang.
- **Semua query memakai prepared statement.** Tidak ada nilai dari form yang ditempel langsung ke SQL, jadi celah SQL injection ditutup.
- **Hapus data wajib POST + login admin.** Endpoint hapus absensi/siswa menolak GET, mengecek sesi admin, dan menulis ke `activity_log`.
- **Cookie sesi dikunci.** `HttpOnly` (tidak bisa dibaca JavaScript), `SameSite=Lax` (tidak ikut terkirim dari situs lain), `Secure` otomatis saat HTTPS, dan `session.use_strict_mode`.
- **Login membuat ID sesi baru.** `session_regenerate_id(true)` dipanggil saat login admin dan siswa, jadi ID sesi lama tidak bisa dipakai ulang.
- **`config/.htaccess` menolak akses browser.** File `config/database.php` dan `config/database.local.php` tidak bisa dibuka lewat URL, hanya bisa di-`include` oleh PHP.
- **`uploads/.htaccess` mematikan daftar file dan eksekusi skrip.** Folder unggahan hanya untuk gambar.
- **`database/.htaccess` memblokir unduhan file `.sql`.** File dump database tidak bisa diambil dari browser.
- **Kredensial hosting tidak masuk Git.** Password database hosting disimpan di `config/database.local.php` yang di-`.gitignore`.
- **Jejak aktivitas.** Setiap pengajuan, persetujuan, penolakan, penghapusan, dan penandaan terlambat otomatis dicatat di tabel `activity_log`.

## 2. Batasan yang harus jujur diterima

Aplikasi **tidak bisa** menjamin data aman dari orang yang punya akses ke hosting atau database. Siapa pun yang bisa login ke panel InfinityFree, phpMyAdmin, FTP, atau file manager dapat:

- mengubah/menghapus baris tabel `absensi` langsung di database,
- mengganti file PHP aplikasi,
- menghapus isi `activity_log` supaya jejaknya hilang,
- mengunduh seluruh database.

Tidak ada kode PHP yang bisa mencegah hal itu, karena orang tersebut punya kunci yang sama dengan aplikasi. Yang bisa dilakukan adalah **membatasi siapa yang punya kunci** dan **menyimpan salinan pembanding**.

## 3. Akun admin

| Username | Nama tampilan | Password sementara |
| --- | --- | --- |
| `admin` | Administrator | (password lama, jangan dibagikan) |
| `fajar` | Pak Fajar | `Fajar#2026` |
| `rika` | Bu Rika | `Rika#2026` |

**Wajib:** Pak Fajar dan Bu Rika mengganti password sementara setelah login pertama lewat menu **Profil**. Password sementara tertulis di repo ini, jadi tidak boleh dipakai permanen.

Akun admin sebaiknya satu orang satu akun. Jangan memakai akun `admin` bersama-sama, karena `activity_log` jadi tidak bisa dipakai untuk menelusuri siapa mengubah apa.

## 4. Checklist pengamanan hosting (dilakukan sekali)

1. Password panel InfinityFree dan email pemilik dibuat unik, panjang, dan tidak dipakai di situs lain. Aktifkan verifikasi dua langkah di email tersebut.
2. Ganti password database hosting, lalu sesuaikan `config/database.local.php`. Jangan pernah menaruh file itu di folder publik selain `config/`.
3. Aktifkan HTTPS (InfinityFree: menu **SSL/TLS** → sertifikat gratis) dan pastikan situs dibuka dengan `https://`.
4. Ganti password ketiga akun admin. Jangan gunakan nama, tanggal lahir, atau kata `admin`.
5. Batasi jumlah orang yang tahu login phpMyAdmin/panel. Kalau akses bersama tidak terhindarkan, minimal catat siapa yang memakainya.
6. Unduh salinan database secara berkala: phpMyAdmin → pilih database → **Export** → SQL. Simpan di luar hosting.
7. Simpan juga salinan `activity_log` setiap bulan. Kalau ada angka yang aneh, salinan lama bisa dipakai sebagai pembanding.
8. Jangan mengunggah file `.sql` atau folder cadangan ke `htdocs`.
9. Kalau ada siswa yang tidak lagi PKL, nonaktifkan/hapus akunnya supaya tidak bisa mengirim absensi.

## 5. Cara memeriksa kalau curiga data diubah

1. Buka **Laporan** dan bandingkan jumlah Hadir/Terlambat dengan kartu di dashboard.
2. Periksa `activity_log` (dashboard admin menampilkan 10 aktivitas terakhir). Baris absensi yang diubah langsung lewat phpMyAdmin tidak punya log baru.
3. Absensi "Terlambat otomatis" selalu punya keterangan berawalan `Otomatis terlambat`. Kalau ada status Terlambat tanpa keterangan itu, artinya siswa yang mengirim sendiri atau data diubah manual.
4. Baris dengan `created_at` kosong atau tidak wajar patut dicurigai, karena aplikasi selalu mengisi `created_at` saat menyimpan.
5. Bandingkan `bukti_foto` di folder `uploads/bukti/` dengan baris absensi. Absensi Hadir tanpa foto hanya mungkin dari input admin.

## 6. Yang perlu diingat soal penandaan otomatis

- Batas absen default **08:00**, toleransi **10 menit**, jadi cutoff **08:10 WIB**. Bisa diubah di dashboard admin (Jadwal Absensi Harian).
- Penandaan otomatis berjalan sekali per hari, saat halaman dashboard admin atau dashboard siswa dibuka setelah cutoff.
- Kalau admin menghapus baris "Otomatis terlambat", baris itu tidak dibuat ulang pada hari yang sama. Ini disengaja.
- Hari Minggu dilewati. Hari libur lain belum diatur otomatis; kalau perlu, admin menghapus barisnya manual.

## 7. Batasan teknis lain

- Tidak ada rate limit login. Kalau ingin lebih kuat, tambahkan pembatasan percobaan login di hosting atau captcha.
- Tidak ada 2FA di dalam aplikasi. 2FA hanya tersedia di akun email/hosting.
- `activity_log` bisa dihapus oleh siapa pun yang punya akses database. Karena itu salinan berkala penting.
