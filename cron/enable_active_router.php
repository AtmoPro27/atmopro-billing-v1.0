<?php
/**
 * Pulihkan pelanggan aktif ke PPP Profile normal dari paket_internet.
 * Secret PPPoE dipastikan enabled.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/mikrotik_api.php';

$pdo = Database::getInstance()->getConnection();
date_default_timezone_set('Asia/Jakarta');

$now = date('Y-m-d H:i:s');
$today = date('Y-m-d');

echo "[$now] START - Restore profile pelanggan aktif\n";

try {
    $stmt = $pdo->prepare("
        SELECT
            p.id_pelanggan,
            p.nama_lengkap,
            p.jatuh_tempo,
            pk.router_id,
            pk.profil_ppp AS normal_profile
        FROM pelanggan p
        INNER JOIN paket_internet pk ON pk.id = p.paket_id
        WHERE p.status = 'active'
          AND p.status_aktif = 'aktif'
          AND DATE(p.jatuh_tempo) >= ?
          AND pk.router_id IS NOT NULL
    ");
    $stmt->execute([$today]);
    $customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $success = 0;
    $failed = 0;
    $skipped = 0;

    foreach ($customers as $customer) {
        $username = trim((string)$customer['id_pelanggan']);
        $router_id = $customer['router_id'];
        $profile = trim((string)($customer['normal_profile'] ?? ''));

        if ($username === '' || $profile === '') {
            echo "  SKIP: Data username/profile normal kosong\n";
            $skipped++;
            continue;
        }

        $profile_result = set_pppoe_profile_only(
            $router_id,
            $username,
            $profile
        );

        if (!$profile_result['success']) {
            echo "  GAGAL: $username - Profile: "
                . ($profile_result['message'] ?? 'Unknown error') . "\n";
            $failed++;
            continue;
        }

        $enable_result = enable_pppoe_user($router_id, $username);

        if (!$enable_result['success']) {
            echo "  GAGAL: $username - Enable: "
                . ($enable_result['message'] ?? 'Unknown error') . "\n";
            $failed++;
            continue;
        }

        echo "  OK: $username - {$customer['nama_lengkap']} -> $profile\n";
        $success++;
    }

    echo "[$now] SELESAI"
        . " | Berhasil: $success"
        . " | Gagal: $failed"
        . " | Dilewati: $skipped\n";

} catch (Throwable $e) {
    echo "[$now] ERROR: " . $e->getMessage() . "\n";
}
