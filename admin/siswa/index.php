<?php
require_once '../../config/database.php';

if (!isset($_SESSION['admin_id'])) {
    header("Location: ../login.php");
    exit();
}

// Default filter values
$kelas_filter = trim($_GET['kelas'] ?? '');
$sekolah_pilihan = $_GET['sekolah_pilihan'] ?? '';
$sekolah_filter = ($sekolah_pilihan === 'lainnya') ? trim($_GET['sekolah_custom'] ?? '') : trim($sekolah_pilihan);
$jurusan_filter = trim($_GET['jurusan'] ?? '');
$jenis_filter = $_GET['jenis'] ?? '';
$search = $_GET['search'] ?? '';

// Angkatan PKL: bila ada lebih dari satu angkatan, default-nya angkatan terbaru.
// Bila hanya satu, tidak ada penyaringan dan widget angkatan disembunyikan.
$angkatan_list = angkatan_daftar($conn);
$ada_banyak_angkatan = count($angkatan_list) > 1;
$angkatan_keys = array_column($angkatan_list, 'key');
$angkatan_param = $_GET['angkatan'] ?? '';

if (!$ada_banyak_angkatan) {
    $angkatan_param = 'semua';
} elseif ($angkatan_param !== 'semua' && !in_array($angkatan_param, $angkatan_keys, true)) {
    $angkatan_param = $angkatan_list[0]['key'];
}

[$ang_sql, $ang_params] = $angkatan_param === 'semua' ? ['', []] : angkatan_filter($angkatan_param);

// Kartu sekolah: jumlah siswa PKL per sekolah beserta laki-laki / perempuan
$sekolah_cards = [];
try {
    $sekolah_stmt = $conn->prepare("SELECT sekolah, COUNT(*) as total, SUM(jenis_kelamin = 'L') AS laki, SUM(jenis_kelamin = 'P') AS perempuan
        FROM siswa WHERE sekolah IS NOT NULL AND sekolah <> ''" . $ang_sql . " GROUP BY sekolah ORDER BY sekolah");
    $sekolah_stmt->execute($ang_params);
    $sekolah_cards = $sekolah_stmt->fetchAll();
} catch (PDOException $e) {
    $sekolah_cards = [];
}

// Total laki-laki / perempuan dan jumlah sekolah pada angkatan yang dipilih
$gender_stmt = $conn->prepare("SELECT SUM(jenis_kelamin = 'L') AS laki, SUM(jenis_kelamin = 'P') AS perempuan,
    COUNT(DISTINCT NULLIF(sekolah, '')) AS jumlah_sekolah FROM siswa WHERE 1=1" . $ang_sql);
$gender_stmt->execute($ang_params);
$gender_total = $gender_stmt->fetch(PDO::FETCH_ASSOC);

// Ringkasan kehadiran angkatan yang dipilih (hanya absensi yang sudah disetujui)
$ringkasan_angkatan = null;
if ($angkatan_param !== 'semua') {
    [$rk_sql, $rk_params] = angkatan_filter($angkatan_param, 's', 'rk');
    $rk_stmt = $conn->prepare("SELECT COUNT(*) AS total, SUM(a.status IN ('Hadir', 'Terlambat')) AS hadir,
        SUM(a.status = 'Sakit') AS sakit, SUM(a.status = 'Izin') AS izin, SUM(a.status = 'Alpha') AS alpha
        FROM absensi a JOIN siswa s ON s.id = a.siswa_id WHERE a.approval_status = 'Approved'" . $rk_sql);
    $rk_stmt->execute($rk_params);
    $ringkasan_angkatan = $rk_stmt->fetch(PDO::FETCH_ASSOC);
}
$lihat_semua_sekolah = isset($_GET['lihat_semua_sekolah']);
$sekolah_tampil = $lihat_semua_sekolah ? $sekolah_cards : array_slice($sekolah_cards, 0, 3);

// Pagination settings
$items_per_page = 10;
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$offset = ($page - 1) * $items_per_page;

// Sorting parameters
$sort_column = $_GET['sort'] ?? 'nama_lengkap';
$sort_order = $_GET['order'] ?? 'ASC';

// Validate sort column to prevent SQL injection
$valid_columns = ['nama_lengkap', 'kelas', 'jurusan', 'created_at'];
$sort_column = in_array($sort_column, $valid_columns) ? $sort_column : 'nama_lengkap';

// Base query for count
$count_sql = "SELECT COUNT(*) as total FROM siswa WHERE 1=1";
$params = [];

// Base query for data
$sql = "SELECT * FROM siswa WHERE 1=1";

// Batasi ke angkatan yang dipilih
$sql .= $ang_sql;
$count_sql .= $ang_sql;
$params = array_merge($params, $ang_params);

// Apply filters
if ($kelas_filter) {
    $sql .= " AND kelas = :kelas";
    $count_sql .= " AND kelas = :kelas";
    $params['kelas'] = $kelas_filter;
}

if ($sekolah_filter !== '') {
    $sql .= " AND sekolah = :sekolah";
    $count_sql .= " AND sekolah = :sekolah";
    $params['sekolah'] = $sekolah_filter;
}

if ($jurusan_filter) {
    $sql .= " AND jurusan = :jurusan";
    $count_sql .= " AND jurusan = :jurusan";
    $params['jurusan'] = $jurusan_filter;
}

if ($jenis_filter !== '' && in_array($jenis_filter, ['smk', 'mahasiswa'], true)) {
    $sql .= " AND jenis = :jenis";
    $count_sql .= " AND jenis = :jenis";
    $params['jenis'] = $jenis_filter;
}

if ($search) {
    $sql .= " AND (nama_lengkap LIKE :search OR no_hp LIKE :search)";
    $count_sql .= " AND (nama_lengkap LIKE :search OR no_hp LIKE :search)";
    $params['search'] = "%$search%";
}

// Add sorting
$sql .= " ORDER BY $sort_column " . ($sort_order === 'ASC' ? 'ASC' : 'DESC');

// Get total count for pagination
$count_stmt = $conn->prepare($count_sql);
foreach ($params as $key => $value) {
    $count_stmt->bindValue(':' . $key, $value);
}
$count_stmt->execute();
$total_items = $count_stmt->fetchColumn();
$total_pages = ceil($total_items / $items_per_page);

// Add pagination
$sql .= " LIMIT :offset, :limit";
$params['offset'] = $offset;
$params['limit'] = $items_per_page;

// Execute query
$stmt = $conn->prepare($sql);

// Bind all parameters except pagination ones
foreach ($params as $key => $value) {
    if ($key != 'offset' && $key != 'limit') {
        $stmt->bindValue(':' . $key, $value);
    }
}

// Bind pagination parameters as integers
$stmt->bindValue(':offset', (int)$offset, PDO::PARAM_INT);
$stmt->bindValue(':limit', (int)$items_per_page, PDO::PARAM_INT);

// Execute the query
$stmt->execute();
$siswa_list = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Count students by class and major
$stats_stmt = $conn->prepare("SELECT COUNT(*) as count, kelas, jurusan
        FROM siswa WHERE 1=1" . $ang_sql . "
        GROUP BY kelas, jurusan
        ORDER BY kelas ASC, jurusan ASC");
$stats_stmt->execute($ang_params);
$stats = $stats_stmt->fetchAll(PDO::FETCH_ASSOC);
$total_students_angkatan = array_sum(array_column($stats, 'count'));

// Helper functions for sorting
function buildSortUrl($column)
{
    $params = $_GET;
    $params['sort'] = $column;
    $order = $_GET['order'] ?? '';
    $params['order'] = (isset($_GET['sort']) && $_GET['sort'] === $column && $order === 'ASC') ? 'DESC' : 'ASC';
    return '?' . http_build_query($params);
}

function getSortIcon($column, $sort_column, $sort_order)
{
    if ($column !== $sort_column) {
        return '<i class="fas fa-sort text-gray-500 opacity-50"></i>';
    }

    return $sort_order === 'ASC'
        ? '<i class="fas fa-sort-up text-blue-600"></i>'
        : '<i class="fas fa-sort-down text-blue-600"></i>';
}

// Helper function to build pagination URLs
function buildPaginationUrl($page)
{
    $params = $_GET;
    $params['page'] = $page;
    return '?' . http_build_query($params);
}

// Check for notification messages
$notification = null;
if (isset($_GET['delete']) && $_GET['delete'] == 'success') {
    $notification = [
        'type' => 'success',
        'message' => 'Data siswa berhasil dihapus'
    ];
} elseif (isset($_GET['delete']) && $_GET['delete'] == 'error') {
    $notification = [
        'type' => 'error',
        'message' => 'Gagal menghapus data siswa: ' . ($_GET['message'] ?? 'Terjadi kesalahan')
    ];
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Data Siswa - Absensi DJKI</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="<?= str_repeat('../', substr_count($_SERVER['PHP_SELF'], '/') - 1) ?>assets/css/theme.css">
    <link rel="stylesheet" href="<?= str_repeat('../', substr_count($_SERVER['PHP_SELF'], '/') - 1) ?>assets/css/mobile.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <style>
        .glass-effect {
            background: #ffffff;
            backdrop-filter: blur(10px);
            border: 1px solid #BFDBFE;
        }

        .menu-active {
            background: linear-gradient(to right, #EFF6FF, #EFF6FF);
            border-left: 4px solid #2E77BC;
        }

        body {
            background: #F5F7FA;
        }

        @keyframes fadeIn {
            from {
                opacity: 0;
                transform: translateY(10px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .animate-fade-in {
            animation: fadeIn 0.3s ease forwards;
        }

        /* Mobile responsive styles */
        .sidebar-transition {
            transition: transform 0.3s ease-in-out;
        }

        .mobile-overlay {
            background-color: rgba(0, 0, 0, 0.5);
            transition: opacity 0.3s ease-in-out;
        }

        /* Hide scrollbar */
        .no-scrollbar::-webkit-scrollbar {
            display: none;
        }

        .no-scrollbar {
            -ms-overflow-style: none;
            scrollbar-width: none;
        }

        /* Responsive table styles */
        .table-container {
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }

        /* Responsive pagination */
        @media (max-width: 640px) {
            .pagination-compact .page-number {
                display: none;
            }

            .pagination-compact .current-page {
                display: inline-flex;
            }
        }
    </style>
</head>

<body class="min-h-screen text-gray-900 bg-fixed">
    <!-- Mobile Overlay - only visible when sidebar is open on mobile -->
    <div id="mobile-overlay" class="fixed inset-0 bg-gray-900/40 z-40 lg:hidden hidden" onclick="toggleSidebar()"></div>

    <!-- Side Navigation -->
    <aside id="sidebar" class="fixed top-0 left-0 h-screen w-64 glass-effect border-r border-blue-100 z-50 sidebar-transition -translate-x-full lg:translate-x-0">
        <div class="flex items-center justify-between p-4 lg:p-6 border-b border-blue-100">
            <div class="flex items-center gap-3">
                <?= app_logo('../../', 'h-8 lg:h-10 w-auto') ?>
                <div>
                    <h1 class="font-semibold text-sm lg:text-base">Absensi DJKI</h1>
                    <p class="text-xs text-gray-700">Sistem Absensi</p>
                </div>
            </div>
            <!-- Close sidebar button - only visible on mobile -->
            <button class="text-gray-700 hover:text-gray-900 lg:hidden" onclick="toggleSidebar()">
                <i class="fas fa-times text-xl"></i>
            </button>
        </div>

        <nav class="p-4 space-y-2 overflow-y-auto no-scrollbar" style="max-height: calc(100vh - 76px);">
            <a href="../dashboard/" class="flex items-center gap-3 text-gray-700 p-3 rounded-lg hover:bg-blue-500/10 transition-colors">
                <i class="fas fa-home"></i>
                <span>Dashboard</span>
            </a>
            <a href="../absensi/" class="flex items-center gap-3 text-gray-700 p-3 rounded-lg hover:bg-blue-500/10 transition-colors">
                <i class="fas fa-calendar-check"></i>
                <span>Absensi</span>
            </a>
            <a href="index.php" class="flex items-center gap-3 text-gray-900 p-3 rounded-lg menu-active">
                <i class="fas fa-users text-blue-600"></i>
                <span>Data Siswa</span>
            </a>
            <a href="../laporan/" class="flex items-center gap-3 text-gray-700 p-3 rounded-lg hover:bg-blue-500/10 transition-colors">
                <i class="fas fa-file-alt"></i>
                <span>Laporan</span>
            </a>
            <a href="../profil/" class="flex items-center gap-3 text-gray-700 p-3 rounded-lg hover:bg-blue-500/10 transition-colors">
                <i class="fas fa-user-cog"></i>
                <span>Profil</span>
            </a>
            <a href="../logout.php" class="flex items-center gap-3 text-gray-700 p-3 rounded-lg hover:bg-red-500/10 hover:text-red-500 transition-colors mt-10">
                <i class="fas fa-sign-out-alt"></i>
                <span>Logout</span>
            </a>
        </nav>
    </aside>

    <!-- Main Content -->
    <main class="lg:ml-64 min-h-screen bg-gradient-to-br from-white to-gray-50 transition-all duration-300">
        <!-- Mobile Header -->
        <div class="lg:hidden bg-white/80 backdrop-blur-lg sticky top-0 z-30 px-4 py-3 flex items-center justify-between border-b border-blue-100">
            <div class="flex items-center gap-3">
                <button onclick="toggleSidebar()" class="text-gray-900 p-2 -ml-2 rounded-lg hover:bg-gray-50" aria-label="Menu">
                    <i class="fas fa-bars text-lg"></i>
                </button>
                <?= app_logo('../../', 'h-8 w-auto') ?>
            </div>
            <div class="flex items-center gap-3">
                <span id="current-time-mobile" class="text-sm font-medium hidden sm:block"></span>
                <?php
                // Use admin photo from session if available
                $photo_path = $_SESSION['admin_photo'] ?? 'assets/default/avatar.png';
                ?>
                <img src="../../<?= $photo_path ?>" alt="Profile" class="h-8 w-8 rounded-full object-cover border border-blue-300">
            </div>
        </div>

        <div class="p-4 lg:p-8">
            <div class="max-w-7xl mx-auto">
                <!-- Notification alert (if exists) -->
                <?php if ($notification): ?>
                    <div class="mb-6 animate-fade-in <?= $notification['type'] === 'success' ? 'bg-green-500/10 border-green-500/30 text-green-500' : 'bg-red-500/10 border-red-500/30 text-red-500' ?> rounded-lg p-4 border flex items-center">
                        <i class="fas <?= $notification['type'] === 'success' ? 'fa-check-circle' : 'fa-exclamation-circle' ?> mr-3"></i>
                        <p class="text-sm"><?= htmlspecialchars($notification['message']) ?></p>
                        <button class="ml-auto text-gray-700 hover:text-gray-700" onclick="this.parentElement.remove()">
                            <i class="fas fa-times"></i>
                        </button>
                    </div>
                <?php endif; ?>

                <!-- Header - Made responsive -->
                <header class="flex flex-wrap justify-between items-center mb-6 gap-4">
                    <div>
                        <h1 class="text-xl md:text-2xl font-bold">Data Siswa</h1>
                        <p class="text-gray-700 text-sm md:text-base">Kelola data siswa Absensi DJKI</p>
                    </div>
                    <div class="hidden sm:block">
                        <a href="add.php" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 rounded-lg flex items-center gap-2 text-sm font-medium transition-colors">
                            <i class="fas fa-user-plus"></i> Tambah Siswa
                        </a>
                    </div>
                </header>

                <?php if (!empty($_GET['ditambahkan'])): ?>
                    <div class="bg-green-500/10 border border-green-500/30 text-green-700 rounded-lg p-4 mb-6 flex items-start">
                        <i class="fas fa-check-circle mt-0.5 mr-3"></i>
                        <p class="text-sm"><?= (int)$_GET['ditambahkan'] ?> siswa berhasil ditambahkan.</p>
                    </div>
                <?php endif; ?>

                <?php if ($ada_banyak_angkatan): ?>
                    <?php
                    $idx_angkatan = array_search($angkatan_param, $angkatan_keys, true);
                    $angkatan_terpilih = $idx_angkatan !== false ? $angkatan_list[$idx_angkatan] : null;
                    $angkatan_lebih_baru = ($idx_angkatan !== false && $idx_angkatan > 0) ? $angkatan_list[$idx_angkatan - 1] : null;
                    $angkatan_lebih_lama = ($idx_angkatan !== false && $idx_angkatan < count($angkatan_list) - 1) ? $angkatan_list[$idx_angkatan + 1] : null;
                    ?>
                    <!-- Angkatan PKL: navigasi angkatan dan ringkasan riwayat -->
                    <div class="glass-effect rounded-xl p-4 md:p-5 mb-6" id="angkatanCard">
                        <div class="flex items-center justify-between gap-2">
                            <?php if ($angkatan_lebih_lama): ?>
                                <a href="index.php?<?= http_build_query(['angkatan' => $angkatan_lebih_lama['key']]) ?>"
                                    class="h-10 w-10 shrink-0 rounded-lg bg-blue-50 text-blue-600 hover:bg-blue-100 flex items-center justify-center"
                                    title="Angkatan sebelumnya" aria-label="Angkatan sebelumnya">
                                    <i class="fas fa-chevron-left"></i>
                                </a>
                            <?php else: ?>
                                <span class="h-10 w-10 shrink-0 rounded-lg bg-gray-50 text-gray-300 flex items-center justify-center"><i class="fas fa-chevron-left"></i></span>
                            <?php endif; ?>

                            <div class="text-center min-w-0">
                                <p class="text-xs text-gray-500">Angkatan PKL</p>
                                <?php if ($angkatan_terpilih): ?>
                                    <p class="font-semibold leading-snug"><?= htmlspecialchars(angkatan_label($angkatan_terpilih['mulai'], $angkatan_terpilih['selesai'])) ?></p>
                                    <?php $status_angkatan = angkatan_status($angkatan_terpilih['mulai'], $angkatan_terpilih['selesai']); ?>
                                    <?php if ($status_angkatan !== ''): ?>
                                        <span class="inline-block mt-1 px-2 py-0.5 rounded-full text-xs <?= $status_angkatan === 'Berlangsung' ? 'bg-green-100 text-green-700' : ($status_angkatan === 'Selesai' ? 'bg-gray-100 text-gray-600' : 'bg-blue-100 text-blue-700') ?>">
                                            <?= $status_angkatan ?>
                                        </span>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <p class="font-semibold">Semua angkatan</p>
                                <?php endif; ?>
                            </div>

                            <?php if ($angkatan_lebih_baru): ?>
                                <a href="index.php?<?= http_build_query(['angkatan' => $angkatan_lebih_baru['key']]) ?>"
                                    class="h-10 w-10 shrink-0 rounded-lg bg-blue-50 text-blue-600 hover:bg-blue-100 flex items-center justify-center"
                                    title="Angkatan berikutnya" aria-label="Angkatan berikutnya">
                                    <i class="fas fa-chevron-right"></i>
                                </a>
                            <?php else: ?>
                                <span class="h-10 w-10 shrink-0 rounded-lg bg-gray-50 text-gray-300 flex items-center justify-center"><i class="fas fa-chevron-right"></i></span>
                            <?php endif; ?>
                        </div>

                        <!-- Ringkasan angkatan -->
                        <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mt-4 text-sm angkatan-summary">
                            <div class="rounded-lg bg-gray-50 p-3">
                                <p class="text-xs text-gray-500">Peserta</p>
                                <p class="text-lg font-bold"><?= (int)$total_students_angkatan ?></p>
                            </div>
                            <div class="rounded-lg bg-gray-50 p-3">
                                <p class="text-xs text-gray-500">Sekolah/Kampus</p>
                                <p class="text-lg font-bold"><?= (int)($gender_total['jumlah_sekolah'] ?? 0) ?></p>
                            </div>
                            <div class="rounded-lg bg-gray-50 p-3">
                                <p class="text-xs text-gray-500">Laki-laki / Perempuan</p>
                                <p class="mt-1 flex items-center gap-3"><?= gender_badges($gender_total['laki'] ?? 0, $gender_total['perempuan'] ?? 0) ?></p>
                            </div>
                            <div class="rounded-lg bg-gray-50 p-3">
                                <p class="text-xs text-gray-500">Kehadiran (disetujui)</p>
                                <?php if ($ringkasan_angkatan && (int)$ringkasan_angkatan['total'] > 0): ?>
                                    <?php $persen_hadir = (int)round(((int)$ringkasan_angkatan['hadir'] / (int)$ringkasan_angkatan['total']) * 100); ?>
                                    <p class="text-lg font-bold"><?= $persen_hadir ?>%</p>
                                    <p class="text-xs text-gray-500">Sakit <?= (int)$ringkasan_angkatan['sakit'] ?> &middot; Izin <?= (int)$ringkasan_angkatan['izin'] ?> &middot; Alpha <?= (int)$ringkasan_angkatan['alpha'] ?></p>
                                <?php else: ?>
                                    <p class="text-sm text-gray-500 mt-1"><?= $ringkasan_angkatan === null ? 'Pilih satu angkatan' : 'Belum ada data' ?></p>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Pilih angkatan langsung (geser ke samping di HP) -->
                        <div class="mt-4 flex gap-2 overflow-x-auto no-scrollbar pb-1 angkatan-chips">
                            <?php foreach ($angkatan_list as $ang): ?>
                                <?php $aktif_chip = $ang['key'] === $angkatan_param; ?>
                                <a href="index.php?<?= http_build_query(['angkatan' => $ang['key']]) ?>"
                                    class="shrink-0 px-3 py-1.5 rounded-full text-xs border transition-colors <?= $aktif_chip ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-700 border-gray-200 hover:border-blue-400' ?>">
                                    <?= htmlspecialchars(angkatan_label($ang['mulai'], $ang['selesai'])) ?> (<?= (int)$ang['total'] ?>)
                                </a>
                            <?php endforeach; ?>
                            <a href="index.php?angkatan=semua"
                                class="shrink-0 px-3 py-1.5 rounded-full text-xs border transition-colors <?= $angkatan_param === 'semua' ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-700 border-gray-200 hover:border-blue-400' ?>">
                                Semua angkatan
                            </a>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Ringkasan total dan kartu sekolah -->
                <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-6 stat-grid-sm">
                    <?php
                    $total_students = 0;
                    foreach ($stats as $stat) {
                        $total_students += $stat['count'];
                    }
                    ?>

                    <!-- Total Students -->
                    <div class="glass-effect rounded-lg p-4 flex items-center">
                        <div class="h-10 w-10 rounded-lg bg-blue-500/10 flex items-center justify-center mr-3 shrink-0">
                            <i class="fas fa-users text-blue-600"></i>
                        </div>
                        <div>
                            <p class="text-xs text-gray-700">Total Siswa</p>
                            <p class="text-xl font-bold"><?= $total_students ?></p>
                            <p class="mt-1 flex items-center gap-3"><?= gender_badges($gender_total['laki'] ?? 0, $gender_total['perempuan'] ?? 0) ?></p>
                        </div>
                    </div>

                    <?php foreach ($sekolah_tampil as $s): ?>
                        <?php $sekolah_aktif = $sekolah_filter !== '' && $sekolah_filter === $s['sekolah']; ?>
                        <a href="index.php?sekolah_pilihan=<?= urlencode($s['sekolah']) ?>&angkatan=<?= urlencode($angkatan_param) ?>"
                            class="glass-effect rounded-lg p-4 hover:border-blue-500 transition-colors <?= $sekolah_aktif ? 'border-blue-500 ring-1 ring-blue-500' : '' ?>">
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <p class="text-xs text-gray-700 truncate" title="<?= htmlspecialchars($s['sekolah']) ?>"><?= htmlspecialchars($s['sekolah']) ?></p>
                                    <p class="text-xl font-bold mt-1"><?= (int)$s['total'] ?> <span class="text-xs font-normal text-gray-500">siswa</span></p>
                                    <p class="mt-1 flex items-center gap-3"><?= gender_badges($s['laki'], $s['perempuan']) ?></p>
                                </div>
                                <span class="h-10 w-10 shrink-0 rounded-lg bg-blue-50 text-blue-600 flex items-center justify-center">
                                    <i class="fas fa-school"></i>
                                </span>
                            </div>
                        </a>
                    <?php endforeach; ?>

                    <?php if (!$lihat_semua_sekolah && count($sekolah_cards) > 3): ?>
                        <a href="index.php?lihat_semua_sekolah=1&angkatan=<?= urlencode($angkatan_param) ?>"
                            class="glass-effect rounded-lg p-4 flex items-center gap-3 hover:border-blue-500 transition-colors">
                            <span class="h-10 w-10 shrink-0 rounded-lg bg-blue-50 text-blue-600 flex items-center justify-center">
                                <i class="fas fa-layer-group"></i>
                            </span>
                            <span class="min-w-0">
                                <span class="block text-sm font-medium">Lihat semua sekolah</span>
                                <span class="block text-xs text-gray-500">Total <?= count($sekolah_cards) ?> sekolah</span>
                            </span>
                        </a>
                    <?php elseif ($lihat_semua_sekolah): ?>
                        <a href="index.php?angkatan=<?= urlencode($angkatan_param) ?>"
                            class="glass-effect rounded-lg p-4 flex items-center gap-3 hover:border-blue-500 transition-colors">
                            <span class="h-10 w-10 shrink-0 rounded-lg bg-blue-50 text-blue-600 flex items-center justify-center">
                                <i class="fas fa-times"></i>
                            </span>
                            <span class="block text-sm font-medium">Tutup daftar sekolah</span>
                        </a>
                    <?php endif; ?>
                </div>

                <!-- Filter & Search - Made responsive -->
                <div class="glass-effect rounded-xl p-4 md:p-6 mb-6">
                    <div class="flex flex-wrap justify-between items-center mb-4">
                        <h3 class="font-medium text-lg mb-2 md:mb-0">Filter & Pencarian</h3>
                        <?php if (isset($_GET['search']) || isset($_GET['kelas']) || isset($_GET['sekolah_pilihan']) || isset($_GET['sekolah_custom']) || isset($_GET['jurusan']) || isset($_GET['jenis'])): ?>
                            <a href="index.php" class="text-sm flex items-center gap-1 text-blue-600 hover:text-blue-600">
                                <i class="fas fa-times-circle"></i> Reset Filter
                            </a>
                        <?php endif; ?>
                    </div>

                    <form method="GET" id="filterForm">
                        <!-- Preserve sort parameters -->
                        <input type="hidden" name="sort" value="<?= $sort_column ?>">
                        <input type="hidden" name="order" value="<?= $sort_order ?>">
                        <input type="hidden" name="angkatan" value="<?= htmlspecialchars($angkatan_param) ?>">

                        <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-x-6 gap-y-4">
                            <div>
                                <label class="text-xs text-gray-700 block mb-1">Kelas</label>
                                <div class="relative">
                                    <input type="text" name="kelas" list="kelas-options" value="<?= htmlspecialchars($kelas_filter) ?>"
                                        placeholder="Semua Kelas" autocomplete="off"
                                        class="w-full bg-gray-50 border border-gray-200 rounded-lg px-3 py-2.5 text-sm text-gray-900 focus:outline-none focus:border-blue-500">
                                    <datalist id="kelas-options">
                                        <?php foreach (array_merge(kelas_options($conn, 'smk'), kelas_options($conn, 'mahasiswa')) as $option): ?>
                                            <option value="<?= htmlspecialchars($option) ?>"></option>
                                        <?php endforeach; ?>
                                    </datalist>
                                    <?php if ($kelas_filter): ?>
                                        <button type="button" onclick="clearField('kelas')" class="absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 hover:text-gray-700">
                                            <i class="fas fa-times-circle"></i>
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div>
                                <label class="text-xs text-gray-700 block mb-1">Sekolah</label>
                                <div class="relative">
                                    <select name="sekolah_pilihan" onchange="this.nextElementSibling.classList.toggle('hidden', this.value !== 'lainnya')" class="w-full bg-gray-50 border border-gray-200 rounded-lg px-3 py-2.5 text-sm text-gray-900 focus:outline-none focus:border-blue-500">
                                        <option value="">Semua Sekolah</option>
                                        <?php foreach (sekolah_options($conn) as $option): ?>
                                            <option value="<?= htmlspecialchars($option) ?>" <?= $sekolah_filter === $option ? 'selected' : '' ?>><?= htmlspecialchars($option) ?></option>
                                        <?php endforeach; ?>
                                        <option value="lainnya" <?= ($sekolah_filter !== '' && !in_array($sekolah_filter, sekolah_options($conn), true)) ? 'selected' : '' ?>>Lainnya...</option>
                                    </select>
                                    <input type="text" name="sekolah_custom" value="<?= ($sekolah_filter !== '' && !in_array($sekolah_filter, sekolah_options($conn), true)) ? htmlspecialchars($sekolah_filter) : '' ?>"
                                        placeholder="Ketik sekolah" class="mt-2 w-full bg-gray-50 border border-gray-200 rounded-lg px-3 py-2.5 text-sm text-gray-900 focus:outline-none focus:border-blue-500 <?= $sekolah_filter !== '' ? '' : 'hidden' ?>">
                                </div>
                            </div>

                            <div>
                                <label class="text-xs text-gray-700 block mb-1">Jurusan</label>
                                <div class="relative">
                                    <input type="text" name="jurusan" list="jurusan-options" value="<?= htmlspecialchars($jurusan_filter) ?>"
                                        placeholder="Semua Jurusan" autocomplete="off"
                                        class="w-full bg-gray-50 border border-gray-200 rounded-lg px-3 py-2.5 text-sm text-gray-900 focus:outline-none focus:border-blue-500">
                                    <datalist id="jurusan-options">
                                        <?php foreach (jurusan_options($conn) as $option): ?>
                                            <option value="<?= htmlspecialchars($option) ?>"></option>
                                        <?php endforeach; ?>
                                    </datalist>
                                    <?php if ($jurusan_filter): ?>
                                        <button type="button" onclick="clearField('jurusan')" class="absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 hover:text-gray-700">
                                            <i class="fas fa-times-circle"></i>
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div>
                                <label class="text-xs text-gray-700 block mb-1">Jenis</label>
                                <select name="jenis" class="w-full bg-gray-50 border border-gray-200 rounded-lg px-3 py-2.5 text-sm text-gray-900 focus:outline-none focus:border-blue-500">
                                    <option value="">Semua Jenis</option>
                                    <option value="smk" <?= $jenis_filter === 'smk' ? 'selected' : '' ?>>SMK</option>
                                    <option value="mahasiswa" <?= $jenis_filter === 'mahasiswa' ? 'selected' : '' ?>>Mahasiswa</option>
                                </select>
                            </div>

                            <div>
                                <label class="text-xs text-gray-700 block mb-1">Pencarian</label>
                                <div class="relative">
                                    <input type="text" name="search" value="<?= htmlspecialchars($search) ?>"
                                        placeholder="Nama atau No HP..."
                                        class="w-full bg-gray-50 border border-gray-200 rounded-lg pl-9 pr-9 py-2.5 text-sm text-gray-900 focus:outline-none focus:border-blue-500">
                                    <i class="fas fa-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-500"></i>
                                    <?php if ($search): ?>
                                        <button type="button" onclick="clearField('search')" class="absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 hover:text-gray-700">
                                            <i class="fas fa-times-circle"></i>
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <div class="mt-6 flex justify-end">
                            <button type="submit" class="px-5 py-2.5 bg-blue-600 hover:bg-blue-700 text-white rounded-lg transition-colors text-sm">
                                <i class="fas fa-filter mr-2"></i>Terapkan Filter
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Data Table - Made responsive with horizontal scroll -->
                <div class="glass-effect rounded-xl overflow-hidden">
                    <?php if (count($siswa_list) > 0): ?>
                        <div class="overflow-x-auto table-container">
                            <table class="w-full whitespace-nowrap table-stack">
                                <thead>
                                    <tr class="bg-gray-50 text-gray-700 text-left">
                                        <th class="px-6 py-3 text-xs font-medium">
                                            <a href="<?= buildSortUrl('nama_lengkap') ?>" class="flex items-center gap-1 hover:text-gray-900">
                                                Nama
                                                <?php echo getSortIcon('nama_lengkap', $sort_column, $sort_order); ?>
                                            </a>
                                        </th>
                                        <th class="px-6 py-3 text-xs font-medium">
                                            <a href="<?= buildSortUrl('kelas') ?>" class="flex items-center gap-1 hover:text-gray-900">
                                                Kelas
                                                <?php echo getSortIcon('kelas', $sort_column, $sort_order); ?>
                                            </a>
                                        </th>
                                        <th class="px-6 py-3 text-xs font-medium hidden md:table-cell">Sekolah</th>
                                        <th class="px-6 py-3 text-xs font-medium">
                                            <a href="<?= buildSortUrl('jurusan') ?>" class="flex items-center gap-1 hover:text-gray-900">
                                                Jurusan
                                                <?php echo getSortIcon('jurusan', $sort_column, $sort_order); ?>
                                            </a>
                                        </th>
                                        <th class="px-6 py-3 text-xs font-medium text-center">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-200">
                                    <?php foreach ($siswa_list as $siswa): ?>
                                        <tr class="hover:bg-blue-50 transition-colors animate-fade-in">
                                            <td class="px-6 py-4 td-title" data-label="Nama">
                                                <div class="flex items-center">
                                                    <img src="../../<?= $siswa['foto_profil'] ?: 'assets/default/avatar.png' ?>"
                                                        alt="<?= htmlspecialchars($siswa['nama_lengkap']) ?>"
                                                        class="w-8 h-8 rounded-full object-cover mr-3">
                                                    <span><?= htmlspecialchars($siswa['nama_lengkap']) ?></span>
                                                </div>
                                            </td>
                                            <td class="px-6 py-4" data-label="Kelas"><?= $siswa['kelas'] ?></td>
                                            <td class="px-6 py-4 hidden md:table-cell" data-label="Sekolah"><?= htmlspecialchars($siswa['sekolah'] ?? '') ?></td>
                                            <td class="px-6 py-4" data-label="Jurusan"><?= htmlspecialchars(jurusan_label($siswa['jurusan'])) ?></td>
                                            <td class="px-6 py-4 td-actions" data-label="Aksi">
                                                <div class="flex justify-center space-x-2">
                                                    <a href="detail.php?id=<?= $siswa['id'] ?>"
                                                        class="text-blue-600 hover:text-blue-700 p-1.5 rounded-full hover:bg-blue-500/10"
                                                        title="Detail">
                                                        <i class="fas fa-eye"></i>
                                                    </a>
                                                    <a href="edit.php?id=<?= $siswa['id'] ?>"
                                                        class="text-blue-600 hover:text-blue-600 p-1.5 rounded-full hover:bg-blue-500/10"
                                                        title="Edit">
                                                        <i class="fas fa-edit"></i>
                                                    </a>
                                                    <button onclick="confirmDelete(<?= $siswa['id'] ?>)"
                                                        class="text-red-400 hover:text-red-300 p-1.5 rounded-full hover:bg-red-500/10"
                                                        title="Hapus">
                                                        <i class="fas fa-trash"></i>
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <!-- Responsive Pagination -->
                        <div class="p-4 border-t border-gray-200 flex flex-col sm:flex-row justify-between items-center gap-4">
                            <p class="text-sm text-gray-700 order-2 sm:order-1">
                                Menampilkan <?= min($offset + 1, $total_items) ?> - <?= min($offset + $items_per_page, $total_items) ?> dari <?= $total_items ?> data
                            </p>
                            <div class="flex space-x-1 order-1 sm:order-2 pagination-compact">
                                <?php if ($page > 1): ?>
                                    <a href="<?= buildPaginationUrl(1) ?>" class="px-2 sm:px-3 py-1.5 bg-gray-50 rounded hover:bg-gray-100 text-sm flex items-center justify-center min-w-[32px]">
                                        <i class="fas fa-angle-double-left"></i>
                                    </a>
                                    <a href="<?= buildPaginationUrl($page - 1) ?>" class="px-2 sm:px-3 py-1.5 bg-gray-50 rounded hover:bg-gray-100 text-sm flex items-center justify-center min-w-[32px]">
                                        <i class="fas fa-angle-left"></i>
                                    </a>
                                <?php endif; ?>

                                <?php
                                // Calculate the range of pages to show
                                $range = 2;
                                $start_page = max($page - $range, 1);
                                $end_page = min($page + $range, $total_pages);

                                // Display ellipses if needed
                                if ($start_page > 1) {
                                    echo '<span class="px-2 sm:px-3 py-1.5 text-gray-500 flex items-center justify-center">...</span>';
                                }

                                // Display page numbers
                                for ($i = $start_page; $i <= $end_page; $i++) {
                                    $is_current = $i == $page;
                                    $class = $is_current
                                        ? 'px-2 sm:px-3 py-1.5 bg-blue-600 rounded text-white text-sm flex items-center justify-center min-w-[32px] current-page page-number'
                                        : 'px-2 sm:px-3 py-1.5 bg-gray-50 rounded hover:bg-gray-100 text-sm flex items-center justify-center min-w-[32px] page-number';

                                    echo '<a href="' . buildPaginationUrl($i) . '" class="' . $class . '">' . $i . '</a>';
                                }

                                // Display ellipses if needed
                                if ($end_page < $total_pages) {
                                    echo '<span class="px-2 sm:px-3 py-1.5 text-gray-500 flex items-center justify-center">...</span>';
                                }
                                ?>

                                <?php if ($page < $total_pages): ?>
                                    <a href="<?= buildPaginationUrl($page + 1) ?>" class="px-2 sm:px-3 py-1.5 bg-gray-50 rounded hover:bg-gray-100 text-sm flex items-center justify-center min-w-[32px]">
                                        <i class="fas fa-angle-right"></i>
                                    </a>
                                    <a href="<?= buildPaginationUrl($total_pages) ?>" class="px-2 sm:px-3 py-1.5 bg-gray-50 rounded hover:bg-gray-100 text-sm flex items-center justify-center min-w-[32px]">
                                        <i class="fas fa-angle-double-right"></i>
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="p-10 text-center">
                            <i class="fas fa-users text-5xl text-gray-700 mb-4"></i>
                            <p class="text-gray-700">Tidak ada data siswa yang ditemukan</p>
                            <?php if (!empty($_GET)): ?>
                                <a href="index.php" class="mt-4 inline-block text-blue-600 hover:text-blue-600">
                                    <i class="fas fa-arrow-left mr-1"></i> Reset Filter
                                </a>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Mobile action button - Fixed at bottom -->
                <div class="fixed bottom-4 right-4 lg:hidden">
                    <a href="add.php" class="flex items-center justify-center w-14 h-14 bg-blue-600 hover:bg-blue-700 rounded-full shadow-lg transition-colors">
                        <i class="fas fa-user-plus text-lg"></i>
                    </a>
                </div>
            </div>
        </div>
    </main>

    <!-- Delete Confirmation Modal - Made responsive -->
    <div id="deleteModal" class="fixed inset-0 flex items-center justify-center z-50 hidden">
        <div class="fixed inset-0 bg-gray-900 bg-opacity-50" onclick="hideDeleteModal()"></div>
        <div class="glass-effect rounded-lg p-6 w-11/12 max-w-md relative z-10">
            <h3 class="text-xl font-semibold mb-4">Konfirmasi Hapus</h3>
            <p class="text-gray-700 mb-6">Apakah Anda yakin ingin menghapus data siswa ini? Semua data absensi terkait juga akan dihapus. Tindakan ini tidak dapat dibatalkan.</p>
            <div class="flex justify-end gap-4">
                <button onclick="hideDeleteModal()" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 rounded-lg text-sm">
                    Batal
                </button>
                <form id="deleteForm" method="POST" action="delete.php">
                    <input type="hidden" id="deleteId" name="id" value="">
                    <button type="submit" class="px-4 py-2 bg-red-600 hover:bg-red-700 rounded-lg text-sm">
                        Hapus
                    </button>
                </form>
            </div>
        </div>
    </div>

    <script src="<?= str_repeat('../', substr_count($_SERVER['PHP_SELF'], '/') - 1) ?>assets/js/diome.js"></script>
    <script>
        // Delete confirmation
        function confirmDelete(id) {
            document.getElementById('deleteId').value = id;
            document.getElementById('deleteModal').classList.remove('hidden');
            document.body.classList.add('overflow-hidden');
        }

        function hideDeleteModal() {
            document.getElementById('deleteModal').classList.add('hidden');
            document.body.classList.remove('overflow-hidden');
        }

        // Auto-submit filter changes
        document.querySelectorAll('select[name]').forEach(element => {
            element.addEventListener('change', () => {
                document.getElementById('filterForm').submit();
            });
        });

        // Clear individual fields
        function clearField(fieldName) {
            const field = document.querySelector(`[name="${fieldName}"]`);
            if (field) {
                field.value = '';
                document.getElementById('filterForm').submit();
            }
        }

        // Mobile sidebar toggle function
        function toggleSidebar() {
            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('mobile-overlay');

            if (sidebar.classList.contains('-translate-x-full')) {
                // Open sidebar
                sidebar.classList.remove('-translate-x-full');
                overlay.classList.remove('hidden');
                document.body.classList.add('overflow-hidden');
            } else {
                // Close sidebar
                sidebar.classList.add('-translate-x-full');
                overlay.classList.add('hidden');
                document.body.classList.remove('overflow-hidden');
            }
        }

        // Update time for mobile view
        function updateMobileTime() {
            const mobileTimeElement = document.getElementById('current-time-mobile');
            if (mobileTimeElement) {
                const now = new Date();
                const timeString = now.toLocaleTimeString('id-ID', {
                    hour: '2-digit',
                    minute: '2-digit',
                    hour12: false
                });
                mobileTimeElement.textContent = timeString;
            }
        }

        // Add mobile time updater
        setInterval(updateMobileTime, 60000); // Update every minute
        updateMobileTime(); // Initial call

        // Make sure sidebar closes when pressing escape key
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                // Close delete modal if open
                if (!document.getElementById('deleteModal').classList.contains('hidden')) {
                    hideDeleteModal();
                    return;
                }

                // Close sidebar on mobile
                if (window.innerWidth < 1024) {
                    const sidebar = document.getElementById('sidebar');
                    if (!sidebar.classList.contains('-translate-x-full')) {
                        toggleSidebar();
                    }
                }
            }
        });

        // Fix viewport height issues on mobile browsers
        function setMobileHeight() {
            const vh = window.innerHeight * 0.01;
            document.documentElement.style.setProperty('--vh', `${vh}px`);
        }

        window.addEventListener('resize', setMobileHeight);
        setMobileHeight();

        // Better touch experience for filters and buttons
        document.addEventListener('DOMContentLoaded', function() {
            // Larger touch targets for mobile
            if ('ontouchstart' in window || navigator.maxTouchPoints > 0) {
                document.querySelectorAll('select, input, button, a.px-2, a.px-3').forEach(el => {
                    el.classList.add('touch-target');
                });
            }

            // Auto-submit select filters after a small delay on mobile
            if (window.innerWidth < 768) {
                const selectFilters = document.querySelectorAll('select[name="kelas"]');
                selectFilters.forEach(select => {
                    select.addEventListener('change', function() {
                        // Only auto-submit if the value has changed
                        if (this.dataset.changed) {
                            document.getElementById('filterForm').submit();
                        }
                        this.dataset.changed = "true";
                    });
                });
            }

            // Make mobile table rows tappable to open details on small screens
            if (window.innerWidth < 640) {
                document.querySelectorAll('tbody tr').forEach(row => {
                    row.addEventListener('click', function(e) {
                        // Don't trigger if clicked on a button or link
                        if (e.target.closest('a') || e.target.closest('button')) {
                            return;
                        }

                        // Get student ID from the delete button's onclick handler
                        const deleteButton = this.querySelector('button[onclick^="confirmDelete"]');
                        if (deleteButton) {
                            const idMatch = deleteButton.getAttribute('onclick').match(/confirmDelete\((\d+)\)/);
                            if (idMatch && idMatch[1]) {
                                window.location.href = `detail.php?id=${idMatch[1]}`;
                            }
                        }
                    });

                    // Add visual feedback for tappable rows
                    row.classList.add('cursor-pointer');
                });
            }

            // Add swipe gestures for pagination on mobile
            if (window.innerWidth < 768) {
                let touchStartX = 0;
                let touchEndX = 0;

                const handleSwipe = () => {
                    const swipeThreshold = 100;
                    const prevPageLink = document.querySelector('a[href*="page=' + (parseInt(<?= $page ?>) - 1) + '"]');
                    const nextPageLink = document.querySelector('a[href*="page=' + (parseInt(<?= $page ?>) + 1) + '"]');

                    if (touchEndX < touchStartX - swipeThreshold && nextPageLink) {
                        // Swipe left -> Next page
                        window.location.href = nextPageLink.href;
                    }

                    if (touchEndX > touchStartX + swipeThreshold && prevPageLink) {
                        // Swipe right -> Previous page
                        window.location.href = prevPageLink.href;
                    }
                };

                document.querySelector('.table-container').addEventListener('touchstart', e => {
                    touchStartX = e.changedTouches[0].screenX;
                });

                document.querySelector('.table-container').addEventListener('touchend', e => {
                    touchEndX = e.changedTouches[0].screenX;
                    handleSwipe();
                });
            }
        });
    </script>
</body>

</html>