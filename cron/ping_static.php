<?php
/**
 * Ping pelanggan statik (Nardi tanpa invoice/isolir)
 * Update is_online di tabel pelanggan
 *
 * Jalankan sebagai root (bukan web_Billing System) — butuh exec ping
 * Cron: tiap 5 menit
 */
require_once __DIR__ . '/../config/database.php';
$pdo = Database::getInstance()->getConnection();

// Ambil pelanggan statik (punya IP, tanpa paket)
$stmt = $pdo->query("
    SELECT id, id_pelanggan, nama_lengkap, ip_address 
    FROM pelanggan 
    WHERE ip_address IS NOT NULL 
      AND ip_address != ''
      AND (paket_id IS NULL OR paket_id = 0)
");

$total_online = 0;
$total_offline = 0;
$total = 0;

while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $total++;
    $ip = escapeshellarg($row['ip_address']);
    
    // Ping 2 paket, timeout 2 detik
    exec("ping -c 2 -W 2 $ip > /dev/null 2>&1", $output, $return_code);
    $is_online = ($return_code === 0) ? 1 : 0;

    $update = $pdo->prepare("UPDATE pelanggan SET is_online = ?, last_uptime = UNIX_TIMESTAMP() WHERE id = ?");
    $update->execute([$is_online, $row['id']]);

    if ($is_online) {
        $total_online++;
        echo "  [ONLINE]  {$row['id_pelanggan']} ({$row['nama_lengkap']}) — {$row['ip_address']}\n";
    } else {
        $total_offline++;
        echo "  [OFFLINE] {$row['id_pelanggan']} ({$row['nama_lengkap']}) — {$row['ip_address']}\n";
    }
}

echo date('[Y-m-d H:i:s]') . " Ping statik: Total=$total, Online=$total_online, Offline=$total_offline\n";
