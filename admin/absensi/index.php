<?php
require_once '../../config/database.php';

if (!isset($_SESSION['admin_id'])) {
    header("Location: ../login.php");
    exit();
}

// Default filter values
$date_filter = $_GET['date'] ?? date('Y-m-d');
$status_filter = $_GET['status'] ?? '';
$kelas_filter = trim($_GET['kelas'] ?? '');
$jurusan_filter = trim($_GET['jurusan'] ?? '');
$sekolah_pilihan = $_GET['sekolah_pilihan'] ?? '';
$sekolah_filter = ($sekolah_pilihan === 'lainnya') ? trim($_GET['sekolah_custom'] ?? '') : trim($sekolah_pilihan);
$approval_filter = $_GET['approval'] ?? '';
$search = $_GET['search'] ?? '';

// Statistik per sekolah untuk kartu (berdasarkan tanggal yang dipilih)
$sekolah_stats = [];
$sekolah_stmt = $conn->query("SELECT sekolah, COUNT(*) as total, SUM(jenis_kelamin = 'L') AS laki, SUM(jenis_kelamin = 'P') AS perempuan FROM siswa WHERE sekolah IS NOT NULL AND sekolah <> '' GROUP BY sekolah ORDER BY sekolah");
foreach ($sekolah_stmt->fetchAll() as $row) {
    $sekolah = $row['sekolah'];

    $stmt = $conn->prepare("SELECT COUNT(DISTINCT a.siswa_id) FROM absensi a JOIN siswa s ON s.id = a.siswa_id
                            WHERE s.sekolah = :sekolah AND a.tanggal = :tanggal AND a.approval_status = 'Approved'");
    $stmt->execute(['sekolah' => $sekolah, 'tanggal' => $date_filter]);
    $hadir = (int)$stmt->fetchColumn();

    $stmt = $conn->prepare("SELECT COUNT(*) FROM absensi a JOIN siswa s ON s.id = a.siswa_id
                            WHERE s.sekolah = :sekolah AND a.tanggal = :tanggal AND a.approval_status = 'Pending'");
    $stmt->execute(['sekolah' => $sekolah, 'tanggal' => $date_filter]);
    $pending = (int)$stmt->fetchColumn();

    $sekolah_stats[] = [
        'sekolah' => $sekolah,
        'total' => (int)$row['total'],
        'laki' => (int)$row['laki'],
        'perempuan' => (int)$row['perempuan'],
        'hadir' => $hadir,
        'pending' => $pending,
    ];
}

$lihat_semua_sekolah = isset($_GET['lihat_semua_sekolah']);
$sekolah_tampil = $lihat_semua_sekolah ? $sekolah_stats : array_slice($sekolah_stats, 0, 3);

// Pagination settings
$items_per_page = 10;
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$offset = ($page - 1) * $items_per_page;

// Base query for count
$count_sql = "SELECT COUNT(*) as total FROM absensi a
            JOIN siswa s ON a.siswa_id = s.id 
            WHERE 1=1";

// Base query for data
$sql = "SELECT a.id, a.tanggal, a.jam_masuk, a.status, a.approval_status, 
        s.nama_lengkap, s.no_hp, s.kelas, s.jurusan, s.foto_profil
        FROM absensi a
        JOIN siswa s ON a.siswa_id = s.id 
        WHERE 1=1";

// If we're showing an analysis or report that should only include approved records
if (isset($show_analysis) && $show_analysis) {
    $sql .= " AND a.approval_status = 'Approved'";
}

$params = [];

// Apply filters
if ($date_filter) {
    $sql .= " AND a.tanggal = :date";
    $count_sql .= " AND a.tanggal = :date";
    $params['date'] = $date_filter;
}

if ($status_filter) {
    $sql .= " AND a.status = :status";
    $count_sql .= " AND a.status = :status";
    $params['status'] = $status_filter;
}

if ($kelas_filter) {
    $sql .= " AND s.kelas = :kelas";
    $count_sql .= " AND s.kelas = :kelas";
    $params['kelas'] = $kelas_filter;
}

if ($jurusan_filter) {
    $sql .= " AND s.jurusan = :jurusan";
    $count_sql .= " AND s.jurusan = :jurusan";
    $params['jurusan'] = $jurusan_filter;
}

if ($sekolah_filter !== '') {
    $sql .= " AND s.sekolah = :sekolah";
    $count_sql .= " AND s.sekolah = :sekolah";
    $params['sekolah'] = $sekolah_filter;
}

if ($approval_filter) {
    $sql .= " AND a.approval_status = :approval";
    $count_sql .= " AND a.approval_status = :approval";
    $params['approval'] = $approval_filter;
}

if ($search) {
    $sql .= " AND (s.nama_lengkap LIKE :search OR s.no_hp LIKE :search)";
    $count_sql .= " AND (s.nama_lengkap LIKE :search OR s.no_hp LIKE :search)";
    $params['search'] = "%$search%";
}

// Add sort parameters to the query
$sort_column = $_GET['sort'] ?? 'tanggal';
$sort_order = $_GET['order'] ?? 'DESC';

// Validate sort column to prevent SQL injection
$valid_columns = ['no_hp', 'nama_lengkap', 'kelas', 'tanggal', 'jam_masuk', 'status', 'approval_status'];
$sort_column = in_array($sort_column, $valid_columns) ? $sort_column : 'tanggal';

// Add sorting prefix for joined tables
$sort_prefix = ($sort_column == 'nama_lengkap' || $sort_column == 'no_hp' || $sort_column == 'kelas') ? 's.' : 'a.';

// Add ORDER BY clause
$sql .= " ORDER BY " . $sort_prefix . "$sort_column " . ($sort_order === 'ASC' ? 'ASC' : 'DESC');

if ($sort_column != 'tanggal') {
    $sql .= ", a.tanggal DESC"; // Secondary sort by date always
}

// Add pagination LIMIT clause
$sql .= " LIMIT :offset, :limit";

// Get total count for pagination
$count_stmt = $conn->prepare($count_sql);
foreach ($params as $key => $value) {
    if ($key != 'offset' && $key != 'limit') {
        $count_stmt->bindValue(':' . $key, $value);
    }
}
$count_stmt->execute();
$total_items = $count_stmt->fetchColumn();
$total_pages = ceil($total_items / $items_per_page);

// Execute query
$stmt = $conn->prepare($sql);
foreach ($params as $key => $value) {
    if ($key != 'offset' && $key != 'limit') {
        $stmt->bindValue(':' . $key, $value);
    }
}

// Bind the pagination parameters explicitly as integers
$stmt->bindValue(':offset', (int)$offset, PDO::PARAM_INT);
$stmt->bindValue(':limit', (int)$items_per_page, PDO::PARAM_INT);

// Execute the query
$stmt->execute();
$absensi_list = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Id semua pengajuan Pending sesuai filter (semua halaman) untuk tombol "Setujui semua"
$pending_ids = [];
if ($approval_filter === 'Pending' && $total_items > 0) {
    $ids_sql = str_replace('SELECT COUNT(*) as total', 'SELECT a.id', $count_sql) . ' ORDER BY a.id LIMIT 200';
    $ids_stmt = $conn->prepare($ids_sql);
    foreach ($params as $key => $value) {
        if ($key != 'offset' && $key != 'limit') {
            $ids_stmt->bindValue(':' . $key, $value);
        }
    }
    $ids_stmt->execute();
    $pending_ids = array_map('intval', $ids_stmt->fetchAll(PDO::FETCH_COLUMN));
}

// Get statistics for today - ADD APPROVAL STATUS FILTER
$today = date('Y-m-d');
$status_counts = [
    'Hadir' => 0,
    'Sakit' => 0,
    'Izin' => 0,
    'Terlambat' => 0,
    'Alpha' => 0
];

// Update the SQL query to filter by approval_status
$sql = "SELECT status, COUNT(*) as count 
        FROM absensi 
        WHERE tanggal = :today 
        AND approval_status = 'Approved'
        GROUP BY status";
$stmt = $conn->prepare($sql);
$stmt->execute(['today' => $today]);
$results = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($results as $row) {
    $status_counts[$row['status']] = $row['count'];
}

// Get pending counts
$sql = "SELECT COUNT(*) as count FROM absensi WHERE approval_status = 'Pending'";
$stmt = $conn->prepare($sql);
$stmt->execute();
$pending_count = $stmt->fetch(PDO::FETCH_ASSOC)['count'];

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
        'message' => 'Data absensi berhasil dihapus'
    ];
} elseif (isset($_GET['delete']) && $_GET['delete'] == 'error') {
    $notification = [
        'type' => 'error',
        'message' => 'Gagal menghapus data absensi: ' . ($_GET['message'] ?? 'Terjadi kesalahan')
    ];
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Data Absensi - Absensi DJKI</title>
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

        .status-hadir {
            background: rgba(16, 185, 129, 0.1);
            color: #10B981;
            border: 1px solid rgba(16, 185, 129, 0.3);
        }

        .status-sakit {
            background: rgba(234, 179, 8, 0.1);
            color: #A16207;
            border: 1px solid rgba(234, 179, 8, 0.3);
        }

        .status-izin {
            background: rgba(139, 92, 246, 0.1);
            color: #8B5CF6;
            border: 1px solid rgba(139, 92, 246, 0.3);
        }

        .status-terlambat {
            background: rgba(249, 115, 22, 0.1);
            color: #F97316;
            border: 1px solid rgba(249, 115, 22, 0.3);
        }

        .status-alpha {
            background: rgba(239, 68, 68, 0.1);
            color: #EF4444;
            border: 1px solid rgba(239, 68, 68, 0.3);
        }

        .status-pending {
            background: rgba(217, 119, 6, 0.1);
            color: #D97706;
            border: 1px solid rgba(217, 119, 6, 0.3);
        }

        .status-approved {
            background: rgba(16, 185, 129, 0.1);
            color: #10B981;
            border: 1px solid rgba(16, 185, 129, 0.3);
        }

        .status-rejected {
            background: rgba(239, 68, 68, 0.1);
            color: #EF4444;
            border: 1px solid rgba(239, 68, 68, 0.3);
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
            <a href="index.php" class="flex items-center gap-3 text-gray-900 p-3 rounded-lg menu-active">
                <i class="fas fa-calendar-check text-blue-600"></i>
                <span>Absensi</span>
            </a>
            <a href="../siswa/" class="flex items-center gap-3 text-gray-700 p-3 rounded-lg hover:bg-blue-500/10 transition-colors">
                <i class="fas fa-users"></i>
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

                <!-- Header -->
                <header class="flex flex-wrap justify-between items-center mb-6 gap-4">
                    <div>
                        <h1 class="text-xl md:text-2xl font-bold">Data Absensi</h1>
                        <p class="text-gray-700 text-sm md:text-base">Kelola data kehadiran siswa</p>
                    </div>
                    <div>
                        <a href="add.php" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 rounded-lg flex items-center gap-2 text-sm font-medium transition-colors">
                            <i class="fas fa-plus"></i> Tambah Absensi
                        </a>
                    </div>
                </header>

                <!-- Stats Cards - Now responsive -->
                <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-5 gap-3 md:gap-4 mb-6 stat-grid-sm">
                    <div class="glass-effect rounded-lg p-4 flex items-center">
                        <div class="h-10 w-10 rounded-lg bg-green-500/10 flex items-center justify-center mr-3">
                            <i class="fas fa-check text-green-500"></i>
                        </div>
                        <div>
                            <p class="text-xs text-gray-700">Hadir</p>
                            <p class="text-xl font-bold"><?= $status_counts['Hadir'] ?></p>
                        </div>
                    </div>
                    <div class="glass-effect rounded-lg p-4 flex items-center">
                        <div class="h-10 w-10 rounded-lg bg-blue-500/10 flex items-center justify-center mr-3">
                            <i class="fas fa-hospital text-blue-600"></i>
                        </div>
                        <div>
                            <p class="text-xs text-gray-700">Sakit</p>
                            <p class="text-xl font-bold"><?= $status_counts['Sakit'] ?></p>
                        </div>
                    </div>
                    <div class="glass-effect rounded-lg p-4 flex items-center">
                        <div class="h-10 w-10 rounded-lg bg-blue-500/10 flex items-center justify-center mr-3">
                            <i class="fas fa-envelope text-blue-600"></i>
                        </div>
                        <div>
                            <p class="text-xs text-gray-700">Izin</p>
                            <p class="text-xl font-bold"><?= $status_counts['Izin'] ?></p>
                        </div>
                    </div>
                    <div class="glass-effect rounded-lg p-4 flex items-center">
                        <div class="h-10 w-10 rounded-lg bg-orange-500/10 flex items-center justify-center mr-3">
                            <i class="fas fa-clock text-orange-500"></i>
                        </div>
                        <div>
                            <p class="text-xs text-gray-700">Terlambat</p>
                            <p class="text-xl font-bold"><?= $status_counts['Terlambat'] ?></p>
                        </div>
                    </div>
                    <div class="glass-effect rounded-lg p-4 flex items-center">
                        <div class="h-10 w-10 rounded-lg bg-red-500/10 flex items-center justify-center mr-3">
                            <i class="fas fa-times text-red-500"></i>
                        </div>
                        <div>
                            <p class="text-xs text-gray-700">Alpha</p>
                            <p class="text-xl font-bold"><?= $status_counts['Alpha'] ?></p>
                        </div>
                    </div>
                </div>

                <!-- Kartu Sekolah -->
                <?php if (!empty($sekolah_stats)): ?>
                    <div class="mb-6">
                        <div class="flex items-center justify-between mb-3">
                            <h3 class="font-medium text-lg">Sekolah</h3>
                            <?php if ($lihat_semua_sekolah): ?>
                                <a href="index.php" class="text-sm text-blue-600 hover:text-blue-700">Tutup</a>
                            <?php endif; ?>
                        </div>
                        <div class="grid grid-cols-2 lg:grid-cols-3 gap-3 md:gap-4 stat-grid-sm">
                            <?php foreach ($sekolah_tampil as $s): ?>
                                <div class="glass-effect rounded-xl hover:border-blue-500 transition-colors flex flex-col school-card">
                                    <a href="index.php?sekolah_pilihan=<?= urlencode($s['sekolah']) ?>&date=<?= $date_filter ?>"
                                        class="block p-4 flex-1">
                                        <div class="flex items-start justify-between gap-2">
                                            <p class="font-semibold leading-snug break-words"><?= htmlspecialchars($s['sekolah']) ?></p>
                                            <?php if ($s['pending'] > 0): ?>
                                                <span class="shrink-0 inline-flex items-center justify-center min-w-[24px] h-6 px-1.5 rounded-full bg-red-100 text-red-700 text-xs font-bold" title="Menunggu persetujuan">
                                                    <?= $s['pending'] ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <p class="mt-4 text-3xl font-bold school-card-count">
                                            <span class="text-blue-600"><?= $s['hadir'] ?></span>
                                            <span class="text-gray-400 text-lg font-medium">/<?= $s['total'] ?></span>
                                        </p>
                                        <p class="text-xs text-gray-500 mt-1">siswa hadir pada <?= date('d/m/Y', strtotime($date_filter)) ?></p>
                                        <p class="mt-2 flex items-center gap-3"><?= gender_badges($s['laki'], $s['perempuan']) ?></p>
                                    </a>
                                    <?php if ($s['pending'] > 0): ?>
                                        <a href="index.php?sekolah_pilihan=<?= urlencode($s['sekolah']) ?>&date=<?= $date_filter ?>&approval=Pending"
                                            class="mx-3 mb-3 px-3 py-2 rounded-lg bg-red-50 hover:bg-red-100 text-red-700 text-sm font-medium flex items-center justify-center gap-2 transition-colors">
                                            <i class="fas fa-check-double"></i> Tinjau &amp; setujui (<?= $s['pending'] ?>)
                                        </a>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>

                            <?php if (!$lihat_semua_sekolah && count($sekolah_stats) > 3): ?>
                                <a href="index.php?lihat_semua_sekolah=1&date=<?= $date_filter ?>"
                                   class="glass-effect rounded-xl p-4 flex flex-col items-center justify-center text-center min-h-[120px] hover:border-blue-500 transition-colors">
                                    <span class="w-10 h-10 rounded-lg bg-blue-50 text-blue-600 flex items-center justify-center">
                                        <i class="fas fa-layer-group"></i>
                                    </span>
                                    <span class="mt-3 text-sm font-medium">Lihat semua sekolah</span>
                                    <span class="text-xs text-gray-500 mt-1">Total <?= count($sekolah_stats) ?> sekolah</span>
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Filter & Search - Made responsive -->
                <div class="glass-effect rounded-xl p-4 md:p-6 mb-6">
                    <div class="flex flex-wrap justify-between items-center mb-4">
                        <h3 class="font-medium text-lg mb-2 md:mb-0">Filter & Pencarian</h3>
                        <?php if (isset($_GET['search']) || isset($_GET['date']) || isset($_GET['status']) || isset($_GET['kelas']) || isset($_GET['jurusan']) || isset($_GET['sekolah_pilihan']) || isset($_GET['sekolah_custom']) || isset($_GET['approval'])): ?>
                            <a href="index.php" class="text-sm flex items-center gap-1 text-blue-600 hover:text-blue-600">
                                <i class="fas fa-times-circle"></i> Reset Filter
                            </a>
                        <?php endif; ?>
                    </div>

                    <form method="GET" id="filterForm">
                        <!-- Preserve sort parameters -->
                        <input type="hidden" name="sort" value="<?= $sort_column ?>">
                        <input type="hidden" name="order" value="<?= $sort_order ?>">

                        <!-- Responsive grid for filters -->
                        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-x-6 gap-y-4">
                            <div>
                                <label class="text-xs text-gray-700 block mb-1">Tanggal</label>
                                <div class="relative">
                                    <input type="date" name="date" value="<?= $date_filter ?>"
                                        class="w-full bg-gray-50 border border-gray-200 rounded-lg px-3 py-2.5 text-sm text-gray-900 focus:outline-none focus:border-blue-500">
                                    <?php if ($date_filter): ?>
                                        <button type="button" onclick="clearField('date')" class="absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 hover:text-gray-700">
                                            <i class="fas fa-times-circle"></i>
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div>
                                <label class="text-xs text-gray-700 block mb-1">Status</label>
                                <div class="relative">
                                    <select name="status" class="w-full bg-gray-50 border border-gray-200 rounded-lg px-3 py-2.5 text-sm text-gray-900 focus:outline-none focus:border-blue-500">
                                        <option value="">Semua Status</option>
                                        <option value="Hadir" <?= $status_filter === 'Hadir' ? 'selected' : '' ?>>Hadir</option>
                                        <option value="Sakit" <?= $status_filter === 'Sakit' ? 'selected' : '' ?>>Sakit</option>
                                        <option value="Izin" <?= $status_filter === 'Izin' ? 'selected' : '' ?>>Izin</option>
                                        <option value="Terlambat" <?= $status_filter === 'Terlambat' ? 'selected' : '' ?>>Terlambat</option>
                                        <option value="Alpha" <?= $status_filter === 'Alpha' ? 'selected' : '' ?>>Alpha</option>
                                    </select>
                                    <?php if ($status_filter): ?>
                                        <button type="button" onclick="clearField('status')" class="absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 hover:text-gray-700">
                                            <i class="fas fa-times-circle"></i>
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </div>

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
                                <label class="text-xs text-gray-700 block mb-1">Status Approval</label>
                                <div class="relative">
                                    <select name="approval" class="w-full bg-gray-50 border border-gray-200 rounded-lg px-3 py-2.5 text-sm text-gray-900 focus:outline-none focus:border-blue-500">
                                        <option value="">Semua Status</option>
                                        <option value="Pending" <?= $approval_filter === 'Pending' ? 'selected' : '' ?>>Pending</option>
                                        <option value="Approved" <?= $approval_filter === 'Approved' ? 'selected' : '' ?>>Approved</option>
                                        <option value="Rejected" <?= $approval_filter === 'Rejected' ? 'selected' : '' ?>>Rejected</option>
                                    </select>
                                    <?php if ($approval_filter): ?>
                                        <button type="button" onclick="clearField('approval')" class="absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 hover:text-gray-700">
                                            <i class="fas fa-times-circle"></i>
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div>
                                <label class="text-xs text-gray-700 block mb-1">Pencarian Siswa</label>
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

                <!-- Data Table - Made responsive with horizontal scroll on small screens -->
                <div class="glass-effect rounded-xl overflow-hidden">
                    <?php if ($approval_filter === 'Pending' && count($pending_ids) > 0): ?>
                        <div class="p-3 md:p-4 border-b border-blue-100 bg-blue-50 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <p class="text-sm text-gray-700">
                                <span class="font-semibold"><?= count($pending_ids) ?></span> pengajuan menunggu persetujuan<?= $sekolah_filter !== '' ? ' dari ' . htmlspecialchars($sekolah_filter) : '' ?>.
                                Periksa bukti lewat tombol detail sebelum menyetujui.
                            </p>
                            <button type="button" data-ids="<?= implode(',', $pending_ids) ?>" onclick="approveBanyak(this)"
                                class="px-4 py-2 bg-green-600 hover:bg-green-700 rounded-lg text-sm font-medium transition-colors shrink-0">
                                <i class="fas fa-check-double mr-1"></i> Setujui semua (<?= count($pending_ids) ?>)
                            </button>
                        </div>
                    <?php endif; ?>
                    <?php if (count($absensi_list) > 0): ?>
                        <div class="overflow-x-auto table-container">
                            <table class="w-full whitespace-nowrap table-stack">
                                <thead>
                                    <tr class="bg-gray-50 text-gray-700 text-left">
                                        <th class="px-6 py-3 text-xs font-medium">
                                            <a href="<?= buildSortUrl('no_hp') ?>" class="flex items-center gap-1 hover:text-gray-900">
                                                No HP
                                                <?php echo getSortIcon('no_hp', $sort_column, $sort_order); ?>
                                            </a>
                                        </th>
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
                                        <th class="px-6 py-3 text-xs font-medium">
                                            <a href="<?= buildSortUrl('tanggal') ?>" class="flex items-center gap-1 hover:text-gray-900">
                                                Tanggal
                                                <?php echo getSortIcon('tanggal', $sort_column, $sort_order); ?>
                                            </a>
                                        </th>
                                        <th class="px-6 py-3 text-xs font-medium">
                                            <a href="<?= buildSortUrl('jam_masuk') ?>" class="flex items-center gap-1 hover:text-gray-900">
                                                Jam
                                                <?php echo getSortIcon('jam_masuk', $sort_column, $sort_order); ?>
                                            </a>
                                        </th>
                                        <th class="px-6 py-3 text-xs font-medium">
                                            <a href="<?= buildSortUrl('status') ?>" class="flex items-center gap-1 hover:text-gray-900">
                                                Status
                                                <?php echo getSortIcon('status', $sort_column, $sort_order); ?>
                                            </a>
                                        </th>
                                        <th class="px-6 py-3 text-xs font-medium">
                                            <a href="<?= buildSortUrl('approval_status') ?>" class="flex items-center gap-1 hover:text-gray-900">
                                                Approval
                                                <?php echo getSortIcon('approval_status', $sort_column, $sort_order); ?>
                                            </a>
                                        </th>
                                        <th class="px-6 py-3 text-xs font-medium text-center">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-200">
                                    <?php foreach ($absensi_list as $absensi): ?>
                                        <tr class="hover:bg-blue-50 transition-colors animate-fade-in">
                                            <td class="px-6 py-4" data-label="No HP">
                                                <?= htmlspecialchars($absensi['no_hp'] ?? '-') ?>
                                            </td>
                                            <td class="px-6 py-4 td-title" data-label="Nama">
                                                <div class="flex items-center">
                                                    <img src="../../<?= $absensi['foto_profil'] ?: 'assets/default/avatar.png' ?>"
                                                        alt="Profile"
                                                        class="w-8 h-8 rounded-full object-cover mr-3">
                                                    <span><?= htmlspecialchars($absensi['nama_lengkap']) ?></span>
                                                </div>
                                            </td>
                                            <td class="px-6 py-4" data-label="Kelas">
                                                <?= htmlspecialchars($absensi['kelas']) ?> <?= htmlspecialchars(jurusan_label($absensi['jurusan'])) ?>
                                            </td>
                                            <td class="px-6 py-4" data-label="Tanggal">
                                                <?= date('d/m/Y', strtotime($absensi['tanggal'])) ?>
                                            </td>
                                            <td class="px-6 py-4" data-label="Jam">
                                                <?= $absensi['jam_masuk'] !== '00:00:00' ? date('H:i', strtotime($absensi['jam_masuk'])) : '-' ?>
                                            </td>
                                            <td class="px-6 py-4" data-label="Status">
                                                <span class="px-3 py-1 rounded-full text-xs status-<?= strtolower($absensi['status']) ?>">
                                                    <?= $absensi['status'] ?>
                                                </span>
                                            </td>
                                            <td class="px-6 py-4" data-label="Approval">
                                                <span class="px-3 py-1 rounded-full text-xs status-<?= strtolower($absensi['approval_status']) ?>">
                                                    <?= $absensi['approval_status'] ?>
                                                </span>
                                            </td>
                                            <td class="px-6 py-4 td-actions" data-label="Aksi">
                                                <div class="flex justify-center space-x-2">
                                                    <?php if ($absensi['approval_status'] === 'Pending'): ?>
                                                        <button type="button" onclick="approveSatu(<?= $absensi['id'] ?>, 'approve')"
                                                            class="text-green-600 hover:text-green-700 p-1.5 rounded-full hover:bg-green-500/10"
                                                            title="Setujui">
                                                            <i class="fas fa-check"></i>
                                                        </button>
                                                        <button type="button" onclick="approveSatu(<?= $absensi['id'] ?>, 'reject')"
                                                            class="text-red-500 hover:text-red-600 p-1.5 rounded-full hover:bg-red-500/10"
                                                            title="Tolak">
                                                            <i class="fas fa-ban"></i>
                                                        </button>
                                                    <?php endif; ?>
                                                    <a href="detail.php?id=<?= $absensi['id'] ?>"
                                                        class="text-blue-600 hover:text-blue-700 p-1.5 rounded-full hover:bg-blue-500/10"
                                                        title="Detail">
                                                        <i class="fas fa-eye"></i>
                                                    </a>
                                                    <a href="edit.php?id=<?= $absensi['id'] ?>"
                                                        class="text-blue-600 hover:text-blue-600 p-1.5 rounded-full hover:bg-blue-500/10"
                                                        title="Edit">
                                                        <i class="fas fa-edit"></i>
                                                    </a>
                                                    <button onclick="confirmDelete(<?= $absensi['id'] ?>)"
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
                            <i class="fas fa-calendar-day text-5xl text-gray-700 mb-4"></i>
                            <p class="text-gray-700">Tidak ada data absensi yang ditemukan</p>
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
                        <i class="fas fa-plus text-lg"></i>
                    </a>
                </div>
            </div>
    </main>

    <!-- Delete Confirmation Modal -->
    <div id="deleteModal" class="fixed inset-0 flex items-center justify-center z-50 hidden">
        <div class="fixed inset-0 bg-gray-900 bg-opacity-50" onclick="hideDeleteModal()"></div>
        <div class="glass-effect rounded-lg p-6 w-11/12 max-w-md relative z-10">
            <h3 class="text-xl font-semibold mb-4">Konfirmasi Hapus</h3>
            <p class="text-gray-700 mb-6">Apakah Anda yakin ingin menghapus data absensi ini? Tindakan ini tidak dapat dibatalkan.</p>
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

        // Setujui / tolak pengajuan lewat API yang sama dengan notifikasi dashboard
        async function kirimApproval(payload) {
            const response = await fetch('../api/approve_absence.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok) {
                throw new Error(data.error || data.message || 'Terjadi kesalahan');
            }
            return data;
        }

        async function approveSatu(id, action) {
            const kata = action === 'approve' ? 'menyetujui' : 'menolak';
            if (!confirm('Yakin ingin ' + kata + ' pengajuan ini?')) return;
            try {
                await kirimApproval({ id, action });
                window.location.reload();
            } catch (err) {
                alert(err.message);
            }
        }

        async function approveBanyak(btn) {
            const ids = (btn.dataset.ids || '').split(',').map(Number).filter(Boolean);
            if (ids.length === 0) return;
            if (!confirm('Setujui ' + ids.length + ' pengajuan sekaligus? Pastikan bukti sudah diperiksa.')) return;
            btn.disabled = true;
            try {
                await kirimApproval({ ids, action: 'approve' });
                window.location.reload();
            } catch (err) {
                btn.disabled = false;
                alert(err.message);
            }
        }

        // Auto-submit filter changes
        document.querySelectorAll('select[name], input[type="date"]').forEach(element => {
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

        // Add mobile sidebar toggle function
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
                const sidebar = document.getElementById('sidebar');
                const deleteModal = document.getElementById('deleteModal');

                // Close delete modal if open
                if (!deleteModal.classList.contains('hidden')) {
                    hideDeleteModal();
                    return;
                }

                // Close sidebar on mobile
                if (window.innerWidth < 1024 && !sidebar.classList.contains('-translate-x-full')) {
                    toggleSidebar();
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

        // Better touch experience for filter inputs
        if ('ontouchstart' in window || navigator.maxTouchPoints > 0) {
            document.querySelectorAll('select, input').forEach(element => {
                element.classList.add('mobile-touch-target');
            });
        }
    </script>
</body>

</html>