<?php
// Sesi: cookie hanya untuk HTTP, tidak bisa dibaca JavaScript, dan tidak ikut terkirim dari situs lain.
if (session_status() === PHP_SESSION_NONE) {
    $pakai_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $pakai_https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Database configuration (default untuk Laragon / lokal)
$db_host = 'localhost';
$db_name = 'absensi_siswa';
$db_user = 'root';
$db_pass = '';

// Kredensial hosting: salin database.local.php.example menjadi database.local.php.
// File itu tidak ikut ke Git, jadi password hosting tidak pernah masuk repo.
$local_config = __DIR__ . '/database.local.php';
if (file_exists($local_config)) {
    require $local_config;
}

try {
    // Create PDO connection
    $conn = new PDO("mysql:host=$db_host;dbname=$db_name", $db_user, $db_pass);

    // Set error mode to exception
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Set default fetch mode to associative array
    $conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    // Set timezone for database
    $conn->exec("SET time_zone = '+07:00'");
} catch (PDOException $e) {
    // Display connection error
    die("Database Connection Failed: " . $e->getMessage());
}

// Set timezone for PHP
date_default_timezone_set('Asia/Jakarta');

// Application identity
define('APP_NAME', 'Absensi DJKI');
define('APP_SHORT_NAME', 'DJKI');
define('APP_LOGO', 'assets/default/logo-djki.png');

// Render the app logo, falling back to a text mark when the file is absent
function app_logo($prefix = '', $class = 'h-8 w-auto')
{
    if (file_exists(__DIR__ . '/../' . APP_LOGO)) {
        return '<img src="' . $prefix . APP_LOGO . '" alt="' . APP_SHORT_NAME . '" width="225" height="131" class="' . $class . '">';
    }

    return '<span class="' . $class . ' inline-flex items-center justify-center rounded bg-blue-600 px-2 text-[10px] font-bold tracking-wide">' . APP_SHORT_NAME . '</span>';
}

// Password: data lama tersimpan apa adanya, data baru memakai hash bcrypt
function password_cocok($input, $tersimpan)
{
    if (!is_string($tersimpan) || $tersimpan === '') {
        return false;
    }

    if (strpos($tersimpan, '$2y$') === 0 || strpos($tersimpan, '$2a$') === 0 || strpos($tersimpan, '$2b$') === 0) {
        return password_verify((string)$input, $tersimpan);
    }

    return hash_equals($tersimpan, (string)$input);
}

function password_siap_simpan($input)
{
    return password_hash((string)$input, PASSWORD_DEFAULT);
}

// Jurusan suggestions: the base template plus values already used in the database
function jurusan_options($conn)
{
    $base = array_keys(jurusan_map());
    $used = [];

    try {
        $stmt = $conn->query("SELECT DISTINCT jurusan FROM siswa WHERE jurusan IS NOT NULL AND jurusan <> ''");
        $used = $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        $used = [];
    }

    $options = array_values(array_unique(array_merge($base, $used)));
    natcasesort($options);

    return array_values($options);
}

// Daftar kode jurusan dan nama panjangnya
function jurusan_map()
{
    return require __DIR__ . '/jurusan.php';
}

// Nama panjang jurusan, kembali ke kode kalau tidak ada di daftar
function jurusan_label($code)
{
    $map = jurusan_map();
    return $map[$code] ?? $code;
}

// Nama jurusan lengkap dengan singkatannya, misal: Rekayasa Perangkat Lunak (RPL)
function jurusan_display($code)
{
    $label = jurusan_label($code);
    return $label === $code ? $label : $label . ' (' . $code . ')';
}

// Ambil satu nilai pengaturan
function get_pengaturan($conn, $kunci, $default = null)
{
    try {
        $stmt = $conn->prepare("SELECT nilai FROM pengaturan WHERE kunci = :kunci");
        $stmt->execute(['kunci' => $kunci]);
        $nilai = $stmt->fetchColumn();
        return ($nilai !== false && $nilai !== null && $nilai !== '') ? $nilai : $default;
    } catch (PDOException $e) {
        return $default;
    }
}

// Simpan satu nilai pengaturan
function set_pengaturan($conn, $kunci, $nilai)
{
    $sql = "INSERT INTO pengaturan (kunci, nilai) VALUES (:kunci, :nilai)
            ON DUPLICATE KEY UPDATE nilai = VALUES(nilai)";
    $stmt = $conn->prepare($sql);
    $stmt->execute([
        'kunci' => $kunci,
        'nilai' => $nilai !== '' ? $nilai : null
    ]);
}

// ---------------------------------------------------------------------------
// Jadwal absensi harian + penanda terlambat otomatis
// Batas absen jam 08:00 dengan toleransi 10 menit (default).
// Lewat dari batas + toleransi, siswa yang belum absen langsung dicatat
// sebagai Terlambat supaya muncul di data admin tanpa menunggu siswa.
// ---------------------------------------------------------------------------

const ABSENSI_AUTO_PREFIX = 'Otomatis terlambat';

// Batas jam masuk, toleransi, dan waktu cutoff (batas + toleransi) untuk hari ini.
function jam_absensi_config($conn)
{
    $batas = (string)get_pengaturan($conn, 'jam_absen_batas', '08:00');
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $batas)) {
        $batas = '08:00';
    }

    $toleransi = (int)get_pengaturan($conn, 'jam_absen_toleransi', '10');
    if ($toleransi < 0 || $toleransi > 120) {
        $toleransi = 10;
    }

    $cutoff_ts = strtotime(date('Y-m-d') . ' ' . $batas) + ($toleransi * 60);

    return [
        'batas' => $batas,
        'toleransi' => $toleransi,
        'cutoff' => date('H:i', $cutoff_ts),
        'cutoff_detik' => date('H:i:s', $cutoff_ts),
        'lewat' => time() > $cutoff_ts,
    ];
}

// Sudah lewat batas absen (batas + toleransi) atau belum.
function absensi_lewat_batas($conn)
{
    $config = jam_absensi_config($conn);
    return $config['lewat'];
}

// Baris absensi buatan sistem (bukan kiriman siswa).
function absensi_is_otomatis($row)
{
    if (!is_array($row) || ($row['status'] ?? '') !== 'Terlambat') {
        return false;
    }

    return strpos((string)($row['keterangan'] ?? ''), ABSENSI_AUTO_PREFIX) === 0;
}

// Tandai semua peserta PKL yang belum absen hari ini sebagai Terlambat.
// Dijalankan sekali per hari supaya baris yang sengaja dihapus admin tidak dibuat ulang.
function pastikan_terlambat_otomatis($conn, $tanggal = null)
{
    $tanggal = $tanggal ?: date('Y-m-d');

    // Minggu bukan hari PKL.
    if (date('N', strtotime($tanggal)) >= 7) {
        return 0;
    }

    $config = jam_absensi_config($conn);
    if ($tanggal === date('Y-m-d') && !$config['lewat']) {
        return 0;
    }

    if (get_pengaturan($conn, 'auto_terlambat_terakhir', '') === $tanggal) {
        return 0;
    }

    $sql = "INSERT INTO absensi (siswa_id, tanggal, jam_masuk, status, keterangan, approval_status, created_at)
            SELECT s.id, :tanggal, :jam, 'Terlambat', :keterangan, 'Approved', NOW()
            FROM siswa s
            WHERE s.pkl_mulai IS NOT NULL
              AND s.pkl_mulai <= :tanggal_mulai
              AND (s.pkl_selesai IS NULL OR s.pkl_selesai >= :tanggal_selesai)
              AND NOT EXISTS (
                  SELECT 1 FROM absensi a
                  WHERE a.siswa_id = s.id
                    AND a.tanggal = :tanggal_cek
                    AND a.approval_status <> 'Rejected'
              )";

    try {
        // INSERT ... SELECT di MySQL bisa melaporkan rowCount 0, jadi hitung selisih baris otomatis.
        $hitung = $conn->prepare("SELECT COUNT(*) FROM absensi WHERE tanggal = :tanggal AND keterangan LIKE :prefix");
        $hitung->execute(['tanggal' => $tanggal, 'prefix' => ABSENSI_AUTO_PREFIX . '%']);
        $sebelum = (int)$hitung->fetchColumn();

        $stmt = $conn->prepare($sql);
        $stmt->execute([
            'tanggal' => $tanggal,
            'jam' => $config['cutoff_detik'],
            'keterangan' => ABSENSI_AUTO_PREFIX . ' (belum absen sampai ' . $config['cutoff'] . ' WIB)',
            'tanggal_mulai' => $tanggal,
            'tanggal_selesai' => $tanggal,
            'tanggal_cek' => $tanggal,
        ]);

        $hitung->execute(['tanggal' => $tanggal, 'prefix' => ABSENSI_AUTO_PREFIX . '%']);
        $jumlah = max(0, (int)$hitung->fetchColumn() - $sebelum);

        if ($jumlah > 0) {
            try {
                log_activity(
                    'admin',
                    (int)($_SESSION['admin_id'] ?? 0),
                    'absensi',
                    "Sistem menandai {$jumlah} siswa Terlambat otomatis pada " . date('d/m/Y', strtotime($tanggal)),
                    $conn
                );
            } catch (PDOException $e) {
                // Log gagal tidak boleh membatalkan penandaan yang sudah tersimpan.
            }
        }

        set_pengaturan($conn, 'auto_terlambat_terakhir', $tanggal);

        return $jumlah;
    } catch (PDOException $e) {
        return 0;
    }
}

// Peserta PKL yang belum punya absensi sah pada tanggal tertentu.
function siswa_belum_absen($conn, $tanggal = null)
{
    $tanggal = $tanggal ?: date('Y-m-d');

    $sql = "SELECT s.id, s.nama_lengkap, s.kelas, s.jurusan, s.sekolah, s.no_hp
            FROM siswa s
            WHERE s.pkl_mulai IS NOT NULL
              AND s.pkl_mulai <= :tanggal_mulai
              AND (s.pkl_selesai IS NULL OR s.pkl_selesai >= :tanggal_selesai)
              AND NOT EXISTS (
                  SELECT 1 FROM absensi a
                  WHERE a.siswa_id = s.id
                    AND a.tanggal = :tanggal_cek
                    AND a.approval_status <> 'Rejected'
              )
            ORDER BY s.sekolah IS NULL, s.sekolah, s.nama_lengkap";

    try {
        $stmt = $conn->prepare($sql);
        $stmt->execute([
            'tanggal_mulai' => $tanggal,
            'tanggal_selesai' => $tanggal,
            'tanggal_cek' => $tanggal,
        ]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

// Saran kelas: dipisah per jenis, digabung dengan nilai yang sudah dipakai.
// Perbandingan tanpa peduli huruf besar supaya "SEMESTER 5" dan "Semester 5" tidak dobel.
function kelas_options($conn, $jenis = 'smk')
{
    $jenis = $jenis === 'mahasiswa' ? 'mahasiswa' : 'smk';

    $base = $jenis === 'mahasiswa'
        ? ['Semester 1', 'Semester 2', 'Semester 3', 'Semester 4', 'Semester 5', 'Semester 6']
        : ['X', 'XI', 'XII'];

    $used = [];

    try {
        $stmt = $conn->query("SELECT DISTINCT kelas FROM siswa WHERE kelas IS NOT NULL AND kelas <> '' ORDER BY kelas");
        $used = $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        $used = [];
    }

    $options = [];
    $seen = [];

    foreach (array_merge($base, $used) as $kelas) {
        $kelas = trim($kelas);
        if ($kelas === '') {
            continue;
        }

        $semester = stripos($kelas, 'semester') === 0;
        if (($jenis === 'mahasiswa') !== $semester) {
            continue;
        }

        $key = strtolower($kelas);
        if (isset($seen[$key])) {
            continue;
        }

        $seen[$key] = true;
        $options[] = $kelas;
    }

    return $options;
}

// Daftar nama sekolah yang sudah dipakai
function sekolah_options($conn)
{
    try {
        $stmt = $conn->query("SELECT DISTINCT sekolah FROM siswa WHERE sekolah IS NOT NULL AND sekolah <> '' ORDER BY sekolah");
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        return [];
    }
}

// ---------------------------------------------------------------------------
// Angkatan PKL
// Angkatan = kelompok siswa dengan tanggal PKL (mulai, selesai) yang sama.
// Tidak butuh kolom baru; dikelompokkan dari data siswa.
// Kuncinya: "YYYY-MM-DD|YYYY-MM-DD" (selesai boleh kosong) atau "none" (belum dijadwalkan).
// ---------------------------------------------------------------------------

function angkatan_key($mulai, $selesai)
{
    if (empty($mulai)) {
        return 'none';
    }
    return $mulai . '|' . (empty($selesai) ? '' : $selesai);
}

// Potongan SQL (diawali " AND") dan parameternya untuk memfilter siswa per angkatan.
function angkatan_filter($key, $alias = '', $prefix = 'ang')
{
    $a = $alias !== '' ? $alias . '.' : '';

    if ($key === 'none') {
        return [" AND {$a}pkl_mulai IS NULL", []];
    }

    if (preg_match('/^(\d{4}-\d{2}-\d{2})\|(\d{4}-\d{2}-\d{2})?$/', $key, $m)) {
        $sql = " AND {$a}pkl_mulai = :{$prefix}_m";
        $params = [$prefix . '_m' => $m[1]];
        $selesai = $m[2] ?? '';

        if ($selesai !== '') {
            $sql .= " AND {$a}pkl_selesai = :{$prefix}_s";
            $params[$prefix . '_s'] = $selesai;
        } else {
            $sql .= " AND {$a}pkl_selesai IS NULL";
        }

        return [$sql, $params];
    }

    return ['', []];
}

function tanggal_indo($tanggal, $dengan_tahun = true)
{
    if (empty($tanggal)) {
        return '-';
    }

    $bulan = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    $ts = strtotime($tanggal);

    if ($ts === false) {
        return '-';
    }

    return date('j', $ts) . ' ' . $bulan[(int)date('n', $ts)] . ($dengan_tahun ? ' ' . date('Y', $ts) : '');
}

function angkatan_label($mulai, $selesai)
{
    if (empty($mulai)) {
        return 'Belum dijadwalkan';
    }

    if (empty($selesai)) {
        return 'Mulai ' . tanggal_indo($mulai);
    }

    $tahun_sama = date('Y', strtotime($mulai)) === date('Y', strtotime($selesai));
    return tanggal_indo($mulai, !$tahun_sama) . ' - ' . tanggal_indo($selesai);
}

// Semua angkatan, terbaru dulu. Siswa tanpa jadwal digabung jadi satu angkatan "none" di urutan terakhir.
function angkatan_daftar($conn)
{
    try {
        $rows = $conn->query(
            "SELECT pkl_mulai, pkl_selesai, COUNT(*) AS total,
                    SUM(jenis_kelamin = 'L') AS laki, SUM(jenis_kelamin = 'P') AS perempuan
             FROM siswa
             GROUP BY pkl_mulai, pkl_selesai
             ORDER BY pkl_mulai IS NULL, pkl_mulai DESC, pkl_selesai DESC"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }

    $daftar = [];

    foreach ($rows as $r) {
        $key = angkatan_key($r['pkl_mulai'], $r['pkl_selesai']);

        if (!isset($daftar[$key])) {
            $daftar[$key] = [
                'key' => $key,
                'mulai' => $key === 'none' ? null : $r['pkl_mulai'],
                'selesai' => $key === 'none' ? null : $r['pkl_selesai'],
                'total' => 0,
                'laki' => 0,
                'perempuan' => 0,
            ];
        }

        $daftar[$key]['total'] += (int)$r['total'];
        $daftar[$key]['laki'] += (int)$r['laki'];
        $daftar[$key]['perempuan'] += (int)$r['perempuan'];
    }

    return array_values($daftar);
}

// Status angkatan terhadap hari ini: Akan datang / Berlangsung / Selesai
function angkatan_status($mulai, $selesai)
{
    if (empty($mulai)) {
        return '';
    }

    $hari_ini = date('Y-m-d');

    if ($mulai > $hari_ini) {
        return 'Akan datang';
    }

    if (!empty($selesai) && $selesai < $hari_ini) {
        return 'Selesai';
    }

    return 'Berlangsung';
}

// Angkatan aktif = angkatan berjadwal dengan tanggal mulai paling baru. Null jika belum ada yang berjadwal.
function angkatan_aktif($conn)
{
    foreach (angkatan_daftar($conn) as $a) {
        if ($a['key'] !== 'none') {
            return $a;
        }
    }
    return null;
}

// Badge jumlah laki-laki / perempuan (ikon mars / venus)
function gender_badges($laki, $perempuan)
{
    return '<span class="inline-flex items-center gap-1 text-xs font-medium text-blue-700" title="Laki-laki"><i class="fas fa-mars"></i>' . (int)$laki . '</span>'
        . '<span class="inline-flex items-center gap-1 text-xs font-medium text-pink-600" title="Perempuan"><i class="fas fa-venus"></i>' . (int)$perempuan . '</span>';
}

// Function to check if user is logged in as admin
function isAdminLoggedIn()
{
    return isset($_SESSION['admin_id']);
}

// Function to check if user is logged in as student
function isSiswaLoggedIn()
{
    return isset($_SESSION['siswa_id']);
}

// Helper function to sanitize input
function sanitize($data)
{
    return htmlspecialchars(trim($data));
}

// Helper function to generate random string
function random_string($length = 10)
{
    $characters = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $charactersLength = strlen($characters);
    $randomString = '';
    for ($i = 0; $length > $i; $i++) {
        $randomString .= $characters[rand(0, $charactersLength - 1)];
    }
    return $randomString;
}

// Function to log activity (simplified)
function log_activity($user_type, $user_id, $activity_type, $description, $conn)
{
    $sql = "INSERT INTO activity_log (user_type, user_id, activity_type, description) 
            VALUES (:user_type, :user_id, :activity_type, :description)";
    $stmt = $conn->prepare($sql);
    $stmt->execute([
        'user_type' => $user_type,
        'user_id' => $user_id,
        'activity_type' => $activity_type,
        'description' => $description
    ]);
}
