# Deploy Absensi DJKI ke InfinityFree

Panduan ini menjelaskan alur lengkap dari nol: daftar akun, upload file, membuat database, menghubungkan aplikasi, sampai tes kamera dan export. Ditulis untuk demo dengan data dummy.

Perkiraan waktu: 30–60 menit, tergantung kecepatan upload dan aktivasi hosting.

---

## 0. Yang perlu disiapkan

- Email aktif (untuk verifikasi).
- Folder project `AbsensiPKL` di komputer.
- FileZilla (disarankan) atau pakai File Manager di panel InfinityFree.
- Password baru untuk admin aplikasi (jangan pakai `admin123`).
- Catatan kredensial: password hosting, password database, dan password admin aplikasi.

Yang **tidak** dibutuhkan: SSH, Composer di server, cron, atau email hosting. Folder `vendor/` sudah ikut di repository.

---

## 1. Daftar akun dan buat hosting

1. Buka [https://www.infinityfree.com](https://www.infinityfree.com), klik **Sign Up**.
2. Isi email dan password, lalu verifikasi email.
3. Login ke **Client Area** ([https://dash.infinityfree.com](https://dash.infinityfree.com)).
4. Klik **Create Account** (atau **New Account**).
5. Pilih **Free Subdomain**, lalu isi nama, misalnya:
   - `absensidjki` + pilihan domain `great-site.net`
   - Hasilnya: `absensidjki.great-site.net`
6. Isi password hosting. Ini password untuk FTP/panel, **bukan** password admin aplikasi.
7. Pilih paket **Free**, lalu klik **Create Account**.
8. Tunggu status akun menjadi **Active**. Biasanya beberapa menit, bisa sampai sekitar satu jam.
9. Klik **Manage** pada akun tersebut untuk masuk ke **Control Panel** (VistaPanel).

Catat informasi berikut dari Client Area / Control Panel:

| Kebutuhan | Contoh | Lokasi di panel |
|---|---|---|
| FTP host | `ftpupload.net` | Client Area → Manage → FTP Details |
| FTP user | `if0_XXXXXXXX` | sama |
| FTP password | password hosting | sama |
| FTP port | `21` | sama |
| Folder web | `htdocs` | File Manager / FTP |
| MySQL host | `sqlXXX.infinityfree.com` | Control Panel → MySQL Databases |
| MySQL user | `if0_XXXXXXXX` | sama |
| MySQL password | password database | sama |
| Nama database | `if0_XXXXXXXX_absensi` | sama |

> MySQL host **bukan** `localhost`. Kalau memakai `localhost`, aplikasi akan gagal konek.

---

## 2. Siapkan file deploy

Upload **isi project**, bukan folder `.git`. Folder `.git` tidak diperlukan dan hanya memperbesar upload.

### Cara A — dari repository (disarankan)

Jalankan di folder project:

```powershell
git archive --format=zip -o ..\absensi-deploy.zip HEAD
```

Hasilnya `absensi-deploy.zip` berisi file yang sudah di-commit, termasuk `vendor/`, tanpa `.git`.

### Cara B — dari folder biasa

1. Copy folder project ke folder baru, misalnya `absensi-deploy`.
2. Hapus folder `.git`.
3. Hapus isi `uploads/bukti`, `uploads/profile`, dan `uploads/siswa` kalau ada foto uji.
4. Zip folder tersebut.

Ukuran normal sekitar 19 MB karena ada `vendor/` (Dompdf dan PhpSpreadsheet untuk export).

---

## 3. Upload ke hosting

### Cara A — FileZilla (disarankan)

1. Buka FileZilla.
2. Isi:
   - Host: `ftpupload.net`
   - Username: `if0_XXXXXXXX`
   - Password: password hosting
   - Port: `21`
3. Klik **Quickconnect**.
4. Masuk ke folder `htdocs`.
5. Upload **isi** `absensi-deploy.zip` yang sudah diekstrak, atau upload zip lalu ekstrak lewat File Manager.
6. Pastikan `index.php` berada langsung di dalam `htdocs`, bukan di `htdocs/Web-Absensi/index.php`.

### Cara B — File Manager

1. Control Panel → **File Manager**.
2. Masuk `htdocs`.
3. Hapus file default seperti `index.html` supaya `index.php` yang dipakai.
4. Upload `absensi-deploy.zip`.
5. Klik kanan file zip → **Extract**.
6. Kalau hasil ekstrak membentuk folder tambahan, pindahkan isinya ke `htdocs`.

Setelah upload, struktur minimal harus seperti ini:

```
htdocs/
  index.php
  admin/
  siswa/
  assets/
  config/
  database/
  docs/
  uploads/
  vendor/
  .gitignore
```

---

## 4. Buat database

1. Control Panel → **MySQL Databases**.
2. Isi nama database, misalnya `absensi`.
3. Klik **Create Database**.
4. Catat:
   - Host: `sqlXXX.infinityfree.com`
   - Database: `if0_XXXXXXXX_absensi`
   - User: `if0_XXXXXXXX`
   - Password: password database

> Jangan pakai nama `absensi_siswa` mentah-mentah. InfinityFree menambahkan prefix `if0_XXXXXXXX_` otomatis.

---

## 5. Import struktur database

1. Di Control Panel, buka **phpMyAdmin**.
2. Pilih database `if0_XXXXXXXX_absensi` di sidebar kiri.
3. Klik tab **Import**.
4. Pilih file `database/database.sql` dari project.
5. Klik **Go / Import**.
6. Pastikan muncul lima tabel:
   - `absensi`
   - `activity_log`
   - `admin`
   - `pengaturan`
   - `siswa`

`database.sql` hanya berisi struktur dan satu akun admin awal. Tidak ada data siswa.

> Kalau import diulang, tabel akan di-drop dan data lama hilang. Export dulu lewat phpMyAdmin kalau sudah ada data.

---

## 6. Hubungkan aplikasi ke database

Jangan edit `config/database.php` untuk kredensial hosting. Gunakan file lokal yang tidak ikut Git:

1. Di File Manager, buka folder `config`.
2. Copy `database.local.php.example` menjadi `database.local.php`.
3. Isi seperti ini:

```php
<?php
$db_host = 'sqlXXX.infinityfree.com';
$db_name = 'if0_XXXXXXXX_absensi';
$db_user = 'if0_XXXXXXXX';
$db_pass = 'password_database_kamu';
```

4. Simpan sebagai **UTF-8 tanpa BOM**. Kalau ada karakter aneh sebelum `<?php`, halaman bisa error "headers already sent".

File `config/database.local.php` sudah masuk `.gitignore`, jadi tidak akan ter-commit kalau nanti project di-push lagi.

Kalau lebih suka edit langsung `config/database.php`, boleh, tapi jangan commit hasilnya ke GitHub.

---

## 7. Tes pertama

1. Buka `https://subdomainmu.great-site.net`.
2. Harus muncul halaman utama Absensi DJKI.
3. Buka `https://subdomainmu.great-site.net/admin/login.php`.
4. Login dengan:
   - Username: `admin`
   - Password: `admin123`
5. Kalau berhasil masuk dashboard, koneksi database sudah benar.

Kalau muncul **Database Connection Failed**:

- Pastikan host `sqlXXX.infinityfree.com`, bukan `localhost`.
- Pastikan nama database memakai prefix `if0_XXXXXXXX_`.
- Pastikan user dan password database benar.
- Pastikan database sudah dibuat, bukan hanya diimpor.

---

## 8. Amankan demo

Lakukan segera setelah login pertama:

1. Buka menu **Profil**.
2. Ganti:
   - Username admin
   - Nama lengkap
   - Nomor HP
   - Foto profil (jangan pakai foto orang nyata)
3. Buka tab **Ganti Password**, isi password lama `admin123`, lalu password baru yang kuat.
4. Logout, lalu login ulang dengan kredensial baru.

Aturan data dummy:

- Nama siswa: nama palsu.
- Nomor HP: nomor palsu, misalnya `080000000001`.
- Foto bukti absensi: foto barang/pemandangan, bukan wajah orang.
- Jangan upload KTP, ijazah, atau dokumen pribadi.
- Ingat: file di `uploads/bukti/` bisa diakses langsung lewat URL kalau tahu namanya.

Folder `uploads/` sudah dilindungi `.htaccess` agar tidak menampilkan daftar file dan tidak menjalankan PHP. Folder `database/` juga diblokir dari akses browser.

---

## 9. HTTPS dan kamera

InfinityFree menyediakan SSL gratis. Untuk subdomain, biasanya HTTPS langsung aktif. Kalau belum:

1. Control Panel → **Free SSL Certificates** (atau **SSL/TLS**).
2. Pilih domain, lalu request certificate.
3. Tunggu sampai status aktif, biasanya beberapa menit.
4. Buka aplikasi dengan `https://`, bukan `http://`.

Kenapa penting:

- Kamera langsung (`getUserMedia`) hanya jalan di HTTPS atau `localhost`.
- Kalau masih HTTP, aplikasi otomatis memakai tombol **Buka Kamera / Pilih Foto** sebagai fallback.
- Di HP, izinkan akses kamera saat browser meminta.

Kalau memakai domain sendiri, arahkan nameserver ke InfinityFree lalu aktifkan SSL manual di panel.

---

## 10. Checklist tes fitur

Lakukan berurutan:

- [ ] Halaman utama terbuka.
- [ ] Login admin berhasil.
- [ ] Profil admin bisa diubah dan password baru bisa dipakai.
- [ ] Tambah satu siswa lewat **Data Siswa → Tambah Siswa**.
- [ ] Tambah beberapa siswa sekaligus (satu batch, satu password).
- [ ] Logout admin, login siswa memakai nama atau No HP.
- [ ] Absensi **Hadir** memakai kamera (HTTPS) atau tombol fallback (HTTP).
- [ ] Foto bukti tersimpan dan bisa dilihat admin.
- [ ] Admin menyetujui pengajuan (satuan dan massal).
- [ ] Filter sekolah dan angkatan di Data Siswa benar.
- [ ] Laporan tampil.
- [ ] Export PDF berhasil.
- [ ] Export Excel berhasil.
- [ ] Tampilan HP tidak berantakan.

Kalau export gagal, lihat bagian troubleshooting.

---

## 11. Update aplikasi nanti

1. Di komputer: `git pull`.
2. Buat zip baru dengan `git archive`.
3. Upload dan timpa file lama, **kecuali**:
   - `config/database.local.php`
   - isi `uploads/`
4. Kalau ada perubahan struktur database, import file migrasi yang relevan lewat phpMyAdmin.

Jangan hapus `config/database.local.php` saat update, atau aplikasi akan kembali mencoba konek ke `localhost`.

---

## 12. Troubleshooting

| Gejala | Kemungkinan penyebab | Solusi |
|---|---|---|
| 403 Forbidden | `index.php` tidak ada di `htdocs`, atau permission salah | Pastikan file ada langsung di `htdocs`; set folder 755 |
| 404 Not Found | File diupload ke folder yang salah | Pindahkan isi ke `htdocs` |
| Database Connection Failed | Host/user/database salah | Pakai `sqlXXX.infinityfree.com` dan nama berprefix `if0_` |
| Halaman putih / 500 | `.htaccess` tidak didukung atau sintaksnya salah | Rename `.htaccess` sementara, cek error log panel |
| Login berhasil tapi balik ke login | Cookie/session bermasalah | Hapus cookie situs, pastikan URL konsisten `https://` |
| Upload foto gagal | Folder tidak writable atau ukuran terlalu besar | Buat `uploads/bukti`, `uploads/profile`, `uploads/siswa`, `uploads/admin`; set 755/775 |
| Export PDF error | Dompdf butuh tulis cache font | Set permission `vendor/dompdf/dompdf/lib/fonts` ke 775 |
| Export Excel error | Ekstensi `zip`/`gd` tidak aktif | Cek **PHP Extensions** di Control Panel |
| Kamera tidak muncul | Bukan HTTPS | Aktifkan SSL atau pakai tombol fallback |
| "Site temporarily unavailable" | Batas hits harian | Tunggu, atau kurangi request berulang |
| Lambat | Free hosting shared | Wajar; jangan dipakai untuk produksi |

Error log biasanya ada di Control Panel → **Error Log** atau **Logs**.

---

## 13. Batasan InfinityFree

- **50.000 hits per hari.** Satu halaman bisa dihitung beberapa hits karena CSS, JS, dan gambar.
- **Tanpa cron, email, dan SSH.** Aplikasi ini tidak membutuhkannya.
- **PHP 8.3/8.4.** Aplikasi terakhir dites di PHP 8.2; kalau muncul deprecation warning, matikan `display_errors`.
- **Shared hosting.** Kadang lambat atau muncul halaman security check.
- **Bukan untuk produksi.** Untuk demo dan portofolio cukup; untuk data asli gunakan hosting berbayar atau VPS.

---

## 14. Ringkasan urutan

1. Daftar InfinityFree → buat akun hosting + subdomain.
2. Catat FTP dan MySQL.
3. `git archive` → upload ke `htdocs`.
4. Buat database → import `database/database.sql`.
5. Buat `config/database.local.php` → isi kredensial.
6. Buka `/admin/login.php` → login `admin` / `admin123`.
7. Ganti username, foto, dan password admin.
8. Aktifkan HTTPS.
9. Tambah siswa dummy → tes absensi, approve, laporan, export.
10. Bagikan URL demo.
