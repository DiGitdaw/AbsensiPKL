<?php
require_once '../../config/database.php';

if (!isset($_SESSION['admin_id'])) {
    http_response_code(401);
    exit(json_encode(['error' => 'Unauthorized']));
}

// Get request body
$data = json_decode(file_get_contents('php://input'), true);

// Satu pengajuan: {id, action}. Banyak sekaligus: {ids: [..], action}.
if (!is_array($data) || !isset($data['action']) || (!isset($data['id']) && !isset($data['ids']))) {
    http_response_code(400);
    exit(json_encode(['error' => 'Missing required parameters']));
}

$action = $data['action']; // 'approve' or 'reject'

if (!in_array($action, ['approve', 'reject'], true)) {
    http_response_code(400);
    exit(json_encode(['error' => 'Invalid action']));
}

$ids = isset($data['ids']) && is_array($data['ids']) ? $data['ids'] : [$data['id']];
$ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($v) {
    return $v > 0;
})));

if (count($ids) === 0 || count($ids) > 200) {
    http_response_code(400);
    exit(json_encode(['error' => 'Invalid ids']));
}

$bulk = isset($data['ids']);

try {
    // Start transaction
    $conn->beginTransaction();

    $approval_status = $action === 'approve' ? 'Approved' : 'Rejected';
    $action_description = $action === 'approve' ? 'menyetujui' : 'menolak';
    $diproses = [];

    foreach ($ids as $id) {
        // Get the attendance record
        $sql = "SELECT a.id, a.siswa_id, a.status, s.nama_lengkap as siswa_name
                FROM absensi a
                JOIN siswa s ON a.siswa_id = s.id
                WHERE a.id = :id AND a.approval_status = 'Pending'";
        $stmt = $conn->prepare($sql);
        $stmt->execute(['id' => $id]);
        $attendance = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$attendance) {
            if (!$bulk) {
                throw new Exception('Invalid attendance request or already processed');
            }
            continue; // pada mode banyak, lewati yang sudah diproses
        }

        // Update the approval status
        $sql = "UPDATE absensi SET approval_status = :status WHERE id = :id";
        $stmt = $conn->prepare($sql);
        $stmt->execute([
            'status' => $approval_status,
            'id' => $id
        ]);

        $diproses[] = $attendance;
    }

    // Log the activity
    if (count($diproses) === 1) {
        $a = $diproses[0];
        $description = "Admin {$_SESSION['admin_name']} {$action_description} pengajuan {$a['status']} dari siswa {$a['siswa_name']}";
    } elseif (count($diproses) > 1) {
        $description = "Admin {$_SESSION['admin_name']} {$action_description} " . count($diproses) . " pengajuan absensi sekaligus";
    } else {
        $description = null;
    }

    if ($description !== null) {
        $sql = "INSERT INTO activity_log (user_type, user_id, activity_type, description)
                VALUES ('admin', :user_id, 'approval', :description)";
        $stmt = $conn->prepare($sql);
        $stmt->execute([
            'user_id' => $_SESSION['admin_id'],
            'description' => $description
        ]);
    }

    // Get remaining pending approval requests
    $sql = "SELECT COUNT(*) as remaining FROM absensi WHERE approval_status = 'Pending'";
    $remaining = $conn->query($sql)->fetch(PDO::FETCH_ASSOC)['remaining'];

    // Commit transaction
    $conn->commit();

    // Return success response
    echo json_encode([
        'success' => true,
        'message' => ucfirst($action === 'approve' ? 'Approved' : 'Rejected') . ' successfully',
        'processed' => count($diproses),
        'remaining' => (int) $remaining
    ]);
} catch (Exception $e) {
    // Roll back transaction on error
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }

    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}
