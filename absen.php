<?php
// absen.php - Absensi Pegawai (Masuk, Pulang, & Riwayat)
require_once __DIR__ . '/config/functions.php';
requireLogin();

$pageTitle = 'Absensi Pegawai';
$pageHeader = isAdmin() ? 'Rekap Absensi Pegawai' : 'Absen Pegawai';
$pageSubHeader = isAdmin() ? 'Pantau kehadiran seluruh pegawai hari ini, per bulan, dan per periode' : 'Catat jam masuk dan jam pulang dengan sekali tekan';

$db = getDBConnection();
$currentUser = currentUser();
$userId = (int)($currentUser['id'] ?? 0);
$today = date('Y-m-d');
$nowTime = date('H:i:s');

// Handle Actions: Absen Masuk / Absen Pulang
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $redirect = $_POST['redirect'] ?? 'absen.php';
    if (!in_array($redirect, ['absen.php', 'index.php'], true)) {
        $redirect = 'absen.php';
    }

    // Absen masuk/pulang hanya untuk pegawai; admin memantau lewat rekap
    if (in_array($action, ['absen_masuk', 'absen_pulang'], true) && isAdmin()) {
        setFlash('warning', 'Admin tidak perlu absen. Gunakan halaman ini untuk memantau kehadiran pegawai.');
        header('Location: absen.php');
        exit;
    }

    if ($action === 'absen_masuk') {
        $status = trim($_POST['status'] ?? 'Hadir');
        if (!in_array($status, ['Hadir', 'Izin', 'Sakit'], true)) {
            $status = 'Hadir';
        }
        $catatan = trim($_POST['catatan'] ?? '');

        try {
            $stmtCheck = $db->prepare("SELECT id FROM absensi WHERE user_id = ? AND tanggal = ? LIMIT 1");
            $stmtCheck->execute([$userId, $today]);
            if ($stmtCheck->fetch()) {
                setFlash('warning', 'Anda sudah melakukan absen masuk hari ini.');
            } else {
                $stmt = $db->prepare("INSERT INTO absensi (user_id, tanggal, jam_masuk, status, catatan) VALUES (?, ?, ?, ?, ?)");
                $jamMasuk = ($status === 'Hadir') ? $nowTime : null;
                $stmt->execute([$userId, $today, $jamMasuk, $status, $catatan]);
                setFlash('success', 'Absensi masuk berhasil dicatat (' . $status . ($jamMasuk ? ' • ' . $jamMasuk : '') . ').');
            }
        } catch (PDOException $e) {
            setFlash('danger', 'Gagal mencatat absensi: ' . $e->getMessage());
        }
        header('Location: ' . $redirect);
        exit;
    }

    if ($action === 'absen_pulang') {
        try {
            $stmtCheck = $db->prepare("SELECT * FROM absensi WHERE user_id = ? AND tanggal = ? LIMIT 1");
            $stmtCheck->execute([$userId, $today]);
            $existing = $stmtCheck->fetch();

            if (!$existing) {
                setFlash('warning', 'Anda belum melakukan absen masuk hari ini.');
            } elseif (!empty($existing['jam_pulang'])) {
                setFlash('warning', 'Anda sudah melakukan absen pulang hari ini.');
            } else {
                $stmt = $db->prepare("UPDATE absensi SET jam_pulang = ? WHERE id = ?");
                $stmt->execute([$nowTime, $existing['id']]);
                setFlash('success', 'Absen pulang berhasil dicatat pada pukul ' . $nowTime . '.');
            }
        } catch (PDOException $e) {
            setFlash('danger', 'Gagal mencatat absen pulang: ' . $e->getMessage());
        }
        header('Location: ' . $redirect);
        exit;
    }

    if ($action === 'admin_update_absen') {
        if (!isAdmin()) {
            setFlash('danger', 'Akses ditolak: Hanya Admin / Owner yang dapat mengubah status absensi.');
            header('Location: absen.php');
            exit;
        }
        $absenId = (int)($_POST['absen_id'] ?? 0);
        $status = trim($_POST['status'] ?? 'Hadir');
        $catatan = trim($_POST['catatan'] ?? '');
        if (!in_array($status, ['Hadir', 'Izin', 'Sakit'], true)) {
            $status = 'Hadir';
        }
        if ($absenId > 0) {
            try {
                $stmt = $db->prepare("UPDATE absensi SET status = ?, catatan = ? WHERE id = ?");
                $stmt->execute([$status, $catatan, $absenId]);
                setFlash('success', 'Status absensi pegawai berhasil diperbarui.');
            } catch (PDOException $e) {
                setFlash('danger', 'Gagal memperbarui absensi: ' . $e->getMessage());
            }
        }
        header('Location: absen.php');
        exit;
    }
}

// Ambil status absensi hari ini untuk user yang login
$stmtToday = $db->prepare("SELECT * FROM absensi WHERE user_id = ? AND tanggal = ? LIMIT 1");
$stmtToday->execute([$userId, $today]);
$todayAbsen = $stmtToday->fetch();

// Riwayat absensi pribadi
$stmtMyHistory = $db->prepare("SELECT * FROM absensi WHERE user_id = ? ORDER BY tanggal DESC, id DESC LIMIT 30");
$stmtMyHistory->execute([$userId]);
$myHistory = $stmtMyHistory->fetchAll();

// Ringkasan bulan ini untuk pegawai (hadir/izin/sakit)
$bulanIni = ['Hadir' => 0, 'Izin' => 0, 'Sakit' => 0];
$stmtBulan = $db->prepare("SELECT status, COUNT(*) FROM absensi WHERE user_id = ? AND tanggal BETWEEN ? AND ? GROUP BY status");
$stmtBulan->execute([$userId, date('Y-m-01'), date('Y-m-t')]);
foreach ($stmtBulan->fetchAll(PDO::FETCH_NUM) as [$st, $jml]) {
    $bulanIni[$st] = (int)$jml;
}

// ---------- Khusus Admin / Owner ----------
$ringkasHariIni = ['Hadir' => 0, 'Izin' => 0, 'Sakit' => 0, 'Belum' => 0];
$belumAbsen = [];
$allHistory = [];
$kalender = [];
$rekap = [];
$filterNama = trim($_GET['nama'] ?? '');
$filterDari = $_GET['dari'] ?? '';
$filterSampai = $_GET['sampai'] ?? '';
$bulan = $_GET['bulan'] ?? date('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $bulan)) {
    $bulan = date('Y-m');
}
$awalBulan = strtotime($bulan . '-01');
$akhirBulan = strtotime(date('Y-m-t', $awalBulan));

if (isAdmin()) {
    // Pegawai = semua akun non-admin
    $pegawai = $db->query("SELECT id, nama, username FROM users WHERE role <> 'Admin' ORDER BY nama ASC")->fetchAll();

    // Status hari ini
    $stmtHariIni = $db->prepare("SELECT user_id, status, jam_masuk, jam_pulang FROM absensi WHERE tanggal = ?");
    $stmtHariIni->execute([$today]);
    $absenHariIni = [];
    foreach ($stmtHariIni->fetchAll() as $r) {
        $absenHariIni[(int)$r['user_id']] = $r;
    }
    foreach ($pegawai as $pg) {
        $r = $absenHariIni[(int)$pg['id']] ?? null;
        if ($r) {
            $ringkasHariIni[$r['status']]++;
        } else {
            $ringkasHariIni['Belum']++;
            $belumAbsen[] = $pg;
        }
    }

    // Riwayat seluruh pegawai dengan filter nama dan periode
    $sqlAll = "
        SELECT a.*, u.nama as user_nama, u.username, u.role
        FROM absensi a
        JOIN users u ON u.id = a.user_id
        WHERE u.role <> 'Admin'
    ";
    $paramsAll = [];
    if ($filterNama !== '') {
        $sqlAll .= " AND (u.nama LIKE ? OR u.username LIKE ?)";
        $paramsAll[] = '%' . $filterNama . '%';
        $paramsAll[] = '%' . $filterNama . '%';
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $filterDari)) {
        $sqlAll .= " AND a.tanggal >= ?";
        $paramsAll[] = $filterDari;
    } else {
        $filterDari = '';
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $filterSampai)) {
        $sqlAll .= " AND a.tanggal <= ?";
        $paramsAll[] = $filterSampai;
    } else {
        $filterSampai = '';
    }
    $sqlAll .= " ORDER BY a.tanggal DESC, a.id DESC LIMIT 200";
    $stmtAll = $db->prepare($sqlAll);
    $stmtAll->execute($paramsAll);
    $allHistory = $stmtAll->fetchAll();

    // Data bulan terpilih untuk kalender dan rekap
    $stmtBulanAll = $db->prepare("
        SELECT a.user_id, a.tanggal, a.jam_masuk, a.jam_pulang, a.status, u.nama
        FROM absensi a JOIN users u ON u.id = a.user_id
        WHERE u.role <> 'Admin' AND a.tanggal BETWEEN ? AND ?
        ORDER BY a.tanggal ASC, u.nama ASC
    ");
    $stmtBulanAll->execute([date('Y-m-d', $awalBulan), date('Y-m-d', $akhirBulan)]);
    $dataBulan = $stmtBulanAll->fetchAll();

    foreach ($dataBulan as $r) {
        $kalender[$r['tanggal']][] = [
            'nama' => $r['nama'],
            'status' => $r['status'],
            'masuk' => $r['jam_masuk'] ? substr($r['jam_masuk'], 0, 5) : '--:--',
            'pulang' => $r['jam_pulang'] ? substr($r['jam_pulang'], 0, 5) : '--:--',
        ];
    }

    // Hari kerja (Senin-Jumat) yang sudah lewat pada bulan terpilih, dipakai untuk persentase hadir
    $batas = min($akhirBulan, strtotime($today));
    $hariKerja = 0;
    for ($t = $awalBulan; $t <= $batas; $t += 86400) {
        if ((int)date('N', $t) <= 5) $hariKerja++;
    }

    foreach ($pegawai as $pg) {
        $rekap[(int)$pg['id']] = ['nama' => $pg['nama'], 'username' => $pg['username'], 'Hadir' => 0, 'Izin' => 0, 'Sakit' => 0, 'detik' => 0];
    }
    foreach ($dataBulan as $r) {
        $uid = (int)$r['user_id'];
        if (!isset($rekap[$uid])) continue;
        $rekap[$uid][$r['status']]++;
        if ($r['jam_masuk'] && $r['jam_pulang']) {
            $rekap[$uid]['detik'] += max(0, strtotime($r['jam_pulang']) - strtotime($r['jam_masuk']));
        }
    }
}

require __DIR__ . '/views/web/absen.php';
