# Absensi DJKI

Aplikasi web untuk mengelola kehadiran peserta PKL/magang, baik dari SMK maupun mahasiswa. Pembimbing (admin) mengelola data peserta dan menyetujui absensi, sedangkan peserta mengajukan absensi lewat portal siswa.

Tema antarmuka memakai palet biru `#2E77BC`, emas, dan navy `#1F2A44` dengan latar terang.

## Fitur

### Pembimbing (admin)

- Login dengan nama/username dan password. Nama diingat selama 30 hari, sehingga login berikutnya cukup mengisi password.
- Dashboard dengan ringkasan kehadiran, grafik, kartu **Jadwal PKL** untuk angkatan aktif, dan kartu **Belum Hadir Hari Ini** berisi nama peserta yang belum absen setelah batas jam absen.
- **Jadwal absensi harian** bisa diatur dari dashboard: batas jam masuk (default 08:00) dan toleransi (default 10 menit). Lewat dari batas + toleransi, peserta yang belum absen otomatis dicatat `Terlambat` dan langsung muncul di data absensi.
- Kartu per sekolah menampilkan jumlah hadir/total peserta, jumlah laki-laki/perempuan, dan jumlah pengajuan yang menunggu persetujuan. Maksimal tiga kartu ditampilkan, sisanya lewat tombol "Lihat semua sekolah". Kartu yang punya pengajuan Pending menyediakan tombol "Tinjau & setujui".
- Manajemen data peserta: tambah satuan atau **tambah massal per sekolah** dengan satu password kelompok. Nama sekolah, kelas, jurusan, dan tanggal PKL diingat dari input terakhir.
- **Angkatan PKL** di Data Siswa: peserta dikelompokkan dari tanggal PKL, dengan navigasi angkatan, chip pilih angkatan, dan ringkasan jumlah peserta, sekolah, laki-laki/perempuan, serta persentase kehadiran. Halaman default menampilkan angkatan terbaru; pilih "Semua angkatan" untuk melihat seluruh peserta. Data angkatan lama tetap tersimpan.
- Pilihan jurusan berupa kartu kode (misalnya `RPL`, `TKP`) dengan nama lengkap di bawahnya, plus opsi "Lainnya" untuk input manual.
- Tanggal mulai dan selesai PKL bisa diubah untuk kebutuhan reschedule. Perubahan hanya berlaku untuk angkatan aktif; angkatan sebelumnya tidak ikut berubah.
- Filter sekolah, jenis peserta, kelas, dan jurusan pada halaman Absensi, Data Siswa, dan Laporan.
- Persetujuan atau penolakan pengajuan absensi beserta bukti foto, satu per satu atau massal (maksimal 200 pengajuan sekaligus). Pengajuan Pending juga bisa diproses langsung dari Aktivitas Terkini di dashboard.
- Ekspor laporan ke PDF dan Excel. Tombol **Rekap Sekolah** membuat PDF terpisah berisi tabel per sekolah, nama peserta A-Z, dan kolom tanggal dari hari pertama sampai terakhir pada rentang filter (dipecah maksimal 31 hari per tabel, kertas A4 landscape).
- Profil pembimbing memakai nomor HP sebagai kontak, yang juga tampil di halaman pembimbing portal siswa.
- Log aktivitas seluruh tindakan pengguna.

### Peserta (siswa/mahasiswa)

- Login memakai nama lengkap atau nomor HP dan password yang diberikan pembimbing. Nama tidak peduli spasi dan huruf besar.
- Mengajukan absensi dengan keterangan dan bukti foto.
- Kehadiran setelah batas jam absen + toleransi (default 08:10 WIB) otomatis dicatat sebagai **Terlambat**. Peserta masih bisa mengirim absensi; jam, foto, dan keterangannya lalu masuk sebagai pengajuan yang menunggu persetujuan.
- Jika sampai batas tersebut belum absen, peserta sudah tercatat `Terlambat` oleh sistem dan tinggal melengkapi bukti kehadirannya.
- Absensi "Hadir" memakai kamera langsung bila aplikasi dibuka lewat HTTPS atau `localhost`. Pada koneksi HTTP biasa (misalnya `http://192.168.x.x` di jaringan lokal), browser memblokir kamera langsung, sehingga foto diambil lewat tombol **Buka Kamera / Pilih Foto** dan otomatis dikecilkan sebelum dikirim.
- Melihat riwayat absensi dan status persetujuannya.
- Mengubah nama, foto profil, dan password sendiri. Password kelompok bisa diganti setelah akun pertama dipakai.
- Melihat profil pembimbing beserta nomor HP untuk dihubungi.

### Tampilan HP

- Tabel Data Siswa, Absensi, Laporan, dan Riwayat otomatis berubah menjadi kartu di layar di bawah 768px, dengan kartu ringkasan dua kolom dan tombol yang lebih besar.

## Teknologi

- PHP 8.0+ dengan PDO
- MySQL 8.0
- HTML, CSS, JavaScript, Tailwind CSS (CDN), Font Awesome
- Dompdf untuk PDF dan PhpSpreadsheet untuk Excel

## Instalasi

1. Clone repository ini:

   ```bash
   git clone https://github.com/DiGitdaw/AbsensiPKL.git
   cd AbsensiPKL
   ```

2. Buat database MySQL:

   ```sql
   CREATE DATABASE absensi_siswa;
   ```

3. Import `database/database.sql`. File ini berisi struktur terbaru dan satu akun admin awal, tanpa data peserta.

   ```bash
   mysql -u root absensi_siswa < database/database.sql
   ```

4. Sesuaikan koneksi database. Untuk lokal, edit `config/database.php` (`$db_host`, `$db_name`, `$db_user`, `$db_pass`). Untuk hosting, salin `config/database.local.php.example` menjadi `config/database.local.php` lalu isi kredensial hosting; file itu tidak ikut ke Git.

5. Pastikan folder `uploads/` bisa ditulis oleh web server. Subfolder dibuat otomatis saat ada unggahan.

   ```bash
   mkdir -p uploads/admin uploads/bukti uploads/profile uploads/siswa
   chmod 755 uploads
   ```

6. Buka aplikasi:

   ```
   http://localhost/AbsensiPKL
   ```

Panduan deploy gratis ke InfinityFree (dari daftar akun sampai tes kamera dan export) ada di [`docs/DEPLOY-INFINITYFREE.md`](docs/DEPLOY-INFINITYFREE.md).

## Akun awal

- Admin: username `admin`, password `admin123`, nama `Administrator`, nomor HP `081234567890`.
- Admin tambahan dari migrasi `2026-12-15_admin_fajar_rika.sql`: `fajar` (Pak Fajar) dan `rika` (Bu Rika). Password sementara tercatat di [`docs/SECURITY.md`](docs/SECURITY.md), wajib diganti setelah login pertama.
- Ganti password admin setelah login pertama lewat halaman Profil.
- Akun peserta dibuat oleh pembimbing lewat menu Data Siswa → Tambah Siswa. Tidak ada akun siswa bawaan.

Jika database sudah dibuat dari versi lama, jalankan berkas-berkas di `database/migrations/` secara berurutan untuk menyesuaikan struktur.

## Struktur singkat

```
admin/           halaman pembimbing (dashboard, absensi, siswa, laporan, profil)
siswa/           halaman peserta (dashboard, riwayat, profil, pembimbing)
config/          koneksi database, jurusan, dan helper aplikasi
database/        struktur database dan migrasi
assets/          logo, CSS tema, dan aset default
uploads/         foto unggahan (tidak ikut ke repository)
docs/            catatan pengembangan
```

## Kredit dan lisensi

Bermula dari basis aplikasi absensi siswa open-source berlisensi MIT yang kemudian dirombak besar pada antarmuka, alur login, manajemen peserta, dan fitur PKL. Informasi lisensi asli tetap tercantum di [LICENSE](LICENSE).

Proyek ini didistribusikan di bawah [MIT License](LICENSE).
