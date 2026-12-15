<?php
require_once '../../config/database.php';

if (!isset($_SESSION['admin_id'])) {
    header("Location: ../login.php");
    exit();
}

// Jadwal PKL: yang diubah di sini adalah angkatan aktif (angkatan berjadwal terbaru).
// Angkatan sebelumnya tidak disentuh supaya riwayatnya tetap utuh.
$angkatan_aktif = angkatan_aktif($conn);
$jumlah_angkatan = count(angkatan_daftar($conn));

$pkl_mulai = get_pengaturan($conn, 'pkl_mulai', '');
$pkl_selesai = get_pengaturan($conn, 'pkl_selesai', '');
if ($angkatan_aktif) {
    $pkl_mulai = $angkatan_aktif['mulai'] ?? '';
    $pkl_selesai = $angkatan_aktif['selesai'] ?? '';
}
$pkl_pesan = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['simpan_jadwal'])) {
    $baru_mulai = $_POST['pkl_mulai'] ?? '';
    $baru_selesai = $_POST['pkl_selesai'] ?? '';

    set_pengaturan($conn, 'pkl_mulai', $baru_mulai);
    set_pengaturan($conn, 'pkl_selesai', $baru_selesai);

    if ($baru_mulai !== '' && $baru_selesai !== '') {
        $filter_key = $angkatan_aktif ? $angkatan_aktif['key'] : 'none';
        [$filter_sql, $filter_params] = angkatan_filter($filter_key);
        $stmt = $conn->prepare("UPDATE siswa SET pkl_mulai = :mulai, pkl_selesai = :selesai WHERE 1=1" . $filter_sql);
        $stmt->execute(array_merge(['mulai' => $baru_mulai, 'selesai' => $baru_selesai], $filter_params));
        $pkl_pesan = $jumlah_angkatan > 1
            ? 'Jadwal angkatan aktif diperbarui. Angkatan sebelumnya tidak berubah.'
            : 'Jadwal PKL diperbarui dan diterapkan ke semua siswa.';
    } else {
        $pkl_pesan = 'Jadwal PKL disimpan.';
    }

    $pkl_mulai = $baru_mulai;
    $pkl_selesai = $baru_selesai;
    $angkatan_aktif = angkatan_aktif($conn);
}

// Get today's statistics - ADD APPROVAL STATUS FILTER
$today = date('Y-m-d');

// Jadwal absensi: lewat batas + toleransi, siswa yang belum absen dicatat Terlambat.
$jam_absensi = jam_absensi_config($conn);
pastikan_terlambat_otomatis($conn, $today);
$jam_absensi_pesan = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['simpan_jam_absensi'])) {
    $batas_baru = trim($_POST['jam_absen_batas'] ?? '');
    $toleransi_baru = (int)($_POST['jam_absen_toleransi'] ?? 10);

    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $batas_baru)) {
        $jam_absensi_pesan = 'Jam batas tidak valid. Gunakan format HH:MM, misalnya 08:00.';
    } elseif ($toleransi_baru < 0 || $toleransi_baru > 120) {
        $jam_absensi_pesan = 'Toleransi harus antara 0 sampai 120 menit.';
    } else {
        set_pengaturan($conn, 'jam_absen_batas', $batas_baru);
        set_pengaturan($conn, 'jam_absen_toleransi', (string)$toleransi_baru);
        $jam_absensi_pesan = 'Jadwal absensi disimpan.';
        $jam_absensi = jam_absensi_config($conn);
    }
}

// Peserta PKL yang belum tercatat hadir hari ini (belum absen atau baru ditandai otomatis).
$sql = "SELECT s.id AS siswa_id, s.nama_lengkap, s.sekolah, s.kelas, s.jurusan,
               a.id AS absensi_id, a.jam_masuk, a.status, a.keterangan
        FROM siswa s
        LEFT JOIN absensi a
               ON a.siswa_id = s.id
              AND a.tanggal = :tanggal_join
              AND a.approval_status <> 'Rejected'
        WHERE s.pkl_mulai IS NOT NULL
          AND s.pkl_mulai <= :tanggal_mulai
          AND (s.pkl_selesai IS NULL OR s.pkl_selesai >= :tanggal_selesai)
          AND (a.id IS NULL OR a.keterangan LIKE :auto_prefix)
        ORDER BY s.sekolah IS NULL, s.sekolah, s.nama_lengkap";
$stmt = $conn->prepare($sql);
$stmt->execute([
    'tanggal_join' => $today,
    'tanggal_mulai' => $today,
    'tanggal_selesai' => $today,
    'auto_prefix' => ABSENSI_AUTO_PREFIX . '%',
]);
$belum_hadir = $stmt->fetchAll(PDO::FETCH_ASSOC);
$yesterday = date('Y-m-d', strtotime('-1 day'));

$stats = [
    'hadir' => 0,
    'sakit' => 0,
    'izin' => 0,
    'terlambat' => 0,
    'alpha' => 0
];

// Get today's counts - ADD APPROVAL STATUS FILTER
$sql = "SELECT status, COUNT(*) as count FROM absensi 
        WHERE tanggal = :today 
        AND approval_status = 'Approved'
        GROUP BY status";
$stmt = $conn->prepare($sql);
$stmt->execute(['today' => $today]);

while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $stats[strtolower($row['status'])] = $row['count'];
}

// Get yesterday's counts for comparison - ADD APPROVAL STATUS FILTER
$yesterday_stats = [
    'hadir' => 0,
    'sakit' => 0,
    'izin' => 0,
    'terlambat' => 0,
    'alpha' => 0
];

$sql = "SELECT status, COUNT(*) as count FROM absensi 
        WHERE tanggal = :yesterday 
        AND approval_status = 'Approved'
        GROUP BY status";
$stmt = $conn->prepare($sql);
$stmt->execute(['yesterday' => $yesterday]);

while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $yesterday_stats[strtolower($row['status'])] = $row['count'];
}

// Calculate percentage changes
$percentage_changes = [];
foreach ($stats as $status => $count) {
    if ($yesterday_stats[$status] > 0) {
        $change = (($count - $yesterday_stats[$status]) / $yesterday_stats[$status]) * 100;
        $percentage_changes[$status] = round($change);
    } else if ($count > 0) {
        // If yesterday was 0 but today has data, it's a 100% increase
        $percentage_changes[$status] = 100;
    } else {
        // No change if both are 0
        $percentage_changes[$status] = 0;
    }
}

// Get weekly statistics - ADD APPROVAL STATUS FILTER
$sql = "SELECT 
            DATE(tanggal) as date,
            MIN(DATE_FORMAT(tanggal, '%d %b')) as date_label,
            status,
            COUNT(*) as count
        FROM absensi
        WHERE tanggal >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
        AND approval_status = 'Approved'
        GROUP BY DATE(tanggal), status
        ORDER BY date ASC";
$stmt = $conn->query($sql);
$weeklyStats = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get notifications
$sql = "SELECT a.id, s.nama_lengkap, s.foto_profil, a.status, a.created_at, a.bukti_foto, a.keterangan
        FROM absensi a
        JOIN siswa s ON a.siswa_id = s.id
        WHERE a.approval_status = 'Pending'
        ORDER BY a.created_at DESC
        LIMIT 5";
$notifications = $conn->query($sql)->fetchAll(PDO::FETCH_ASSOC);

// Get recent activities
$sql = "SELECT al.*, COALESCE(a.nama_lengkap, s.nama_lengkap, 'System') as user_name,
        COALESCE(a.foto_profil, s.foto_profil, 'assets/default/photo-profile.png') as user_photo,
        DATE_FORMAT(al.created_at, '%H:%i') as time,
        (SELECT p.id FROM absensi p
            WHERE al.user_type = 'siswa' AND al.activity_type = 'absensi'
            AND p.siswa_id = al.user_id AND p.approval_status = 'Pending'
            AND p.created_at BETWEEN al.created_at - INTERVAL 2 MINUTE AND al.created_at + INTERVAL 2 MINUTE
            ORDER BY p.id DESC LIMIT 1) AS pending_absensi_id
        FROM activity_log al
        LEFT JOIN admin a ON al.user_type = 'admin' AND al.user_id = a.id
        LEFT JOIN siswa s ON al.user_type = 'siswa' AND al.user_id = s.id
        ORDER BY al.created_at DESC LIMIT 10";
$activities = $conn->query($sql)->fetchAll(PDO::FETCH_ASSOC);

// Get pending approvals count
$sql = "SELECT COUNT(*) as pending FROM absensi WHERE approval_status = 'Pending'";
$pending = $conn->query($sql)->fetch(PDO::FETCH_ASSOC)['pending'];

// Get total students count
$sql = "SELECT COUNT(*) as total FROM siswa";
$total_students = $conn->query($sql)->fetch(PDO::FETCH_ASSOC)['total'];
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard Admin - Absensi DJKI</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="<?= str_repeat('../', substr_count($_SERVER['PHP_SELF'], '/') - 1) ?>assets/css/theme.css">
    <link rel="stylesheet" href="<?= str_repeat('../', substr_count($_SERVER['PHP_SELF'], '/') - 1) ?>assets/css/mobile.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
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

        /* Add gradient background */
        body {
            background: #F5F7FA;
        }

        @keyframes fadeInUp {
            from {
                opacity: 0;
                transform: translateY(10px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .animate-fade-in-up {
            animation: fadeInUp 0.3s ease-out forwards;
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

        /* Custom scrollbar styling */
        .custom-scrollbar::-webkit-scrollbar {
            width: 6px;
        }

        .custom-scrollbar::-webkit-scrollbar-track {
            background: #F1F5F9;
        }

        .custom-scrollbar::-webkit-scrollbar-thumb {
            background: #2E77BC;
            border-radius: 3px;
        }

        .custom-scrollbar::-webkit-scrollbar-thumb:hover {
            background: #1E5AA8;
        }

        /* Touch-friendly adjustments */
        @media (max-width: 768px) {
            .touch-padding {
                padding-top: 0.75rem;
                padding-bottom: 0.75rem;
            }

            .notification-panel-mobile {
                max-height: 80vh;
                width: 92%;
                margin: 0 auto;
                top: 4rem;
                left: 4%;
                right: 4%;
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
            <a href="index.php" class="flex items-center gap-3 text-gray-900 p-3 rounded-lg menu-active">
                <i class="fas fa-home text-blue-600"></i>
                <span>Dashboard</span>
            </a>
            <a href="../absensi/" class="flex items-center gap-3 text-gray-700 p-3 rounded-lg hover:bg-blue-500/10 transition-colors">
                <i class="fas fa-calendar-check"></i>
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

            <hr class="border-gray-200 my-4">

            <!-- Quick Stats Section -->
            <div class="px-3 py-2">
                <h5 class="text-xs font-medium text-gray-700 uppercase tracking-wider mb-3">Info Cepat</h5>
                <div class="space-y-3">
                    <div class="flex items-center justify-between text-xs">
                        <span class="text-gray-700">Total Siswa</span>
                        <span class="font-medium text-gray-900"><?= $total_students ?></span>
                    </div>
                    <div class="flex items-center justify-between text-xs">
                        <span class="text-gray-700">Menunggu Persetujuan</span>
                        <span class="font-medium <?= $pending > 0 ? 'text-blue-600' : 'text-green-400' ?>"><?= $pending ?></span>
                    </div>
                </div>
            </div>

            <div class="pt-2 mt-auto">
                <a href="../logout.php" class="flex items-center gap-3 text-gray-700 p-3 rounded-lg hover:bg-red-500/10 hover:text-red-500 transition-colors">
                    <i class="fas fa-sign-out-alt"></i>
                    <span>Logout</span>
                </a>
            </div>
        </nav>
    </aside>

    <!-- Main Content -->
    <main class="lg:ml-64 min-h-screen bg-gradient-to-br from-white to-gray-50">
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
                <!-- Mobile notification button -->
                <div class="relative">
                    <button onclick="toggleNotifications()" class="p-2 rounded-lg hover:bg-gray-50" aria-label="Notifications">
                        <i class="fas fa-bell text-blue-600"></i>
                        <?php if (count($notifications) > 0): ?>
                            <span class="absolute -top-1 -right-1 bg-red-500 text-gray-900 text-xs rounded-full h-5 w-5 flex items-center justify-center notification-counter">
                                <?= count($notifications) ?>
                            </span>
                        <?php endif; ?>
                    </button>
                </div>
                <!-- User photo -->
                <img src="../../<?= $_SESSION['admin_photo'] ?: '../../assets/default/photo-profile.png' ?>"
                    alt="Admin" class="h-8 w-8 rounded-full object-cover border border-blue-300">
            </div>
        </div>

        <div class="p-4 md:p-8">
            <div class="max-w-7xl mx-auto">
                <!-- Header - Now responsive -->
                <header class="flex flex-wrap justify-between items-center mb-6 lg:mb-8">
                    <div class="w-full sm:w-auto mb-4 sm:mb-0">
                        <h1 class="text-xl md:text-2xl font-bold">Dashboard</h1>
                        <p class="text-gray-700">Overview sistem absensi</p>
                    </div>
                    <div class="flex items-center gap-4">   
                        <!-- Notification Button - Hidden on mobile since we have it in the header -->
                        <div class="relative hidden lg:block">
                            <button onclick="toggleNotifications()"
                                class="px-4 py-2 rounded-lg glass-effect hover:bg-blue-500/10 transition-colors">
                                <i class="fas fa-bell text-blue-600"></i>
                                <?php if (count($notifications) > 0): ?>
                                    <span class="absolute -top-1 -right-1 bg-red-500 text-gray-900 text-xs rounded-full h-5 w-5 flex items-center justify-center notification-counter">
                                        <?= count($notifications) ?>
                                    </span>
                                <?php endif; ?>
                            </button>
                        </div>
                        <div class="hidden lg:flex items-center gap-3 px-4 py-2 rounded-lg glass-effect">
                            <img src="../../<?= $_SESSION['admin_photo'] ?: '../../assets/default/photo-profile.png' ?>"
                                alt="Admin" class="h-8 w-8 rounded-full object-cover">
                            <span class="text-sm"><?= $_SESSION['admin_name'] ?></span>
                        </div>
                    </div>
                </header>

                <!-- Notification Panel - Now responsive on mobile -->
                <div id="notificationPanel"
                    class="hidden fixed lg:absolute right-0 mt-2 w-[95%] sm:w-96 glass-effect rounded-xl shadow-2xl z-50 
                            notification-panel-mobile lg:w-96 lg:right-0 lg:top-auto">
                    <div class="p-4 border-b border-blue-100 flex justify-between items-center">
                        <h3 class="font-semibold">Notifikasi Pending</h3>
                        <div class="notification-badge">
                            <?php if (count($notifications) > 0): ?>
                                <span class="text-xs bg-red-500/10 text-red-500 px-2 py-1 rounded-full border border-red-500/20">
                                    <span class="notification-count"><?= count($notifications) ?></span> permintaan
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div id="notificationList" class="max-h-[60vh] lg:max-h-[480px] overflow-y-auto custom-scrollbar">
                        <?php if (count($notifications) > 0): ?>
                            <?php foreach ($notifications as $notif): ?>
                                <div class="p-4 border-b border-blue-100 hover:bg-blue-500/10 transition-colors notification-item"
                                    data-notif-id="<?= $notif['id'] ?>">
                                    <div class="flex gap-3">
                                        <img src="../../<?= $notif['foto_profil'] ?>"
                                            class="h-10 w-10 rounded-full object-cover"
                                            alt="<?= htmlspecialchars($notif['nama_lengkap']) ?>">
                                        <div class="flex-1">
                                            <p class="font-medium"><?= htmlspecialchars($notif['nama_lengkap']) ?></p>
                                            <p class="text-sm text-gray-700 mt-0.5">
                                                Mengajukan <?= strtolower($notif['status']) ?>
                                                <span class="text-gray-500">
                                                    • <?= date('H:i', strtotime($notif['created_at'])) ?>
                                                </span>
                                            </p>
                                            <?php if ($notif['keterangan']): ?>
                                                <p class="text-sm text-gray-700 mt-1">
                                                    "<?= htmlspecialchars($notif['keterangan']) ?>"
                                                </p>
                                            <?php endif; ?>
                                            <?php if ($notif['bukti_foto']): ?>
                                                <img src="../../<?= $notif['bukti_foto'] ?>"
                                                    class="mt-2 rounded-lg w-full h-32 object-cover"
                                                    alt="Bukti">
                                            <?php endif; ?>
                                            <div class="flex gap-2 mt-3">
                                                <button onclick="handleAbsence(<?= $notif['id'] ?>, 'approve')"
                                                    class="flex-1 py-1.5 rounded-lg bg-green-500/10 text-green-500 
                                                           hover:bg-green-500/20 transition-colors text-sm touch-padding">
                                                    <i class="fas fa-check mr-1"></i> Setujui
                                                </button>
                                                <button onclick="handleAbsence(<?= $notif['id'] ?>, 'reject')"
                                                    class="flex-1 py-1.5 rounded-lg bg-red-500/10 text-red-500 
                                                           hover:bg-red-500/20 transition-colors text-sm touch-padding">
                                                    <i class="fas fa-times mr-1"></i> Tolak
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="p-8 text-center text-gray-700 empty-notification">
                                <i class="fas fa-check-circle text-2xl mb-2"></i>
                                <p class="text-sm">Tidak ada notifikasi pending</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Statistics Grid - Now responsive with smaller screens support -->
                <div class="grid grid-cols-2 lg:grid-cols-5 gap-3 md:gap-6 mb-6 md:mb-8 stat-grid">
                    <!-- Hadir Card -->
                    <div class="glass-effect rounded-xl p-4 md:p-6 hover:bg-blue-50 transition-all duration-300 transform hover:scale-[1.02] hover:shadow-lg hover:shadow-green-800/10 cursor-pointer" data-stat="hadir">
                        <div class="flex justify-between items-start">
                            <div>
                                <p class="text-gray-700 text-sm font-medium mb-1">Total Hadir</p>
                                <h3 class="text-2xl font-bold stat-value"><?= $stats['hadir'] ?></h3>
                            </div>
                            <div class="h-10 w-10 md:h-12 md:w-12 rounded-xl bg-gradient-to-br from-green-500/30 to-green-700/30 flex items-center justify-center shadow-md">
                                <i class="fas fa-check text-green-400 text-lg"></i>
                            </div>
                        </div>
                        <div class="mt-3 md:mt-4 text-sm stat-change">
                            <?php if ($percentage_changes['hadir'] > 0): ?>
                                <!-- Positive change - green -->
                                <span class="flex items-center">
                                    <i class="fas fa-arrow-up text-green-400 mr-1"></i>
                                    <span class="text-green-400">+<?= abs($percentage_changes['hadir']) ?>% dari kemarin</span>
                                </span>
                            <?php elseif ($percentage_changes['hadir'] < 0): ?>
                                <!-- Negative change - red -->
                                <span class="flex items-center">
                                    <i class="fas fa-arrow-down text-red-400 mr-1"></i>
                                    <span class="text-red-400">-<?= abs($percentage_changes['hadir']) ?>% dari kemarin</span>
                                </span>
                            <?php else: ?>
                                <span class="flex items-center">
                                    <i class="fas fa-minus text-gray-700 mr-1"></i>
                                    <span class="text-gray-700">Sama dengan kemarin</span>
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Sakit Card -->
                    <div class="glass-effect rounded-xl p-4 md:p-6 hover:bg-blue-50 transition-all duration-300 transform hover:scale-[1.02] hover:shadow-lg hover:shadow-yellow-800/10 cursor-pointer" data-stat="sakit">
                        <div class="flex justify-between items-start">
                            <div>
                                <p class="text-gray-700 text-sm font-medium mb-1">Total Sakit</p>
                                <h3 class="text-2xl font-bold stat-value"><?= $stats['sakit'] ?></h3>
                            </div>
                            <div class="h-10 w-10 md:h-12 md:w-12 rounded-xl bg-gradient-to-br from-blue-500/20 to-blue-700/20 flex items-center justify-center shadow-md">
                                <i class="fas fa-hospital text-blue-600 text-lg"></i>
                            </div>
                        </div>
                        <div class="mt-3 md:mt-4 text-sm stat-change">
                            <?php if ($percentage_changes['sakit'] > 0): ?>
                                <span class="flex items-center">
                                    <i class="fas fa-arrow-up text-green-400 mr-1"></i>
                                    <span class="text-green-400">+<?= abs($percentage_changes['sakit']) ?>% dari kemarin</span>
                                </span>
                            <?php elseif ($percentage_changes['sakit'] < 0): ?>
                                <span class="flex items-center">
                                    <i class="fas fa-arrow-down text-red-400 mr-1"></i>
                                    <span class="text-red-400">-<?= abs($percentage_changes['sakit']) ?>% dari kemarin</span>
                                </span>
                            <?php else: ?>
                                <span class="flex items-center">
                                    <i class="fas fa-minus text-gray-700 mr-1"></i>
                                    <span class="text-gray-700">Sama dengan kemarin</span>
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Izin Card -->
                    <div class="glass-effect rounded-xl p-4 md:p-6 hover:bg-blue-50 transition-all duration-300 transform hover:scale-[1.02] hover:shadow-lg hover:shadow-yellow-800/10 cursor-pointer" data-stat="izin">
                        <div class="flex justify-between items-start">
                            <div>
                                <p class="text-gray-700 text-sm font-medium mb-1">Total Izin</p>
                                <h3 class="text-2xl font-bold stat-value"><?= $stats['izin'] ?></h3>
                            </div>
                            <div class="h-10 w-10 md:h-12 md:w-12 rounded-xl bg-gradient-to-br from-blue-500/20 to-blue-800/20 flex items-center justify-center shadow-md">
                                <i class="fas fa-clipboard-list text-blue-600 text-lg"></i>
                            </div>
                        </div>
                        <div class="mt-3 md:mt-4 text-sm stat-change">
                            <?php if ($percentage_changes['izin'] > 0): ?>
                                <span class="flex items-center">
                                    <i class="fas fa-arrow-up text-green-400 mr-1"></i>
                                    <span class="text-green-400">+<?= abs($percentage_changes['izin']) ?>% dari kemarin</span>
                                </span>
                            <?php elseif ($percentage_changes['izin'] < 0): ?>
                                <span class="flex items-center">
                                    <i class="fas fa-arrow-down text-red-400 mr-1"></i>
                                    <span class="text-red-400">-<?= abs($percentage_changes['izin']) ?>% dari kemarin</span>
                                </span>
                            <?php else: ?>
                                <span class="flex items-center">
                                    <i class="fas fa-minus text-gray-700 mr-1"></i>
                                    <span class="text-gray-700">Sama dengan kemarin</span>
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Terlambat Card -->
                    <div class="glass-effect rounded-xl p-4 md:p-6 hover:bg-blue-50 transition-all duration-300 transform hover:scale-[1.02] hover:shadow-lg hover:shadow-orange-800/10 cursor-pointer" data-stat="terlambat">
                        <div class="flex justify-between items-start">
                            <div>
                                <p class="text-gray-700 text-sm font-medium mb-1">Total Terlambat</p>
                                <h3 class="text-2xl font-bold stat-value"><?= $stats['terlambat'] ?></h3>
                            </div>
                            <div class="h-10 w-10 md:h-12 md:w-12 rounded-xl bg-gradient-to-br from-orange-500/30 to-orange-700/30 flex items-center justify-center shadow-md">
                                <i class="fas fa-clock text-orange-400 text-lg"></i>
                            </div>
                        </div>
                        <div class="mt-3 md:mt-4 text-sm stat-change">
                            <?php if ($percentage_changes['terlambat'] > 0): ?>
                                <span class="flex items-center">
                                    <i class="fas fa-arrow-up text-green-400 mr-1"></i>
                                    <span class="text-green-400">+<?= abs($percentage_changes['terlambat']) ?>% dari kemarin</span>
                                </span>
                            <?php elseif ($percentage_changes['terlambat'] < 0): ?>
                                <span class="flex items-center">
                                    <i class="fas fa-arrow-down text-red-400 mr-1"></i>
                                    <span class="text-red-400">-<?= abs($percentage_changes['terlambat']) ?>% dari kemarin</span>
                                </span>
                            <?php else: ?>
                                <span class="flex items-center">
                                    <i class="fas fa-minus text-gray-700 mr-1"></i>
                                    <span class="text-gray-700">Sama dengan kemarin</span>
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Alpha Card -->
                    <div class="glass-effect rounded-xl p-4 md:p-6 hover:bg-blue-50 transition-all duration-300 transform hover:scale-[1.02] hover:shadow-lg hover:shadow-red-800/10 cursor-pointer" data-stat="alpha">
                        <div class="flex justify-between items-start">
                            <div>
                                <p class="text-gray-700 text-sm font-medium mb-1">Total Alpha</p>
                                <h3 class="text-2xl font-bold stat-value"><?= $stats['alpha'] ?></h3>
                            </div>
                            <div class="h-10 w-10 md:h-12 md:w-12 rounded-xl bg-gradient-to-br from-red-500/30 to-red-700/30 flex items-center justify-center shadow-md">
                                <i class="fas fa-user-times text-red-400 text-lg"></i>
                            </div>
                        </div>
                        <div class="mt-3 md:mt-4 text-sm stat-change">
                            <?php if ($percentage_changes['alpha'] > 0): ?>
                                <span class="flex items-center">
                                    <i class="fas fa-arrow-up text-green-400 mr-1"></i>
                                    <span class="text-green-400">+<?= abs($percentage_changes['alpha']) ?>% dari kemarin</span>
                                </span>
                            <?php elseif ($percentage_changes['alpha'] < 0): ?>
                                <span class="flex items-center">
                                    <i class="fas fa-arrow-down text-red-400 mr-1"></i>
                                    <span class="text-red-400">-<?= abs($percentage_changes['alpha']) ?>% dari kemarin</span>
                                </span>
                            <?php else: ?>
                                <span class="flex items-center">
                                    <i class="fas fa-minus text-gray-700 mr-1"></i>
                                    <span class="text-gray-700">Sama dengan kemarin</span>
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Jadwal PKL -->
                <div class="glass-effect rounded-xl p-4 md:p-6 mb-6">
                    <h3 class="text-lg font-semibold mb-1 md:mb-2">Jadwal PKL</h3>
                    <?php if ($angkatan_aktif): ?>
                        <p class="text-xs text-gray-500 mb-3 md:mb-4">
                            Angkatan aktif: <span class="font-medium text-gray-700"><?= htmlspecialchars(angkatan_label($angkatan_aktif['mulai'], $angkatan_aktif['selesai'])) ?></span>
                            &middot; <?= (int)$angkatan_aktif['total'] ?> peserta
                        </p>
                    <?php else: ?>
                        <div class="mb-3 md:mb-4"></div>
                    <?php endif; ?>
                    <?php if ($pkl_pesan): ?>
                        <p class="text-sm text-green-700 bg-green-50 border border-green-200 rounded-lg px-3 py-2 mb-4"><?= htmlspecialchars($pkl_pesan) ?></p>
                    <?php endif; ?>
                    <form method="POST" class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <input type="hidden" name="simpan_jadwal" value="1">
                        <div>
                            <label class="block text-xs text-gray-500 mb-1" for="pkl_mulai">Mulai</label>
                            <input type="date" id="pkl_mulai" name="pkl_mulai" value="<?= htmlspecialchars($pkl_mulai) ?>"
                                class="w-full bg-gray-50 border border-gray-200 rounded-lg px-3 py-2 text-sm text-gray-900 focus:outline-none focus:border-blue-500">
                        </div>
                        <div>
                            <label class="block text-xs text-gray-500 mb-1" for="pkl_selesai">Selesai</label>
                            <input type="date" id="pkl_selesai" name="pkl_selesai" value="<?= htmlspecialchars($pkl_selesai) ?>"
                                class="w-full bg-gray-50 border border-gray-200 rounded-lg px-3 py-2 text-sm text-gray-900 focus:outline-none focus:border-blue-500">
                        </div>
                        <div class="sm:col-span-2 flex justify-end">
                            <button type="submit" class="px-5 py-2.5 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-sm font-medium">
                                <i class="fas fa-save mr-2"></i>Simpan & Terapkan
                            </button>
                        </div>
                    </form>
                    <p class="text-xs text-gray-500 mt-2">
                        <?php if ($jumlah_angkatan > 1): ?>
                            Perubahan hanya berlaku untuk angkatan aktif (termasuk reschedule dari sekolah). Angkatan sebelumnya tidak ikut berubah.
                        <?php else: ?>
                            Perubahan diterapkan ke semua siswa, termasuk reschedule dari sekolah.
                        <?php endif; ?>
                    </p>
                </div>

                <!-- Jadwal Absensi Harian -->
                <div class="glass-effect rounded-xl p-4 md:p-6 mb-6">
                    <h3 class="text-lg font-semibold mb-1 md:mb-2">Jadwal Absensi Harian</h3>
                    <p class="text-xs text-gray-500 mb-3 md:mb-4">
                        Batas absen Hadir jam <span class="font-medium text-gray-700"><?= htmlspecialchars($jam_absensi['cutoff']) ?> WIB</span>
                        (jam <?= htmlspecialchars($jam_absensi['batas']) ?> + toleransi <?= (int)$jam_absensi['toleransi'] ?> menit).
                        Lewat dari itu, siswa yang belum absen langsung dicatat <span class="font-medium text-orange-600">Terlambat</span>.
                    </p>
                    <?php if ($jam_absensi_pesan): ?>
                        <p class="text-sm <?= strpos($jam_absensi_pesan, 'tidak valid') !== false || strpos($jam_absensi_pesan, 'harus') !== false ? 'text-red-700 bg-red-50 border-red-200' : 'text-green-700 bg-green-50 border-green-200' ?> border rounded-lg px-3 py-2 mb-4">
                            <?= htmlspecialchars($jam_absensi_pesan) ?>
                        </p>
                    <?php endif; ?>
                    <form method="POST" class="grid grid-cols-1 sm:grid-cols-3 gap-4 items-end">
                        <input type="hidden" name="simpan_jam_absensi" value="1">
                        <div>
                            <label class="block text-xs text-gray-500 mb-1" for="jam_absen_batas">Batas Jam Absen</label>
                            <input type="time" id="jam_absen_batas" name="jam_absen_batas" value="<?= htmlspecialchars($jam_absensi['batas']) ?>" required
                                class="w-full bg-gray-50 border border-gray-200 rounded-lg px-3 py-2 text-sm text-gray-900 focus:outline-none focus:border-blue-500">
                        </div>
                        <div>
                            <label class="block text-xs text-gray-500 mb-1" for="jam_absen_toleransi">Toleransi (menit)</label>
                            <input type="number" id="jam_absen_toleransi" name="jam_absen_toleransi" value="<?= (int)$jam_absensi['toleransi'] ?>" min="0" max="120" required
                                class="w-full bg-gray-50 border border-gray-200 rounded-lg px-3 py-2 text-sm text-gray-900 focus:outline-none focus:border-blue-500">
                        </div>
                        <div class="flex sm:justify-end">
                            <button type="submit" class="w-full sm:w-auto px-5 py-2.5 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-sm font-medium">
                                <i class="fas fa-save mr-2"></i>Simpan Jadwal
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Belum Hadir Hari Ini -->
                <div class="glass-effect rounded-xl p-4 md:p-6 mb-6">
                    <div class="flex flex-wrap items-start justify-between gap-2 mb-1">
                        <h3 class="text-lg font-semibold">Belum Hadir Hari Ini</h3>
                        <span class="px-2.5 py-1 rounded-full text-xs font-semibold <?= count($belum_hadir) > 0 ? 'bg-orange-100 text-orange-700 border border-orange-200' : 'bg-green-100 text-green-700 border border-green-200' ?>">
                            <?= count($belum_hadir) ?> siswa
                        </span>
                    </div>
                    <p class="text-xs text-gray-500 mb-3">
                        Daftar siswa yang belum absen sampai batas <?= htmlspecialchars($jam_absensi['cutoff']) ?> WIB.
                        Siswa di bawah ini otomatis muncul di data absensi dengan status Terlambat.
                    </p>

                    <?php if (count($belum_hadir) === 0): ?>
                        <div class="p-4 rounded-lg bg-green-50 border border-green-200 text-green-700 text-sm flex items-center">
                            <i class="fas fa-check-circle mr-2"></i>
                            Semua peserta PKL sudah absen atau sudah tercatat hari ini.
                        </div>
                    <?php else: ?>
                        <div class="max-h-80 overflow-y-auto divide-y divide-gray-100">
                            <?php foreach ($belum_hadir as $b): ?>
                                <?php
                                $otomatis = $b['absensi_id'] !== null;
                                $link_detail = $otomatis
                                    ? '../absensi/detail.php?id=' . (int)$b['absensi_id']
                                    : '../siswa/detail.php?id=' . (int)$b['siswa_id'];
                                ?>
                                <a href="<?= $link_detail ?>" class="flex items-start gap-3 py-2.5 px-1 hover:bg-blue-50 rounded-lg transition-colors">
                                    <span class="w-9 h-9 rounded-full bg-blue-100 text-blue-700 flex items-center justify-center text-sm font-bold shrink-0">
                                        <?= htmlspecialchars(strtoupper(substr($b['nama_lengkap'], 0, 1))) ?>
                                    </span>
                                    <span class="min-w-0 flex-1">
                                        <span class="block text-sm font-medium text-gray-900 leading-snug break-words"><?= htmlspecialchars($b['nama_lengkap']) ?></span>
                                        <span class="block text-xs text-gray-500 leading-snug break-words">
                                            <?= htmlspecialchars($b['sekolah'] ?: 'Tanpa sekolah') ?>
                                            <?php if (!empty($b['kelas'])): ?>&middot; <?= htmlspecialchars($b['kelas']) ?><?php endif; ?>
                                        </span>
                                    </span>
                                    <span class="text-right shrink-0 whitespace-nowrap">
                                        <?php if ($otomatis): ?>
                                            <span class="block text-xs font-semibold text-orange-600">Terlambat otomatis</span>
                                            <span class="block text-xs text-gray-500"><?= $b['jam_masuk'] ? date('H:i', strtotime($b['jam_masuk'])) : '-' ?> WIB</span>
                                        <?php else: ?>
                                            <span class="block text-xs font-semibold text-gray-500">Belum absen</span>
                                            <span class="block text-xs text-gray-400">- WIB</span>
                                        <?php endif; ?>
                                    </span>
                                    <i class="fas fa-chevron-right text-xs text-gray-400 mt-2 shrink-0"></i>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Charts & Activities Grid - Now responsive -->
                <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                    <!-- Chart - Now adaptive to mobile -->
                    <div class="glass-effect rounded-xl p-4 md:p-6 lg:col-span-2">
                        <h3 class="text-lg font-semibold mb-3 md:mb-4">Statistik Kehadiran Mingguan</h3>
                        <div class="relative h-[300px] md:h-[400px]">
                            <canvas id="attendanceChart"></canvas>
                            <!-- Debug info -->
                            <div class="text-xs text-gray-500 mt-2 debug-info hidden">
                                <p>Data points: <span id="debug-count">0</span></p>
                            </div>
                        </div>
                    </div>

                    <!-- Recent Activities - Now fully responsive -->
                    <div class="glass-effect rounded-xl overflow-hidden">
                        <div class="bg-gradient-to-r from-blue-600/15 to-blue-500/5 p-4 border-b border-gray-200">
                            <h3 class="text-lg font-semibold flex items-center">
                                <i class="fas fa-history text-blue-600 mr-2"></i>
                                Aktivitas Terkini
                            </h3>
                        </div>

                        <!-- Activities list with improved spacing -->
                        <div class="divide-y divide-gray-200 max-h-[300px] md:max-h-[440px] overflow-y-auto custom-scrollbar">
                            <?php foreach ($activities as $index => $activity): ?>
                                <div class="p-4 hover:bg-blue-500/10 transition-colors">
                                    <div class="flex gap-3">
                                        <!-- User Avatar with Activity Type Indicator -->
                                        <div class="shrink-0">
                                            <div class="relative">
                                                <img src="../../<?= $activity['user_photo'] ?>" alt="User"
                                                    class="h-10 w-10 rounded-full object-cover border-2 border-blue-200 shadow-md">
                                                <?php
                                                $activityTypeIcons = [
                                                    'login' => 'fa-sign-in-alt bg-green-500/20 text-green-400',
                                                    'logout' => 'fa-sign-out-alt bg-orange-500/20 text-orange-400',
                                                    'create' => 'fa-plus bg-blue-500/20 text-blue-600',
                                                    'update' => 'fa-pen bg-blue-500/15 text-blue-600',
                                                    'delete' => 'fa-trash bg-red-500/20 text-red-400',
                                                    'approval' => 'fa-check-circle bg-blue-500/15 text-blue-600',
                                                ];

                                                $iconClass = $activityTypeIcons[$activity['activity_type']] ?? 'fa-circle bg-gray-100 text-gray-700';
                                                ?>
                                                <span class="absolute -bottom-1 -right-1 rounded-full p-1 <?= explode(' ', $iconClass)[1] ?>">
                                                    <i class="fas <?= explode(' ', $iconClass)[0] ?> text-xs <?= explode(' ', $iconClass)[2] ?>"></i>
                                                </span>
                                            </div>
                                        </div>

                                        <!-- Activity Content -->
                                        <div class="flex-1">
                                            <div class="flex items-start justify-between">
                                                <!-- Activity Description -->
                                                <p class="text-gray-700 text-sm pr-8"><?= htmlspecialchars($activity['description']) ?></p>

                                                <!-- "New" Badge - Only for first item -->
                                                <?php if ($index === 0): ?>
                                                    <span class="px-1.5 py-0.5 bg-blue-500/15 text-blue-600 text-xs rounded border border-blue-200 ml-2 shrink-0">
                                                        Baru
                                                    </span>
                                                <?php endif; ?>
                                            </div>

                                            <!-- User Name and Time -->
                                            <div class="flex justify-between items-center mt-2">
                                                <p class="text-blue-600 text-xs font-medium"><?= htmlspecialchars($activity['user_name']) ?></p>
                                                <div class="flex items-center text-gray-500 text-xs">
                                                    <i class="fas fa-clock mr-1 text-gray-500"></i>
                                                    <?= $activity['time'] ?>
                                                </div>
                                            </div>

                                            <?php if (!empty($activity['pending_absensi_id'])): ?>
                                                <?php $pid = (int)$activity['pending_absensi_id']; ?>
                                                <div class="mt-2 flex flex-wrap items-center gap-2" data-activity-pending="<?= $pid ?>">
                                                    <span class="text-xs px-2 py-0.5 rounded-full bg-amber-100 text-amber-700 border border-amber-200">Menunggu persetujuan</span>
                                                    <button type="button" onclick="handleAbsence(<?= $pid ?>, 'approve')"
                                                        class="text-xs px-2.5 py-1 rounded-lg bg-green-500/10 text-green-700 hover:bg-green-500/20 transition-colors">
                                                        <i class="fas fa-check mr-1"></i>Setujui
                                                    </button>
                                                    <button type="button" onclick="handleAbsence(<?= $pid ?>, 'reject')"
                                                        class="text-xs px-2.5 py-1 rounded-lg bg-red-500/10 text-red-600 hover:bg-red-500/20 transition-colors">
                                                        <i class="fas fa-times mr-1"></i>Tolak
                                                    </button>
                                                    <a href="../absensi/detail.php?id=<?= $pid ?>" class="text-xs text-blue-600 hover:text-blue-700">Lihat bukti</a>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>

                            <?php if (empty($activities)): ?>
                                <div class="p-8 text-center text-gray-700">
                                    <i class="fas fa-history text-4xl mb-3 opacity-30"></i>
                                    <p>Belum ada aktivitas</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Additional Statistics - Improved UI and made responsive -->
                <div class="mt-6">
                    <h3 class="text-lg font-semibold mb-4 flex items-center">
                        <i class="fas fa-chart-bar text-blue-600 mr-2"></i>
                        Statistik Bulanan
                    </h3>
                    <div class="glass-effect rounded-xl p-4 md:p-6">
                        <!-- Chart container with fixed dimensions -->
                        <div class="h-[250px] md:h-[300px] w-full relative">
                            <canvas id="monthlyChart"></canvas>
                        </div>
                    </div>
                </div>
            </div>
    </main>

    <script>
        // Chart initialization for weekly data
        const ctx = document.getElementById('attendanceChart').getContext('2d');
        const weeklyData = <?= json_encode($weeklyStats) ?>;

        console.log('Weekly data:', weeklyData); // Add debugging

        function preprocessChartData(data) {
            // Create a map of all dates in the dataset
            const dateMap = {};

            // Handle empty data case
            if (!data || data.length === 0) {
                return {
                    dates: ['Today'],
                    result: {
                        'Hadir': [0],
                        'Sakit': [0],
                        'Izin': [0],
                        'Terlambat': [0],
                        'Alpha': [0]
                    }
                };
            }

            data.forEach(item => {
                if (!dateMap[item.date_label]) {
                    dateMap[item.date_label] = {
                        date: item.date_label
                    };
                }
            });

            // Get unique dates and statuses
            const dates = Object.keys(dateMap).sort();
            const statuses = ['Hadir', 'Sakit', 'Izin', 'Terlambat', 'Alpha'];

            // Create a structured dataset for the chart
            const result = {};
            statuses.forEach(status => {
                result[status] = dates.map(date => {
                    const match = data.find(item =>
                        item.date_label === date &&
                        item.status === status
                    );
                    return match ? parseInt(match.count) : 0;
                });
            });

            console.log('Preprocessed:', {
                dates,
                result
            }); // Add debugging
            return {
                dates,
                result
            };
        }

        function initChart() {
            const {
                dates,
                result
            } = preprocessChartData(weeklyData);

            // Debug info
            document.getElementById('debug-count').textContent = dates.length;

            const statusColors = {
                'Hadir': '#10B981',
                'Sakit': '#A16207',
                'Izin': '#1E5AA8',
                'Terlambat': '#F97316',
                'Alpha': '#EF4444'
            };

            // Create datasets
            const datasets = [];

            for (const status in result) {
                if (result.hasOwnProperty(status)) {
                    datasets.push({
                        label: status,
                        data: result[status],
                        backgroundColor: statusColors[status] + '20',
                        borderColor: statusColors[status],
                        tension: 0.4,
                        fill: true,
                        pointBackgroundColor: statusColors[status],
                        pointRadius: 4,
                        pointHoverRadius: 6
                    });
                }
            }

            const chartConfig = {
                type: 'line',
                data: {
                    labels: dates,
                    datasets: datasets
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: {
                        intersect: false,
                        mode: 'index'
                    },
                    scales: {
                        y: {
                            beginAtZero: true,
                            grid: {
                                color: 'rgba(15, 23, 42, 0.08)'
                            },
                            ticks: {
                                color: '#9CA3AF',
                                font: {
                                    size: 11
                                }
                            }
                        },
                        x: {
                            grid: {
                                color: 'rgba(15, 23, 42, 0.08)'
                            },
                            ticks: {
                                color: '#9CA3AF',
                                font: {
                                    size: 11
                                }
                            }
                        }
                    },
                    plugins: {
                        legend: {
                            position: 'top',
                            labels: {
                                color: '#9CA3AF',
                                usePointStyle: true,
                                font: {
                                    size: 12
                                }
                            }
                        },
                        tooltip: {
                            backgroundColor: '#ffffff',
                            titleColor: '#1F2A44',
                            bodyColor: '#1F2A44',
                            padding: 12,
                            borderColor: '#BFDBFE',
                            borderWidth: 1,
                            displayColors: true,
                            usePointStyle: true
                        }
                    }
                }
            };

            // Destroy existing chart if it exists
            if (window.attendanceChart instanceof Chart) {
                window.attendanceChart.destroy();
            }

            // Create new chart
            window.attendanceChart = new Chart(ctx, chartConfig);

            // Also update monthly chart with real data
            initMonthlyChart();
        }

        // Separate function for monthly chart with improved styling
        function initMonthlyChart() {
            const monthlyCtx = document.getElementById('monthlyChart').getContext('2d');

            // Fetch monthly data from API
            fetch('../api/get_monthly_stats.php')
                .then(response => {
                    if (!response.ok) {
                        throw new Error('Network response was not ok');
                    }
                    return response.json();
                })
                .then(monthlyStats => {
                    console.log('Monthly stats:', monthlyStats);

                    // Extract data from API response
                    const labels = monthlyStats.map(item => item.month);
                    const data = monthlyStats.map(item => item.percentage);

                    const monthlyConfig = {
                        type: 'bar',
                        data: {
                            labels: labels,
                            datasets: [{
                                label: 'Kehadiran',
                                data: data,
                                backgroundColor: '#EFF6FF', // tema biru
                                borderColor: '#2E77BC',
                                borderWidth: 2,
                                borderRadius: 4, // Rounded bars
                                barThickness: 18, // Consistent bar width
                                maxBarThickness: 30
                            }]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            layout: {
                                padding: {
                                    top: 10,
                                    right: 20,
                                    bottom: 10,
                                    left: 10
                                }
                            },
                            scales: {
                                y: {
                                    beginAtZero: true,
                                    grid: {
                                        color: 'rgba(15, 23, 42, 0.08)'
                                    },
                                    ticks: {
                                        color: '#9CA3AF',
                                        font: {
                                            size: 11
                                        },
                                        callback: function(value) {
                                            return value + '%';
                                        }
                                    },
                                    max: 100
                                },
                                x: {
                                    grid: {
                                        display: false // Hide vertical gridlines
                                    },
                                    ticks: {
                                        color: '#9CA3AF',
                                        font: {
                                            size: 11
                                        }
                                    }
                                }
                            },
                            plugins: {
                                legend: {
                                    display: false
                                },
                                tooltip: {
                                    backgroundColor: '#ffffff',
                                    titleColor: '#1F2A44',
                                    bodyColor: '#1F2A44',
                                    padding: 12,
                                    borderColor: '#BFDBFE',
                                    borderWidth: 1,
                                    callbacks: {
                                        label: function(context) {
                                            return `Kehadiran: ${context.parsed.y}%`;
                                        }
                                    }
                                }
                            }
                        }
                    };

                    // Destroy existing chart if it exists
                    if (window.monthlyChart instanceof Chart) {
                        window.monthlyChart.destroy();
                    }

                    // Create new chart
                    window.monthlyChart = new Chart(monthlyCtx, monthlyConfig);
                })
                .catch(error => {
                    console.error('Error fetching monthly stats:', error);
                    // Use fallback data
                    const fallbackLabels = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun'];
                    const fallbackData = [85, 88, 92, 78, 90, 82];

                    const fallbackConfig = {
                        type: 'bar',
                        data: {
                            labels: fallbackLabels,
                            datasets: [{
                                label: 'Kehadiran',
                                data: fallbackData,
                                backgroundColor: '#EFF6FF',
                                borderColor: '#2E77BC',
                                borderWidth: 2,
                                borderRadius: 4,
                                barThickness: 18,
                                maxBarThickness: 30
                            }]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            scales: {
                                y: {
                                    beginAtZero: true,
                                    grid: {
                                        color: 'rgba(15, 23, 42, 0.08)'
                                    },
                                    ticks: {
                                        color: '#9CA3AF',
                                        callback: function(value) {
                                            return value + '%';
                                        }
                                    },
                                    max: 100
                                },
                                x: {
                                    grid: {
                                        display: false
                                    },
                                    ticks: {
                                        color: '#9CA3AF'
                                    }
                                }
                            },
                            plugins: {
                                legend: {
                                    display: false
                                },
                                tooltip: {
                                    backgroundColor: '#ffffff',
                                    callbacks: {
                                        label: function(context) {
                                            return `Kehadiran: ${context.parsed.y}%`;
                                        }
                                    }
                                }
                            }
                        }
                    };

                    if (window.monthlyChart instanceof Chart) {
                        window.monthlyChart.destroy();
                    }

                    window.monthlyChart = new Chart(monthlyCtx, fallbackConfig);
                });
        }

        // Initialize charts
        document.addEventListener('DOMContentLoaded', function() {
            try {
                initChart();
            } catch (error) {
                console.error('Error initializing chart:', error);
            }
        });

        // Handle window resize
        let resizeTimer;
        window.addEventListener('resize', () => {
            // Throttle resize events to avoid excessive redraws
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(() => {
                initChart();
            }, 250);
        });

        // Mobile sidebar functions 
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

        // Notification functions
        function toggleNotifications() {
            const panel = document.getElementById('notificationPanel');
            panel.classList.toggle('hidden');

            // On mobile, add extra handling for positioning
            if (window.innerWidth < 768) {
                if (!panel.classList.contains('hidden')) {
                    document.body.classList.add('overflow-hidden');
                } else {
                    document.body.classList.remove('overflow-hidden');
                }
            }
        }

        async function handleAbsence(id, action) {
            try {
                const response = await fetch('../api/approve_absence.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json'
                    },
                    body: JSON.stringify({
                        id,
                        action
                    })
                });

                const data = await response.json();

                if (response.ok) {
                    showToast(
                        action === 'approve' ? 'Absensi berhasil disetujui' : 'Absensi ditolak',
                        action === 'approve' ? 'success' : 'error'
                    );

                    // Remove the notification item
                    const notifItem = document.querySelector(`.notification-item[data-notif-id="${id}"]`);
                    if (notifItem) {
                        notifItem.style.opacity = '0';
                        notifItem.style.height = notifItem.offsetHeight + 'px';
                        setTimeout(() => {
                            notifItem.style.height = '0';
                            notifItem.style.padding = '0';
                            notifItem.style.margin = '0';
                            notifItem.style.overflow = 'hidden';

                            setTimeout(() => {
                                notifItem.remove();

                                // Update notification counter and UI based on remaining items
                                updateNotificationUI(data.remaining);
                            }, 300);
                        }, 300);
                    } else {
                        // Pengajuan tidak ada di panel notifikasi (misalnya disetujui dari Aktivitas Terkini)
                        updateNotificationUI(data.remaining);
                    }

                    // Perbarui tombol di Aktivitas Terkini untuk pengajuan yang sama
                    document.querySelectorAll('[data-activity-pending="' + id + '"]').forEach(el => {
                        el.innerHTML = action === 'approve'
                            ? '<span class="text-xs px-2 py-0.5 rounded-full bg-green-100 text-green-700 border border-green-200">Disetujui</span>'
                            : '<span class="text-xs px-2 py-0.5 rounded-full bg-red-100 text-red-700 border border-red-200">Ditolak</span>';
                    });
                } else {
                    throw new Error(data.error || data.message || 'Terjadi kesalahan');
                }
            } catch (error) {
                console.error('Error:', error);
                showToast(error.message || 'Terjadi kesalahan', 'error');
            }
        }

        function updateNotificationUI(remainingCount) {
            const counter = document.querySelector('.notification-counter');
            const badge = document.querySelector('.notification-badge');
            const countSpan = document.querySelector('.notification-count');
            const notificationList = document.getElementById('notificationList');
            const notificationItems = document.querySelectorAll('.notification-item');

            // If no items left, show the empty state
            if (remainingCount <= 0 || notificationItems.length === 0) {
                // Remove counter badge
                if (counter) counter.remove();

                // Remove count badge
                if (badge) badge.innerHTML = '';

                // Show empty state if not already present
                if (!document.querySelector('.empty-notification')) {
                    notificationList.innerHTML = `
                <div class="p-8 text-center text-gray-700 empty-notification">
                    <i class="fas fa-check-circle text-2xl mb-2"></i>
                    <p class="text-sm">Tidak ada notifikasi pending</p>
                </div>
            `;
                }
            } else {
                // Update counter
                if (counter) {
                    counter.textContent = remainingCount;
                } else {
                    const bellBtn = document.querySelector('button[onclick="toggleNotifications()"]');
                    const newCounter = document.createElement('span');
                    newCounter.className = 'absolute -top-1 -right-1 bg-red-500 text-gray-900 text-xs rounded-full h-5 w-5 flex items-center justify-center notification-counter';
                    newCounter.textContent = remainingCount;
                    bellBtn.appendChild(newCounter);
                }

                // Update badge
                if (countSpan) {
                    countSpan.textContent = remainingCount;
                } else if (badge) {
                    badge.innerHTML = `
                <span class="text-xs bg-red-500/10 text-red-500 px-2 py-1 rounded-full border border-red-500/20">
                    <span class="notification-count">${remainingCount}</span> permintaan
                </span>
            `;
                }
            }
        }

        function showToast(message, type = 'success') {
            const toast = document.createElement('div');
            toast.className = `fixed bottom-4 right-4 px-6 py-3 rounded-lg glass-effect 
          border border-${type === 'success' ? 'green' : 'red'}-500/30 
          text-gray-900 z-50 animate-fade-in-up`;
            toast.innerHTML = `
        <i class="fas fa-${type === 'success' ? 'check' : 'times'} 
           text-${type === 'success' ? 'green' : 'red'}-500 mr-2"></i>
        ${message}
    `;
            document.body.appendChild(toast);

            // Auto remove after 3 seconds
            setTimeout(() => {
                toast.style.opacity = '0';
                toast.style.transform = 'translateY(10px)';
                toast.style.transition = 'opacity 0.3s, transform 0.3s';

                setTimeout(() => {
                    toast.remove();
                }, 300);
            }, 3000);
        }

        // Close notification panel when clicking outside
        document.addEventListener('click', function(event) {
            const panel = document.getElementById('notificationPanel');
            if (panel && !panel.classList.contains('hidden')) {
                const bellBtns = document.querySelectorAll('button[onclick="toggleNotifications()"]');
                let clickedOnButton = false;

                bellBtns.forEach(button => {
                    if (button.contains(event.target)) {
                        clickedOnButton = true;
                    }
                });

                if (!panel.contains(event.target) && !clickedOnButton) {
                    panel.classList.add('hidden');
                    document.body.classList.remove('overflow-hidden');
                }
            }
        });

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
                // Check if notification panel is open and close it
                const notificationPanel = document.getElementById('notificationPanel');
                if (notificationPanel && !notificationPanel.classList.contains('hidden')) {
                    notificationPanel.classList.add('hidden');
                    document.body.classList.remove('overflow-hidden');
                    return;
                }

                // Close sidebar on mobile
                const sidebar = document.getElementById('sidebar');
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

        // Optional: Add a function to refresh dashboard data periodically (every 5 minutes)
        function refreshDashboardData() {
            fetch('../api/dashboard_data.php')
                .then(response => response.json())
                .then(data => {
                    // Update stats
                    if (data.stats) {
                        Object.keys(data.stats).forEach(key => {
                            const card = document.querySelector(`[data-stat="${key}"] .stat-value`);
                            if (card) {
                                card.textContent = data.stats[key];
                            }
                        });
                    }

                    // Update notification count if changed
                    if (data.pending_count !== undefined) {
                        updateNotificationUI(data.pending_count);
                    }
                })
                .catch(error => console.error('Error refreshing data:', error));
        }

        // Start refreshing data every 5 minutes
        setInterval(refreshDashboardData, 5 * 60 * 1000);
    </script>
</body>

</html>