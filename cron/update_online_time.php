<?php
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../includes/routeros_api_new.php";

$pdo = Database::getInstance()->getConnection();

// Kumpulkan uptime PPPoE aktif dari SEMUA router aktif
$stmt_router = $pdo->query("SELECT id, nama_router, ip_address, username, password, port_api FROM routers WHERE status = 'active'");
$routers = $stmt_router->fetchAll(PDO::FETCH_ASSOC);

$uptime_map = [];
foreach ($routers as $router) {
    $ip = $router['ip_address'];
    $user = $router['username'];
    $pass = $router['password'];
    $port = (int)($router['port_api'] ?? 8730);

    $API = new RouterosAPI();
    $API->debug = false;
    $API->timeout = 10;
    $API->port = $port;

    if (!$API->connect($ip, $user, $pass)) {
        echo "❌ Gagal koneksi ke {$router['nama_router']}\n";
        continue;
    }

    $API->write('/ppp/active/print');
    $actives = $API->read();
    $API->disconnect();

    if (!is_array($actives)) continue;

    foreach ($actives as $active) {
        $username = trim((string)($active['name'] ?? ''));
        $uptime_raw = (string)($active['uptime'] ?? '');
        if ($username === '') continue;

        $current_uptime = 0;
        if (preg_match('/(\d+)w/i', $uptime_raw, $w)) $current_uptime += (int)$w[1] * 604800;
        if (preg_match('/(\d+)d/i', $uptime_raw, $d)) $current_uptime += (int)$d[1] * 86400;
        if (preg_match('/(\d+)h/i', $uptime_raw, $h)) $current_uptime += (int)$h[1] * 3600;
        if (preg_match('/(\d+)m/i', $uptime_raw, $m)) $current_uptime += (int)$m[1] * 60;
        if (preg_match('/(\d+)s/i', $uptime_raw, $s)) $current_uptime += (int)$s[1];

        // Jika user muncul di >1 router, ambil uptime terbesar
        if (!isset($uptime_map[$username]) || $current_uptime > $uptime_map[$username]) {
            $uptime_map[$username] = $current_uptime;
        }
    }
}

$stmt = $pdo->query("SELECT id, id_pelanggan, total_online_seconds, last_uptime FROM pelanggan WHERE status = 'active'");
$customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

$updStmt = $pdo->prepare("UPDATE pelanggan SET total_online_seconds = total_online_seconds + ?, last_uptime = ? WHERE id = ?");
$syncStmt = $pdo->prepare("UPDATE pelanggan SET last_uptime = ? WHERE id = ?");

$updatedCount = 0;
foreach ($customers as $cust) {
    $username = trim((string)$cust['id_pelanggan']);
    if ($username === '' || !isset($uptime_map[$username])) continue;

    $current_uptime = (int)$uptime_map[$username];
    $last_uptime = (int)$cust['last_uptime'];
    $total_sec = (int)$cust['total_online_seconds'];

    if ($last_uptime === 0) {
        // Sesi pertama setelah reset tgl 21 atau pelanggan baru: tambahkan durasi sesi baru (maks 300s jika sesi sudah lama sebelum reset)
        $add = min($current_uptime, 300);
        $updStmt->execute([$add, $current_uptime, $cust['id']]);
        $updatedCount++;
    } else {
        $delta = $current_uptime - $last_uptime;
        if ($delta > 0 && $delta <= 604800) {
            // Sesi berlanjut normal
            $updStmt->execute([$delta, $current_uptime, $cust['id']]);
            $updatedCount++;
        } elseif ($delta < 0) {
            // Pelanggan baru saja reconnect PPPoE: seluruh $current_uptime adalah waktu online baru sejak reconnect!
            $add = min($current_uptime, 604800);
            $updStmt->execute([$add, $current_uptime, $cust['id']]);
            $updatedCount++;
        } elseif ($total_sec < $current_uptime && $current_uptime <= 2419200) {
            // Koreksi jika total_online_seconds tertinggal di bawah uptime sesi aktif saat ini (maks 28 hari siklus)
            $diffFix = $current_uptime - $total_sec;
            $updStmt->execute([$diffFix, $current_uptime, $cust['id']]);
            $updatedCount++;
        } else {
            $syncStmt->execute([$current_uptime, $cust['id']]);
        }
    }
}

echo date('[Y-m-d H:i:s]') . " Selesai update waktu online: {$updatedCount} pelanggan diperbarui (dari " . count($uptime_map) . " sesi PPPoE aktif).\n";
