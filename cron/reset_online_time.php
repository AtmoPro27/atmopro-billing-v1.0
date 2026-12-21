#!/usr/bin/php
<?php
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../includes/routeros_api_new.php";

$pdo = Database::getInstance()->getConnection();

// Reset waktu online untuk SEMUA pelanggan setiap tanggal 21 (Setelah jatuh tempo tanggal 20)
$check = $pdo->query("
    SELECT COUNT(*) as total
    FROM reset_log
    WHERE MONTH(created_at) = MONTH(CURDATE())
    AND YEAR(created_at) = YEAR(CURDATE())
    AND keterangan LIKE '%RESET BULANAN%'
")->fetch()['total'];

if ($check > 0) {
    echo date('[Y-m-d H:i:s]') . " - Reset waktu online bulan ini sudah dilakukan\n";
    exit;
}

// Ambil baseline uptime PPPoE aktif saat titik reset agar sesi lama tidak ikut terhitung
$uptime_map = [];
$routers = $pdo->query("SELECT id, nama_router, ip_address, username, password, port_api FROM routers WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC);
foreach ($routers as $router) {
    $API = new RouterosAPI();
    $API->debug = false;
    $API->timeout = 10;
    $API->port = (int)($router['port_api'] ?? 8730);
    if ($API->connect($router['ip_address'], $router['username'], $router['password'])) {
        $API->write('/ppp/active/print');
        $actives = $API->read();
        $API->disconnect();
        if (is_array($actives)) {
            foreach ($actives as $active) {
                $uname = trim((string)($active['name'] ?? ''));
                $raw = (string)($active['uptime'] ?? '');
                if ($uname === '') continue;
                $sec = 0;
                if (preg_match('/(\d+)w/i', $raw, $w)) $sec += (int)$w[1] * 604800;
                if (preg_match('/(\d+)d/i', $raw, $d)) $sec += (int)$d[1] * 86400;
                if (preg_match('/(\d+)h/i', $raw, $h)) $sec += (int)$h[1] * 3600;
                if (preg_match('/(\d+)m/i', $raw, $m)) $sec += (int)$m[1] * 60;
                if (preg_match('/(\d+)s/i', $raw, $s)) $sec += (int)$s[1];
                if (!isset($uptime_map[$uname]) || $sec > $uptime_map[$uname]) {
                    $uptime_map[$uname] = $sec;
                }
            }
        }
    }
}

// Reset semua pelanggan aktif ke 0 dan kunci last_uptime sesuai sesi aktif saat ini
$stmt = $pdo->prepare("UPDATE pelanggan SET total_online_seconds = 0, last_uptime = 0 WHERE status = 'active'");
$stmt->execute();
$count = $stmt->rowCount();

if (!empty($uptime_map)) {
    $updBase = $pdo->prepare("UPDATE pelanggan SET last_uptime = ? WHERE id_pelanggan = ? AND status = 'active'");
    foreach ($uptime_map as $uname => $sec) {
        $updBase->execute([$sec, $uname]);
    }
}

$log = $pdo->prepare("INSERT INTO reset_log (pelanggan_id, keterangan, created_at) VALUES (0, ?, NOW())");
$log->execute(['RESET BULANAN - Reset waktu online semua pelanggan aktif']);

echo date('[Y-m-d H:i:s]') . " - Reset waktu online untuk $count pelanggan (periode baru)\n";
