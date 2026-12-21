<?php
// laporan.php - Laporan Pendapatan, Transaksi, & Export
require_once __DIR__ . '/config/functions.php';
requireAdmin();

$pageTitle = 'Laporan & Keuangan';
$pageHeader = 'Laporan Transaksi & Pendapatan';
$pageSubHeader = 'Rekapitulasi omset, riwayat check-out, dan audit operasional pet hotel';

$db = getDBConnection();

// Filter Tanggal & Status
$startDate = $_GET['start_date'] ?? date('Y-m-01');
$endDate = $_GET['end_date'] ?? date('Y-m-d');
$filterStatus = $_GET['status'] ?? '';

// Handle CSV Export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=Laporan_PawHotel_' . date('Ymd_His') . '.csv');

    $output = fopen('php://output', 'w');
    fputcsv($output, ['ID Transaksi', 'Nama Hewan', 'Jenis', 'Pemilik', 'Kandang', 'Tanggal Masuk', 'Tanggal Keluar', 'Lama Hari', 'Biaya Kamar', 'Biaya Salon', 'Total Biaya', 'Status', 'Bayar', 'Kembalian']);

    $stmtCsv = $db->prepare("
        SELECT t.*, COALESCE(t.pet_nama, p.nama) as pet_nama, COALESCE(t.pet_jenis, p.jenis) as pet_jenis, COALESCE(t.owner_nama, o.nama) as owner_nama, c.nomor as cage_nomor
        FROM transactions t
        LEFT JOIN pets p ON p.id = t.pet_id
        LEFT JOIN owners o ON o.id = p.owner_id
        JOIN cages c ON c.id = t.cage_id
        WHERE t.tanggal_masuk <= ? AND t.tanggal_keluar >= ?" . ($filterStatus !== '' ? " AND t.status = ? " : "") . "
        ORDER BY t.id DESC
    ");
    $csvParams = [$endDate, $startDate];
    if ($filterStatus !== '') $csvParams[] = $filterStatus;
    $stmtCsv->execute($csvParams);
    while ($row = $stmtCsv->fetch()) {
        fputcsv($output, [
            $row['id'],
            $row['pet_nama'],
            $row['pet_jenis'],
            $row['owner_nama'],
            $row['cage_nomor'],
            $row['tanggal_masuk'],
            $row['tanggal_keluar'],
            $row['lama_hari'],
            $row['biaya_menginap'],
            $row['biaya_layanan'],
            $row['total_biaya'],
            $row['status'],
            $row['jumlah_bayar'] ?? 0,
            $row['kembalian'] ?? 0
        ]);
    }
    fclose($output);
    exit;
}

// Query Laporan
$sql = "
    SELECT t.*, 
           COALESCE(t.pet_nama, p.nama) as pet_nama, COALESCE(t.pet_jenis, p.jenis) as pet_jenis, COALESCE(t.pet_ras, p.ras) as pet_ras,
           COALESCE(t.owner_nama, o.nama) as owner_nama, COALESCE(t.owner_telepon, o.telepon) as owner_telepon,
           c.nomor as cage_nomor,
           s.nama as service_nama
    FROM transactions t
    LEFT JOIN pets p ON p.id = t.pet_id
    LEFT JOIN owners o ON o.id = p.owner_id
    JOIN cages c ON c.id = t.cage_id
    LEFT JOIN services s ON s.id = t.service_id
    WHERE t.tanggal_masuk <= ? AND t.tanggal_keluar >= ?
";
$params = [$endDate, $startDate];

if (!empty($filterStatus)) {
    $sql .= " AND t.status = ?";
    $params[] = $filterStatus;
}

$sql .= " ORDER BY t.id DESC";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$reports = $stmt->fetchAll();

// Hitung Agregat
$totalOmset = 0;
$totalKamar = 0;
$totalSalon = 0;
$countSelesai = 0;
$countMenginap = 0;

foreach ($reports as $r) {
    if ($r['status'] === 'Selesai') {
        $totalOmset += (int)$r['total_biaya'];
        $totalKamar += (int)$r['biaya_menginap'];
        $totalSalon += (int)$r['biaya_layanan'];
        $countSelesai++;
    } else {
        $countMenginap++;
    }
}

require __DIR__ . '/views/web/laporan.php';
