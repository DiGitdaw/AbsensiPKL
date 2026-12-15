<?php
require_once '../../config/database.php';
require_once '../../vendor/autoload.php'; // Make sure autoload includes dompdf

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Border;
use Dompdf\Dompdf;
use Dompdf\Options;

if (!isset($_SESSION['admin_id'])) {
    header("Location: ../login.php");
    exit();
}

// Get filter parameters
$start_date = $_GET['start_date'] ?? date('Y-m-01');
$end_date = $_GET['end_date'] ?? date('Y-m-t');
$kelas = $_GET['kelas'] ?? '';
$jurusan = $_GET['jurusan'] ?? '';
$siswa_id = $_GET['siswa_id'] ?? '';
$status = $_GET['status'] ?? '';
$format = $_GET['format'] ?? 'pdf'; // Default format is PDF

// ---------------------------------------------------------------------------
// Rekap per sekolah: nama siswa A-Z, tanggal hari pertama sampai terakhir.
// Tombol terpisah, tidak mengubah export PDF detail yang sudah ada.
// ---------------------------------------------------------------------------
if ($format === 'rekap') {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_date)) {
        $start_date = date('Y-m-01');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $end_date)) {
        $end_date = date('Y-m-t');
    }
    if ($start_date > $end_date) {
        [$start_date, $end_date] = [$end_date, $start_date];
    }

    // Daftar siswa sesuai filter, diurutkan per sekolah lalu nama A-Z.
    $siswa_sql = "SELECT s.id, s.nama_lengkap, s.kelas, s.jurusan, s.sekolah
                  FROM siswa s
                  WHERE 1=1";
    $siswa_params = [];

    if ($kelas !== '') {
        $siswa_sql .= " AND s.kelas = :kelas";
        $siswa_params['kelas'] = $kelas;
    }
    if ($jurusan !== '') {
        $siswa_sql .= " AND s.jurusan = :jurusan";
        $siswa_params['jurusan'] = $jurusan;
    }
    if ($siswa_id !== '') {
        $siswa_sql .= " AND s.id = :siswa_id";
        $siswa_params['siswa_id'] = $siswa_id;
    }

    $siswa_sql .= " ORDER BY s.sekolah IS NULL, s.sekolah ASC, s.nama_lengkap ASC";
    $siswa_stmt = $conn->prepare($siswa_sql);
    $siswa_stmt->execute($siswa_params);
    $daftar_siswa = $siswa_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Absensi dalam rentang tanggal, satu status per siswa per hari.
    $absen_sql = "SELECT a.siswa_id, a.tanggal, a.status
                  FROM absensi a
                  JOIN siswa s ON s.id = a.siswa_id
                  WHERE a.tanggal BETWEEN :start_date AND :end_date
                    AND a.approval_status <> 'Rejected'";
    $absen_params = [
        'start_date' => $start_date,
        'end_date' => $end_date,
    ];

    if ($kelas !== '') {
        $absen_sql .= " AND s.kelas = :kelas";
        $absen_params['kelas'] = $kelas;
    }
    if ($jurusan !== '') {
        $absen_sql .= " AND s.jurusan = :jurusan";
        $absen_params['jurusan'] = $jurusan;
    }
    if ($siswa_id !== '') {
        $absen_sql .= " AND a.siswa_id = :siswa_id";
        $absen_params['siswa_id'] = $siswa_id;
    }

    $absen_sql .= " ORDER BY a.id ASC";
    $absen_stmt = $conn->prepare($absen_sql);
    $absen_stmt->execute($absen_params);

    $peta_absen = [];
    foreach ($absen_stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $sid = (int)$row['siswa_id'];
        if (!isset($peta_absen[$sid][$row['tanggal']])) {
            $peta_absen[$sid][$row['tanggal']] = $row['status'];
        }
    }

    // Kelompokkan siswa per sekolah (tanpa sekolah di akhir).
    $per_sekolah = [];
    foreach ($daftar_siswa as $s) {
        $sekolah = trim((string)($s['sekolah'] ?? ''));
        $kunci = $sekolah === '' ? '__tanpa__' : $sekolah;
        if (!isset($per_sekolah[$kunci])) {
            $per_sekolah[$kunci] = ['nama' => $sekolah === '' ? 'Tanpa Sekolah' : $sekolah, 'siswa' => []];
        }
        $per_sekolah[$kunci]['siswa'][] = $s;
    }

    // Daftar tanggal, dipecah maksimal 31 kolom per tabel.
    $tanggal_semua = [];
    $kursor = strtotime($start_date);
    $akhir = strtotime($end_date);
    while ($kursor !== false && $kursor <= $akhir && count($tanggal_semua) < 800) {
        $tanggal_semua[] = date('Y-m-d', $kursor);
        $kursor = strtotime('+1 day', $kursor);
    }
    $potongan_tanggal = array_chunk($tanggal_semua, 31);

    $kode_status = ['Hadir' => 'H', 'Terlambat' => 'T', 'Sakit' => 'S', 'Izin' => 'I', 'Alpha' => 'A'];
    $warna_status = [
        'Hadir' => '#DCFCE7',
        'Terlambat' => '#FFEDD5',
        'Sakit' => '#FEF9C3',
        'Izin' => '#DBEAFE',
        'Alpha' => '#FEE2E2',
    ];

    $esc = function ($text) {
        return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
    };

    $html = '<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8">'
        . '<style>'
        . '@page { size: A4 landscape; margin: 10mm; }'
        . 'body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #111827; }'
        . 'h1 { font-size: 15px; margin: 0 0 2px; }'
        . 'h2 { font-size: 11px; margin: 14px 0 2px; padding: 4px 6px; background: #EFF6FF; border-left: 3px solid #2E77BC; }'
        . '.sub { font-size: 8.5px; color: #4B5563; margin: 0 0 6px; }'
        . '.sekolah-info { font-size: 8px; color: #4B5563; margin: 0 0 4px; }'
        . 'table { width: 100%; border-collapse: collapse; margin-bottom: 8px; }'
        . 'th, td { border: 0.4px solid #94A3B8; padding: 1.5px 2px; text-align: center; }'
        . 'thead th { background: #E5E7EB; font-size: 7px; }'
        . 'th.nama, td.nama { text-align: left; }'
        . 'td.nama { font-size: 7.5px; }'
        . 'td.tanggal { font-size: 6.5px; }'
        . 'td.total { font-size: 7px; font-weight: bold; }'
        . '.legend { font-size: 7.5px; color: #4B5563; margin: 4px 0 0; }'
        . '.empty { font-size: 10px; color: #6B7280; padding: 20px 0; }'
        . '.page-break { page-break-before: always; }'
        . '</style></head><body>';

    $html .= '<h1>Rekap Absensi per Sekolah</h1>';
    $html .= '<p class="sub">Periode: ' . $esc(date('d/m/Y', strtotime($start_date))) . ' - ' . $esc(date('d/m/Y', strtotime($end_date))) . '</p>';
    if ($kelas !== '') {
        $html .= '<p class="sub">Kelas: ' . $esc($kelas) . '</p>';
    }
    if ($jurusan !== '') {
        $html .= '<p class="sub">Jurusan: ' . $esc(jurusan_display($jurusan)) . '</p>';
    }
    $html .= '<p class="legend">Kode: H = Hadir, T = Terlambat (termasuk otomatis), S = Sakit, I = Izin, A = Alpha, - = belum ada data.</p>';

    if (count($per_sekolah) === 0) {
        $html .= '<p class="empty">Tidak ada siswa yang cocok dengan filter.</p>';
    }

    $halaman = 0;
    foreach ($per_sekolah as $grup) {
        $jumlah_siswa = count($grup['siswa']);

        // Total status per sekolah untuk seluruh periode.
        $total_sekolah = ['Hadir' => 0, 'Terlambat' => 0, 'Sakit' => 0, 'Izin' => 0, 'Alpha' => 0];
        foreach ($grup['siswa'] as $s) {
            foreach (($peta_absen[(int)$s['id']] ?? []) as $st) {
                if (isset($total_sekolah[$st])) {
                    $total_sekolah[$st]++;
                }
            }
        }

        foreach ($potongan_tanggal as $index_potong => $tanggal) {
            $html .= '<div' . ($halaman > 0 ? ' class="page-break"' : '') . '>';
            $html .= '<h2>' . $esc($grup['nama']) . '</h2>';
            $html .= '<p class="sekolah-info">' . $jumlah_siswa . ' siswa &middot; Total periode: H=' . $total_sekolah['Hadir']
                . ', T=' . $total_sekolah['Terlambat'] . ', S=' . $total_sekolah['Sakit']
                . ', I=' . $total_sekolah['Izin'] . ', A=' . $total_sekolah['Alpha'];
            if (count($potongan_tanggal) > 1) {
                $html .= ' &middot; Bagian ' . ($index_potong + 1) . ' dari ' . count($potongan_tanggal);
            }
            $html .= '</p>';

            $html .= '<table><thead><tr>';
            $html .= '<th style="width:5mm">No</th>';
            $html .= '<th class="nama" style="width:48mm">Nama Siswa</th>';
            foreach ($tanggal as $tgl) {
                $html .= '<th>' . (int)date('j', strtotime($tgl)) . '<br><span style="font-size:5px">' . (int)date('n', strtotime($tgl)) . '</span></th>';
            }
            $html .= '<th style="width:5mm" title="Hadir">H</th>'
                . '<th style="width:5mm" title="Terlambat">T</th>'
                . '<th style="width:5mm" title="Sakit">S</th>'
                . '<th style="width:5mm" title="Izin">I</th>'
                . '<th style="width:5mm" title="Alpha">A</th>';
            $html .= '</tr></thead><tbody>';

            $nomor = 0;
            foreach ($grup['siswa'] as $s) {
                $nomor++;
                $sid = (int)$s['id'];
                $rekap_siswa = $peta_absen[$sid] ?? [];

                $hitung = ['Hadir' => 0, 'Terlambat' => 0, 'Sakit' => 0, 'Izin' => 0, 'Alpha' => 0];
                foreach ($rekap_siswa as $st) {
                    if (isset($hitung[$st])) {
                        $hitung[$st]++;
                    }
                }

                $html .= '<tr>';
                $html .= '<td>' . $nomor . '</td>';
                $html .= '<td class="nama">' . $esc($s['nama_lengkap']) . '</td>';
                foreach ($tanggal as $tgl) {
                    $st = $rekap_siswa[$tgl] ?? '';
                    $kode = $kode_status[$st] ?? '-';
                    $bg = $warna_status[$st] ?? '';
                    $html .= '<td class="tanggal"' . ($bg ? ' style="background:' . $bg . '"' : '') . '>' . $kode . '</td>';
                }
                $html .= '<td class="total">' . $hitung['Hadir'] . '</td>'
                    . '<td class="total">' . $hitung['Terlambat'] . '</td>'
                    . '<td class="total">' . $hitung['Sakit'] . '</td>'
                    . '<td class="total">' . $hitung['Izin'] . '</td>'
                    . '<td class="total">' . $hitung['Alpha'] . '</td>';
                $html .= '</tr>';
            }

            $html .= '</tbody></table>';
            $html .= '<p class="legend">Angka H/T/S/I/A di kanan adalah jumlah seluruh periode, bukan hanya kolom tanggal di tabel ini.</p>';
            $html .= '</div>';
            $halaman++;
        }
    }

    $html .= '</body></html>';

    $options = new Options();
    $options->set('isRemoteEnabled', false);
    $dompdf = new Dompdf($options);
    $dompdf->loadHtml($html);
    $dompdf->setPaper('A4', 'landscape');
    $dompdf->render();
    $dompdf->stream('rekap-absensi-' . $start_date . '-sd-' . $end_date . '.pdf', ['Attachment' => true]);
    exit();
}

// Base query for fetching attendance data
$sql = "SELECT a.id, a.tanggal, a.jam_masuk, a.status, a.keterangan, a.approval_status, 
         s.nama_lengkap, s.no_hp, s.kelas, s.jurusan
        FROM absensi a
        JOIN siswa s ON a.siswa_id = s.id
        WHERE a.tanggal BETWEEN :start_date AND :end_date";

$params = [
    'start_date' => $start_date,
    'end_date' => $end_date
];

// Apply additional filters
if ($kelas) {
    $sql .= " AND s.kelas = :kelas";
    $params['kelas'] = $kelas;
}

if ($jurusan) {
    $sql .= " AND s.jurusan = :jurusan";
    $params['jurusan'] = $jurusan;
}

if ($siswa_id) {
    $sql .= " AND a.siswa_id = :siswa_id";
    $params['siswa_id'] = $siswa_id;
}

if ($status) {
    $sql .= " AND a.status = :status";
    $params['status'] = $status;
}

// Order by date and name
$sql .= " ORDER BY a.tanggal DESC, s.nama_lengkap ASC";

// Execute query
$stmt = $conn->prepare($sql);
foreach ($params as $key => $value) {
    $stmt->bindValue(':' . $key, $value);
}
$stmt->execute();
$data = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get summary for statistics
$summary_sql = "SELECT status, COUNT(*) as count 
                FROM absensi a 
                JOIN siswa s ON a.siswa_id = s.id
                WHERE a.tanggal BETWEEN :start_date AND :end_date";

// Apply the same filters to summary
if ($kelas) {
    $summary_sql .= " AND s.kelas = :kelas";
}

if ($jurusan) {
    $summary_sql .= " AND s.jurusan = :jurusan";
}

if ($siswa_id) {
    $summary_sql .= " AND a.siswa_id = :siswa_id";
}

if ($status) {
    $summary_sql .= " AND a.status = :status";
}

$summary_sql .= " GROUP BY status";
$summary_stmt = $conn->prepare($summary_sql);
$summary_stmt->execute($params);
$summary = $summary_stmt->fetchAll(PDO::FETCH_KEY_PAIR);

// Initialize summary counts
$status_counts = [
    'Hadir' => 0,
    'Sakit' => 0,
    'Izin' => 0,
    'Terlambat' => 0,
    'Alpha' => 0
];

// Populate with actual counts
foreach ($summary as $status => $count) {
    $status_counts[$status] = $count;
}

// Get the title with filters
$title = "Laporan Absensi";
$subtitle = "Periode: " . date('d/m/Y', strtotime($start_date)) . " - " . date('d/m/Y', strtotime($end_date));

if ($kelas) {
    $subtitle .= " | Kelas: $kelas";
}

if ($jurusan) {
    $subtitle .= " | Jurusan: $jurusan";
}

if ($siswa_id) {
    $student_sql = "SELECT nama_lengkap, no_hp FROM siswa WHERE id = :id";
    $student_stmt = $conn->prepare($student_sql);
    $student_stmt->execute(['id' => $siswa_id]);
    $student = $student_stmt->fetch(PDO::FETCH_ASSOC);
    if ($student) {
        $subtitle .= " | Siswa: " . $student['nama_lengkap'];
        if (!empty($student['no_hp'])) {
            $subtitle .= " (" . $student['no_hp'] . ")";
        }
    }
}

if ($status) {
    $subtitle .= " | Status: $status";
}

// Calculate total
$total_absensi = array_sum($status_counts);

// Now handle export based on the format
if ($format === 'excel') {
    // Create new Spreadsheet
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();

    // Set document properties
    $spreadsheet->getProperties()
        ->setCreator('Absensi DJKI')
        ->setLastModifiedBy('Admin DJKI')
        ->setTitle($title)
        ->setSubject('Attendance Report')
        ->setDescription('Attendance report generated by Absensi DJKI');

    // Set sheet title
    $sheet->setTitle('Laporan Absensi');

    // Set header with merged cells for a better layout
    $sheet->setCellValue('A1', 'LAPORAN ABSENSI SISWA');
    $sheet->setCellValue('A2', 'Absensi DJKI');
    $sheet->setCellValue('A3', $subtitle);
    $sheet->mergeCells('A1:G1');
    $sheet->mergeCells('A2:G2');
    $sheet->mergeCells('A3:G3');

    // Add generated timestamp
    $sheet->setCellValue('A4', 'Diekspor pada: ' . date('d/m/Y H:i'));
    $sheet->mergeCells('A4:G4');

    // Style the headers
    $headerStyle = [
        'font' => [
            'bold' => true,
            'size' => 16
        ],
        'alignment' => [
            'horizontal' => Alignment::HORIZONTAL_CENTER,
            'vertical' => Alignment::VERTICAL_CENTER
        ],
        'fill' => [
            'fillType' => Fill::FILL_SOLID,
            'startColor' => [
                'rgb' => 'E9ECEF'
            ]
        ],
        'borders' => [
            'bottom' => [
                'borderStyle' => Border::BORDER_MEDIUM,
                'color' => ['rgb' => '5E35B1']
            ]
        ]
    ];

    $sheet->getStyle('A1:G1')->applyFromArray($headerStyle);

    $subheaderStyle = [
        'font' => [
            'bold' => true,
            'size' => 14,
        ],
        'alignment' => [
            'horizontal' => Alignment::HORIZONTAL_CENTER,
            'vertical' => Alignment::VERTICAL_CENTER
        ]
    ];

    $sheet->getStyle('A2:G2')->applyFromArray($subheaderStyle);

    $subtitleStyle = [
        'font' => [
            'bold' => true,
            'size' => 11
        ],
        'alignment' => [
            'horizontal' => Alignment::HORIZONTAL_CENTER,
            'vertical' => Alignment::VERTICAL_CENTER
        ]
    ];

    $sheet->getStyle('A3:G3')->applyFromArray($subtitleStyle);

    $timestampStyle = [
        'font' => [
            'italic' => true,
            'size' => 10
        ],
        'alignment' => [
            'horizontal' => Alignment::HORIZONTAL_RIGHT
        ]
    ];

    $sheet->getStyle('A4:G4')->applyFromArray($timestampStyle);

    // Add more vertical space
    $sheet->getRowDimension(5)->setRowHeight(10);

    // Add summary statistics with improved styling
    $sheet->setCellValue('A6', 'RINGKASAN KEHADIRAN:');
    $sheet->mergeCells('A6:G6');

    $summaryHeaderStyle = [
        'font' => [
            'bold' => true,
            'size' => 12,
        ],
        'borders' => [
            'bottom' => [
                'borderStyle' => Border::BORDER_THIN
            ]
        ]
    ];

    $sheet->getStyle('A6:G6')->applyFromArray($summaryHeaderStyle);

    // Create a nice looking summary table
    $sheet->setCellValue('B8', 'Status');
    $sheet->setCellValue('C8', 'Jumlah');
    $sheet->setCellValue('D8', 'Persentase');

    $summaryTableHeaderStyle = [
        'font' => [
            'bold' => true
        ],
        'alignment' => [
            'horizontal' => Alignment::HORIZONTAL_CENTER
        ],
        'fill' => [
            'fillType' => Fill::FILL_SOLID,
            'startColor' => [
                'rgb' => '5E35B1'
            ]
        ],
        'font' => [
            'color' => [
                'rgb' => 'FFFFFF'
            ]
        ]
    ];

    $sheet->getStyle('B8:D8')->applyFromArray($summaryTableHeaderStyle);
    $sheet->getRowDimension(8)->setRowHeight(20);

    // Add status colors
    $statusColors = [
        'Hadir' => '10B981',     // green
        'Sakit' => 'EAB308',     // yellow
        'Izin' => '1E5AA8',      // biru
        'Terlambat' => 'F97316', // orange
        'Alpha' => 'EF4444'      // red
    ];

    // Add summary data rows with status-based styling
    $row = 9;
    foreach (['Hadir', 'Sakit', 'Izin', 'Terlambat', 'Alpha'] as $status) {
        $count = $status_counts[$status];
        $percentage = $total_absensi > 0 ? round(($count / $total_absensi) * 100, 1) . '%' : '0%';

        $sheet->setCellValue('B' . $row, $status);
        $sheet->setCellValue('C' . $row, $count);
        $sheet->setCellValue('D' . $row, $percentage);

        // Simple styling for data cells
        $dataStyle = [
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER
            ]
        ];

        $sheet->getStyle('C' . $row . ':D' . $row)->applyFromArray($dataStyle);
        $row++;
    }

    // Add total row
    $sheet->setCellValue('B' . $row, 'TOTAL');
    $sheet->setCellValue('C' . $row, $total_absensi);
    $sheet->setCellValue('D' . $row, '100%');

    $totalStyle = [
        'font' => [
            'bold' => true
        ],
        'alignment' => [
            'horizontal' => Alignment::HORIZONTAL_CENTER
        ],
        'fill' => [
            'fillType' => Fill::FILL_SOLID,
            'startColor' => [
                'rgb' => '5E35B1'
            ]
        ],
        'font' => [
            'color' => [
                'rgb' => 'FFFFFF'
            ]
        ]
    ];

    $sheet->getStyle('B' . $row . ':D' . $row)->applyFromArray($totalStyle);

    // Add space before detail table
    $row += 2;

    // Add detail table title
    $sheet->setCellValue('A' . $row, 'DATA DETAIL KEHADIRAN');
    $sheet->mergeCells('A' . $row . ':G' . $row);
    $sheet->getStyle('A' . $row . ':G' . $row)->applyFromArray($summaryHeaderStyle);
    $row += 2;

    // Add table headers with improved styling
    $headers = ['No', 'Tanggal', 'No HP', 'Nama Siswa', 'Kelas', 'Jam Masuk', 'Status'];
    foreach ($headers as $index => $header) {
        $sheet->setCellValue(chr(65 + $index) . $row, $header);
    }

    $tableHeaderStyle = [
        'font' => [
            'bold' => true
        ],
        'alignment' => [
            'horizontal' => Alignment::HORIZONTAL_CENTER
        ],
        'fill' => [
            'fillType' => Fill::FILL_SOLID,
            'startColor' => [
                'rgb' => '5E35B1'
            ]
        ],
        'font' => [
            'color' => [
                'rgb' => 'FFFFFF'
            ]
        ]
    ];

    $sheet->getStyle('A' . $row . ':G' . $row)->applyFromArray($tableHeaderStyle);
    $sheet->getRowDimension($row)->setRowHeight(20);
    $row++;

    // Add data rows with alternating row colors
    foreach ($data as $key => $record) {
        $sheet->setCellValue('A' . $row, $key + 1);
        $sheet->setCellValue('B' . $row, date('d-m-Y', strtotime($record['tanggal'])));
        $sheet->setCellValue('C' . $row, $record['no_hp'] ?? '');
        $sheet->setCellValue('D' . $row, $record['nama_lengkap']);
        $sheet->setCellValue('E' . $row, $record['kelas'] . ' ' . jurusan_label($record['jurusan']));
        $jam_masuk = $record['jam_masuk'] ?? '';
        $sheet->setCellValue('F' . $row, ($jam_masuk && $jam_masuk !== '00:00:00') ? date('H:i', strtotime($jam_masuk)) : '-');
        $sheet->setCellValue('G' . $row, $record['status']);

        $row++;
    }

    // Set column widths for better readability
    $sheet->getColumnDimension('A')->setWidth(6);  // No
    $sheet->getColumnDimension('B')->setWidth(15); // Tanggal
    $sheet->getColumnDimension('C')->setWidth(18); // No HP
    $sheet->getColumnDimension('D')->setWidth(30); // Nama
    $sheet->getColumnDimension('E')->setWidth(15); // Kelas
    $sheet->getColumnDimension('F')->setWidth(15); // Jam Masuk
    $sheet->getColumnDimension('G')->setWidth(15); // Status

    // Add footer
    $row += 2;
    $sheet->setCellValue('A' . $row, 'Laporan ini digenerate secara otomatis dari Sistem Absensi DJKI');
    $sheet->mergeCells('A' . $row . ':G' . $row);

    $sheet->getStyle('A' . $row)->applyFromArray([
        'font' => [
            'italic' => true
        ],
        'alignment' => [
            'horizontal' => Alignment::HORIZONTAL_CENTER
        ]
    ]);

    // Create Excel file - REMOVED chart functionality as it might be causing issues
    $writer = new Xlsx($spreadsheet);

    // Set headers for download
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment;filename="Laporan_Absensi_' . date('Y-m-d') . '.xlsx"');
    header('Cache-Control: max-age=0');

    // Save to output
    $writer->save('php://output');
    exit;
} else {
    // PDF Export using dompdf with enhanced styling
    // Configure Dompdf
    $options = new Options();
    $options->set('isHtml5ParserEnabled', true);
    $options->set('isRemoteEnabled', true);
    $options->set('defaultFont', 'Helvetica');
    $options->set('chroot', $_SERVER['DOCUMENT_ROOT']); // For local image access

    $dompdf = new Dompdf($options);

    // Resolve the logo from the project rather than a machine-specific path
    $logoPath = dirname(__DIR__, 2) . '/assets/default/logo-djki.png';
    // Use data URI scheme for the logo if available
    $logoData = '';
    if (file_exists($logoPath)) {
        $logoData = 'data:image/png;base64,' . base64_encode(file_get_contents($logoPath));
    }

    $logoImg = $logoData !== '' ? '<img class="logo" src="' . $logoData . '" alt="Absensi DJKI">' : '';

    // Start building the HTML content with enhanced styling
    $html = '
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <title>Laporan Absensi</title>
        <style>
            @page {
                margin: 20mm 15mm 20mm 15mm;
            }
            body {
                font-family: Helvetica, Arial, sans-serif;
                line-height: 1.4;
                color: #333;
                margin: 0;
                padding: 0;
                background-color: #fff;
            }
            .header {
                text-align: center;
                margin-bottom: 20px;
                border-bottom: 2px solid #a16207;
                padding-bottom: 10px;
            }
            .header-content {
                display: flex;
                align-items: center;
                justify-content: center;
                margin-bottom: 10px;
            }
            .logo {
                height: 60px;
                margin-right: 15px;
            }
            .header-text {
                text-align: center;
            }
            .header h1 {
                font-size: 20px;
                margin: 5px 0;
                color: #a16207;
            }
            .header h2 {
                font-size: 16px;
                margin: 5px 0;
                color: #333;
            }
            .subtitle {
                font-size: 14px;
                color: #555;
                margin: 5px 0;
                text-align: center;
            }
            table {
                width: 100%;
                border-collapse: collapse;
                margin: 15px 0;
                font-size: 11px;
            }
            table, th, td {
                border: 1px solid #dee2e6;
            }
            th, td {
                padding: 8px;
                text-align: left;
            }
            th {
                background-color: #a16207;
                color: white;
                font-weight: bold;
                font-size: 12px;
                text-align: center;
            }
            .summary-table {
                margin-bottom: 20px;
            }
            .summary-table th {
                width: 150px;
            }
            .text-center {
                text-align: center;
            }
            .text-right {
                text-align: right;
            }
            .section {
                margin-bottom: 25px;
            }
            .section-title {
                font-size: 16px;
                font-weight: bold;
                margin-bottom: 10px;
                padding: 5px 0;
                border-bottom: 1px solid #a16207;
                color: #a16207;
            }
            .status-hadir { color: #10B981; }
            .status-sakit { color: #A16207; }
            .status-izin { color: #8B5CF6; }
            .status-terlambat { color: #F97316; }
            .status-alpha { color: #EF4444; }
            
            /* Summary cards styling */
            .summary-card {
                background-color: #f8f9fa;
                border-radius: 8px;
                padding: 10px;
                margin-bottom: 15px;
                border-left: 4px solid #a16207;
            }
            .summary-grid {
                display: grid;
                grid-template-columns: repeat(2, 1fr);
                gap: 15px;
                margin-bottom: 20px;
            }
            .card {
                padding: 10px;
                border-radius: 5px;
                text-align: center;
            }
            .card-hadir {
                background-color: rgba(16, 185, 129, 0.1);
                border: 1px solid #10B981;
            }
            .card-sakit {
                background-color: rgba(234, 179, 8, 0.1);
                border: 1px solid #A16207;
            }
            .card-izin {
                background-color: rgba(139, 92, 246, 0.1);
                border: 1px solid #8B5CF6;
            }
            .card-terlambat {
                background-color: rgba(249, 115, 22, 0.1);
                border: 1px solid #F97316;
            }
            .card-alpha {
                background-color: rgba(239, 68, 68, 0.1);
                border: 1px solid #EF4444;
            }
            .card-label {
                font-size: 12px;
                color: #666;
                margin-bottom: 5px;
            }
            .card-value {
                font-size: 18px;
                font-weight: bold;
            }
            .card-percentage {
                font-size: 11px;
                color: #888;
                margin-top: 3px;
            }
            
            /* Table row striping */
            tr:nth-child(even) {
                background-color: #f9f9f9;
            }
            
            .footer {
                margin-top: 30px;
                text-align: center;
                font-size: 11px;
                color: #555;
                border-top: 1px solid #dee2e6;
                padding-top: 10px;
            }
            .footer p {
                margin: 5px 0;
            }
            
            /* Page number styling */
            .page-number {
                text-align: center;
                font-size: 10px;
                color: #777;
                margin-top: 15px;
            }
            
            /* Print date */
            .print-date {
                text-align: right;
                font-size: 10px;
                font-style: italic;
                color: #777;
                margin-bottom: 10px;
            }
        </style>
    </head>
    <body>
        <div class="header">
            <div class="header-content">
                ' . $logoImg . '
                <div class="header-text">
                    <h1>LAPORAN ABSENSI SISWA</h1>
                    <h2>Absensi DJKI</h2>
                </div>
            </div>
        </div>
        <p class="subtitle">' . $subtitle . '</p>
        <p class="print-date">Diekspor pada: ' . date('d/m/Y H:i') . '</p>
        
        <div class="section">
            <div class="section-title">RINGKASAN KEHADIRAN</div>
            
            <div class="summary-grid">';

    // Add summary cards with status-based styling
    $statusLabels = [
        'Hadir' => 'card-hadir',
        'Sakit' => 'card-sakit',
        'Izin' => 'card-izin',
        'Terlambat' => 'card-terlambat',
        'Alpha' => 'card-alpha'
    ];

    foreach ($statusLabels as $status => $cardClass) {
        $count = $status_counts[$status];
        $percentage = $total_absensi > 0 ? round(($count / $total_absensi) * 100, 1) . '%' : '0%';

        $html .= '
            <div class="card ' . $cardClass . '">
                <div class="card-label">' . $status . '</div>
                <div class="card-value">' . $count . '</div>
                <div class="card-percentage">' . $percentage . '</div>
            </div>';
    }

    $html .= '
            </div>
            <div class="summary-card">
                <table class="summary-table">
                    <tr>
                        <th>Status</th>
                        <th>Jumlah</th>
                        <th>Persentase</th>
                    </tr>';

    // Add status rows
    foreach (['Hadir', 'Sakit', 'Izin', 'Terlambat', 'Alpha'] as $status_key) {
        $count = $status_counts[$status_key];
        $percentage = $total_absensi > 0 ? round(($count / $total_absensi) * 100, 1) . '%' : '0%';
        $html .= '
                    <tr>
                        <td><span class="status-' . strtolower($status_key) . '">' . $status_key . '</span></td>
                        <td class="text-center">' . $count . '</td>
                        <td class="text-center">' . $percentage . '</td>
                    </tr>';
    }

    // Add total row
    $html .= '
                    <tr style="background-color: #a16207; color: white; font-weight: bold;">
                        <td>Total</td>
                        <td class="text-center">' . $total_absensi . '</td>
                        <td class="text-center">100%</td>
                    </tr>
                </table>
            </div>
        </div>
        
        <div class="section">
            <div class="section-title">DETAIL ABSENSI</div>';

    // Check if we have data
    if (count($data) > 0) {
        $html .= '
            <table>
                <tr>
                    <th>No</th>
                    <th>Tanggal</th>
                    <th>No HP</th>
                    <th>Nama</th>
                    <th>Kelas</th>
                    <th>Jam Masuk</th>
                    <th>Status</th>
                </tr>';

        // Data rows
        $no = 1;
        foreach ($data as $row) {
            $status_class = 'status-' . strtolower($row['status']);
            $jam_masuk = $row['jam_masuk'] ?? '';
            $jam = ($jam_masuk && $jam_masuk !== '00:00:00') ? date('H:i', strtotime($jam_masuk)) : '-';
            $html .= '
                <tr>
                    <td class="text-center">' . $no . '</td>
                    <td class="text-center">' . date('d/m/Y', strtotime($row['tanggal'])) . '</td>
                    <td>' . ($row['no_hp'] ?? '') . '</td>
                    <td>' . htmlspecialchars($row['nama_lengkap']) . '</td>
                    <td class="text-center">' . htmlspecialchars($row['kelas'] . ' ' . jurusan_label($row['jurusan'])) . '</td>
                    <td class="text-center">' . $jam . '</td>
                    <td class="text-center"><span class="' . $status_class . '">' . $row['status'] . '</span></td>
                </tr>';
            $no++;
        }

        $html .= '
            </table>';
    } else {
        $html .= '
            <p class="text-center">Tidak ada data yang ditemukan untuk filter yang dipilih.</p>';
    }

    $html .= '
        </div>
        
        <div class="footer">
            <p>Jakarta, ' . date('d F Y') . '</p>
            <p>_____________________</p>
            <p>Admin DJKI</p>
            <p class="page-number">Halaman <span class="pagenum"></span></p>
        </div>
    </body>
    </html>';

    // Load HTML content into Dompdf
    $dompdf->loadHtml($html);

    // Set paper size and orientation
    $dompdf->setPaper('A4', 'portrait');

    // Render PDF
    $dompdf->render();

    // Add page number
    $canvas = $dompdf->getCanvas();
    $canvas->page_script(function ($pageNumber, $pageCount, $canvas, $fontMetrics) {
        $text = "Halaman $pageNumber dari $pageCount";
        $size = 10;
        $font = $fontMetrics->getFont("Helvetica");
        $width = $fontMetrics->getTextWidth($text, $font, $size);
        $canvas->text(($canvas->get_width() - $width) / 2, $canvas->get_height() - 35, $text, $font, $size);
    });

    // Output the generated PDF to Browser
    $dompdf->stream("Laporan_Absensi_" . date('Y-m-d') . ".pdf", array("Attachment" => true));
    exit;
}
