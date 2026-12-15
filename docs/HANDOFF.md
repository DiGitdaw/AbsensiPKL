# Handoff: Absensi DJKI

Terakhir diperbarui: 24 November 2026.

## Login
- Admin: nama/username + password. Nama diingat lewat cookie, login balik cukup password. Ada taut "Ganti".
- Siswa: Nama Lengkap / No HP + password. Nama cocok tanpa spasi dan tanpa peduli huruf besar.
- Password lama yang tersimpan apa adanya tetap bisa dipakai. Password baru (tambah siswa, ubah password) disimpan sebagai hash bcrypt lewat `password_cocok()` dan `password_siap_simpan()` di `config/database.php`.

## Git
- `origin` = https://github.com/DiGitdaw/AbsensiPKL.git (public, branch `main`). Push/pull harian memakai remote ini.
- Repo lama `Fatahsahaja/AbsensiPKL` tidak dipakai lagi.
- Riwayat 8 commit dari sumber awal tetap ada di Git sebagai catatan asal kode (MIT) dan tidak dihapus.
- `.gitignore` menahan `/uploads/bukti/`, `/uploads/profile/`, `/uploads/siswa/` dan file sementara.
- 37 foto contoh lama sudah dihapus; yang tersisa hanya foto admin dan 3 bukti absensi yang masih dirujuk database.

## Tema
- Terang ala dgip.go.id: putih, biru `#2E77BC`, kuning emas, navy `#1F2A44`.
- Overlay `assets/css/theme.css`. Kartu pilihan yang aktif memakai latar solid `#EFF6FF`, bukan transparan.
- Popup `datalist` yang hitam di form tambah sudah diganti select + opsi "Lainnya...". Form edit siswa memakai select yang sama, dengan grup SMK/Mahasiswa dan tanpa duplikat. Filter sekolah di Data Siswa dan Absensi juga pakai select + Lainnya.

## Form Tambah Siswa
- Satu card, bukan card terpisah.
- Urutan: Jenis Pendaftar (SMK/Mahasiswa), **Jumlah Siswa**, lalu data.
- Jumlah 1: field Nama Lengkap. Jumlah lebih dari 1: textarea daftar nama, satu per baris.
- Sekolah dan kelas memakai select + "Lainnya...". Isian sekolah, kelas, jurusan, dan PKL diingat dari penambahan terakhir (`$_SESSION['last_input_siswa']`), jadi tidak perlu mengetik ulang.
- Password satu untuk semua saat tambah massal. Siswa bisa mengganti password sendiri di Profil.
- Foto profil hanya untuk tambah satuan.

## Profil siswa
- NIS dan Email dihapus dari tampilan dan form.
- Jurusan tampil lengkap dengan singkatan, misal `TEKNIK PERAWATAN GEDUNG (TKP)`.
- Ubah password tersedia.

## Kartu sekolah
- Data Absensi: `hadir/total` per sekolah, badge merah untuk pending, klik untuk filter. Maksimal 3 kartu + "Lihat semua sekolah". Kartu memakai parameter `sekolah_pilihan`, sama seperti filter, jadi daftar hanya berisi siswa dari sekolah yang diklik.
- Data Siswa: jumlah siswa PKL per sekolah + "Lihat semua sekolah". Klik kartu memfilter tepat ke sekolah itu.

## Profil admin
- Email diganti No HP. Halaman siswa `siswa/pembimbing/` menampilkan nama, foto, No HP.

## Migration
Sudah diterapkan ke `absensi_siswa`:
1. `2026-11-12_jurusan_varchar.sql`
2. `2026-11-15_siswa_profil.sql`
3. `2026-11-16_siswa_nis_email_nullable.sql`
4. `2026-11-16_pengaturan.sql`
5. `2026-11-18_sekolah.sql`
6. `2026-11-20_admin_no_hp.sql`
7. `2026-11-20_admin_email_nullable.sql`

## Belum dikerjakan
- Approve dari kartu sekolah / badge notifikasi.
- Aktivitas Terkini bisa diklik untuk menyetujui.
- PKL berkelompok dengan hitung laki-laki/perempuan.
- Navigasi angkatan PKL sebelumnya dengan ringkasan riwayat.

## Catatan
- NIS dan Email tidak lagi tampil di Data Siswa, detail/daftar Absensi, maupun Laporan/export. Kolom yang dipakai adalah No HP dan Sekolah.
- Tampilan mobile belum diukur dengan browser nyata.

## Cara lanjut
Baca file ini dulu di sesi baru, lalu sebutkan mau dikerjakan apa.

## Update 28 Nov 2026

Selesai:
- Approve dari kartu sekolah (tombol "Tinjau & setujui" membuka daftar Pending sekolah itu), tombol setujui/tolak per baris, dan "Setujui semua" dengan konfirmasi. API `admin/api/approve_absence.php` kini menerima `ids` (batch, maks 200).
- Aktivitas Terkini di dashboard: pengajuan absensi yang masih Pending punya tombol Setujui/Tolak/Lihat bukti.
- Hitungan laki-laki/perempuan (`jenis_kelamin`) di kartu sekolah (Data Siswa dan Data Absensi) dan total.
- Angkatan PKL: dikelompokkan dari tanggal PKL siswa (tanpa kolom baru). Data Siswa punya navigasi sebelumnya/berikutnya, chip pilih angkatan, dan ringkasan (peserta, sekolah, L/P, kehadiran). Helper ada di `config/database.php` (`angkatan_*`).
- Jadwal PKL di dashboard sekarang hanya mengubah angkatan aktif; angkatan lama tidak ikut tertimpa.
- Mobile: `assets/css/mobile.css` (dimuat di semua halaman). Tabel Absensi, Siswa, Laporan, dan Riwayat jadi kartu di bawah 768px; kartu ringkasan 2 kolom.

Sudah diuji 29 Nov 2026:
- Semua file PHP lolos `php -l`.
- Dashboard, Data Siswa, Absensi (filter Pending), Laporan, Tambah Siswa, dan Profil merespons 200 tanpa warning PHP.
- API approve: action tidak valid ditolak 400; mode batch melewati pengajuan yang sudah diproses; approve tunggal pada data terproses ditolak.
- Data Siswa default menampilkan angkatan terbaru (3 dari 9 siswa di data uji); "Semua angkatan" menampilkan 9.

Catatan:
- Tampilan kartu HP belum dicek visual di perangkat nyata.
- Di tampilan kartu HP, header tabel (urut kolom) disembunyikan sehingga sorting hanya tersedia di desktop.
- Enam halaman sempat memuat Tailwind dua kali; duplikatnya sudah dibuang.

## Update 29 Nov 2026 (kamera)

Masalah: di HP, absensi "Hadir" menampilkan "Browser anda tidak mendukung kamera" walau memakai Chrome. Penyebabnya bukan browser, tetapi `getUserMedia` hanya tersedia di secure context (HTTPS atau `localhost`). Akses lewat `http://192.168.x.x` membuat `navigator.mediaDevices` tidak ada.

Selesai:
- `siswa/dashboard/index.php`: `startCamera()` kini mengecek `window.isSecureContext`.
- Bila kamera langsung tidak tersedia atau gagal (izin ditolak, kamera dipakai aplikasi lain, perangkat tidak punya kamera), muncul fallback **Buka Kamera / Pilih Foto** (`<input type="file" accept="image/*" capture="environment">`).
- Foto fallback dibaca lewat `FileReader`, dikecilkan ke maksimal 1280 px, dikompres JPEG kualitas 0.8, lalu diisi ke `camera_image_data` (format yang sama dengan hasil kamera langsung).
- Kamera langsung tetap dipakai normal di HTTPS/localhost; fallback disembunyikan saat kamera berhasil aktif.
- README menjelaskan perilaku ini.

Sudah diuji:
- `php -l` bersih dan sintaks JS lolos `node --check`.
- Dashboard siswa (login siswa uji) merender fallback tanpa warning PHP.
- Kirim absensi Hadir dengan `camera_image_data` base64 berhasil (data masuk dan file bukti tersimpan). Data siswa uji sudah dihapus lagi.

Belum diuji: pengambilan foto nyata dari kamera HP. Untuk produksi, tetap disarankan HTTPS; fallback hanya jalan pintas untuk HTTP di jaringan lokal.

## Persiapan deploy 29 Nov 2026

- `config/database.local.php.example`: template kredensial hosting. Salin menjadi `config/database.local.php`; file hasil salinan sudah di `.gitignore` sehingga password hosting tidak masuk repo.
- `config/database.php` memuat override lokal itu kalau ada. Tanpa file tersebut, aplikasi tetap memakai `localhost` / `absensi_siswa` seperti biasa.
- `uploads/.htaccess`: mematikan directory listing dan eksekusi PHP di folder unggahan.
- `database/.htaccess`: memblokir unduhan file SQL lewat browser.
- `docs/DEPLOY-INFINITYFREE.md`: panduan lengkap dari daftar akun, upload, database, config, HTTPS, tes fitur, sampai troubleshooting.

Sudah diuji: override `database.local.php` terbaca dan query tetap jalan; tanpa file itu koneksi lokal tetap normal. Deploy ke InfinityFree sendiri belum dijalankan dari sini.

## Hapus credit footer 29 Nov 2026

- Footer `© 2026 | Made with ❤️ by Muhammad Faiz Hidayat` disuntikkan oleh `assets/js/diome.js` (skrip obfuscated dengan `MutationObserver` + `setInterval`, jadi menghapus elemennya saja tidak cukup).
- Skrip itu hanya mendefinisikan helper obfuscator dan `protected_copyright_loaded`; tidak ada fungsi aplikasi lain di dalamnya.
- `<script src=".../assets/js/diome.js">` dihapus dari 12 halaman admin/siswa, lalu file `assets/js/diome.js` dihapus.
- LICENSE tidak diubah: atribusi `Muhammad Faiz Hidayat` dan `Digitdaw` tetap ada.

Sudah diuji di browser lokal: login admin, dashboard (grafik tetap jalan), Data Siswa, dan Laporan tanpa error JS baru dan tanpa teks credit. Semua PHP lolos `php -l`.

## Update 15 Des 2026 (batas jam absen, akun admin, rekap PDF)

Selesai:
- **Batas absen 08:00 + toleransi 10 menit.** Helper baru di `config/database.php`: `jam_absensi_config()`, `absensi_lewat_batas()`, `absensi_is_otomatis()`, `pastikan_terlambat_otomatis()`, `siswa_belum_absen()`. Konstanta penanda `ABSENSI_AUTO_PREFIX` = `Otomatis terlambat`.
- Setelah cutoff (default 08:10), peserta PKL yang belum punya absensi sah langsung dibuatkan baris `Terlambat`, `approval_status = 'Approved'`, `jam_masuk` = jam cutoff, keterangan berawalan `Otomatis terlambat ...`. Penandaan berjalan sekali per hari (`pengaturan.auto_terlambat_terakhir`), Minggu dilewati.
- Dashboard admin: form **Jadwal Absensi Harian** (`pengaturan.jam_absen_batas`, `jam_absen_toleransi`) dan kartu **Belum Hadir Hari Ini** (nama, sekolah, kelas, jam, status, klik ke detail absensi/siswa).
- Dashboard siswa: info cutoff, notis "tercatat Terlambat otomatis", dan form untuk melengkapi baris otomatis. Status Hadir setelah cutoff disimpan sebagai `Terlambat`; kamera tetap wajib untuk kehadiran.
- Export `format=rekap`: PDF A4 landscape per sekolah, nama A-Z, kolom tanggal dari `start_date` sampai `end_date`, maksimal 31 tanggal per tabel, total H/T/S/I/A per siswa dan per sekolah. Tombol **Rekap Sekolah** ada di header Laporan dan tombol floating HP. PDF/Excel detail tidak berubah.
- Akun admin baru: `fajar` (Pak Fajar) dan `rika` (Bu Rika) lewat `database/migrations/2026-12-15_admin_fajar_rika.sql`. Password sementara ada di `docs/SECURITY.md` dan wajib diganti.
- Hardening: `config/.htaccess` menolak akses browser, cookie sesi `HttpOnly` + `SameSite=Lax` + `Secure` otomatis di HTTPS + `use_strict_mode`, serta catatan lengkap di `docs/SECURITY.md` (termasuk batas jujur: akses phpMyAdmin/hosting tetap bisa mengubah data).

Sudah diuji 15 Des 2026:
- Semua 30 file PHP lolos `php -l`.
- `pastikan_terlambat_otomatis()`: insert pertama 1 baris, pemanggilan kedua 0 baris (marker harian), kolom jam/status/approval/keterangan sesuai; data uji dihapus lagi.
- Render dashboard admin, dashboard siswa, dan Laporan di CLI tanpa warning/fatal. Kartu "Belum Hadir" menampilkan baris "Terlambat otomatis"; dashboard siswa menampilkan notis otomatis + form.
- Kirim Hadir setelah cutoff pada baris otomatis: baris ter-update menjadi `Terlambat`, `Pending`, jam masuk terisi, foto bukti tersimpan. Data dan file uji dihapus lagi.
- Export rekap menghasilkan PDF `%PDF-1.7`, 2 halaman untuk periode 34 hari (1 sekolah, 1 siswa); file uji dihapus.
- Login admin baru belum dicoba lewat browser (hash dibuat dengan `password_hash`, dicocokkan lewat `password_cocok()`).

Catatan:
- Rekap mengikuti rentang tanggal di filter Laporan. Untuk satu periode PKL penuh, isi filter dari tanggal mulai sampai selesai.
- Baris otomatis yang dihapus admin tidak dibuat ulang pada hari yang sama. Hari libur selain Minggu belum diotomatiskan.
