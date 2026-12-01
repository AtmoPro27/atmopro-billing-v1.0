<?php
/**
 * Cron cek jatuh tempo.
 * Aturan perubahan status pelanggan tetap dipertahankan.
 * Isolir menggunakan profile ISOLIR, bukan disable PPP Secret.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/mikrotik_api.php';

$pdo = Database::getInstance()->getConnection();
date_default_timezone_set('Asia/Jakarta');

$now = date('Y-m-d H:i:s');
$today = date('Y-m-d');

echo "[$now] START - Cek jatuh tempo pelanggan\n";

try {
    // 1. Pelanggan jatuh tempo: status tetap diubah menjadi inactive.
    $stmt = $pdo->prepare("
        SELECT
            p.id,
            p.id_pelanggan,
            p.nama_lengkap,
            p.jatuh_tempo,
            pk.router_id,
            isolir.name AS isolir_profile
        FROM pelanggan p
        LEFT JOIN paket_internet pk ON pk.id = p.paket_id
        LEFT JOIN mikrotik_ppp_profile isolir
            ON isolir.router_id = pk.router_id
            AND isolir.name = 'ISOLIR'
        WHERE p.status = 'active'
          AND (p.tipe_pelanggan = 'reguler' OR p.tipe_pelanggan IS NULL)
          AND p.status_aktif = 'aktif'
          AND DATE(p.jatuh_tempo) < ?
    ");
    $stmt->execute([$today]);
    $expired = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($expired as $customer) {
        $username = trim((string)$customer['id_pelanggan']);
        echo "  ISOLIR: $username - {$customer['nama_lengkap']}\n";

        $stmt_update = $pdo->prepare(
            "UPDATE pelanggan SET status = 'inactive' WHERE id = ?"
        );
        $stmt_update->execute([$customer['id']]);

        if (empty($customer['router_id']) || $username === '') {
            echo "    SKIP: Router atau username kosong\n";
            continue;
        }

        $profile = trim((string)($customer['isolir_profile'] ?? ''));

        if ($profile === '') {
            echo "    SKIP: Profil ISOLIR tidak tersedia di database untuk router tersebut\n";
            continue;
        }

        $profile_result = set_pppoe_profile_only(
            $customer['router_id'],
            $username,
            $profile
        );

        if (!$profile_result['success']) {
            echo "    GAGAL ganti profile: "
                . ($profile_result['message'] ?? 'Unknown error') . "\n";
            continue;
        }

        $enable_result = enable_pppoe_user(
            $customer['router_id'],
            $username
        );

        if ($enable_result['success']) {
            echo "    OK: Profile ISOLIR aktif, secret tetap enabled\n";
        } else {
            echo "    GAGAL memastikan secret enabled: "
                . ($enable_result['message'] ?? 'Unknown error') . "\n";
        }
    }

    // 2. Pelanggan inactive yang jatuh temponya sudah diperpanjang.
    $stmt = $pdo->prepare("
        SELECT
            p.id,
            p.id_pelanggan,
            p.nama_lengkap,
            pk.router_id,
            pk.profil_ppp AS normal_profile
        FROM pelanggan p
        LEFT JOIN paket_internet pk ON pk.id = p.paket_id
        WHERE p.status = 'inactive'
          AND p.status_aktif = 'aktif'
          AND DATE(p.jatuh_tempo) >= ?
    ");
    $stmt->execute([$today]);
    $reactive = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($reactive as $customer) {
        $username = trim((string)$customer['id_pelanggan']);
        echo "  AKTIFKAN: $username - {$customer['nama_lengkap']}\n";

        $stmt_update = $pdo->prepare(
            "UPDATE pelanggan SET status = 'active' WHERE id = ?"
        );
        $stmt_update->execute([$customer['id']]);

        $profile = trim((string)($customer['normal_profile'] ?? ''));

        if (empty($customer['router_id']) || $username === '' || $profile === '') {
            echo "    SKIP: Router, username, atau profil normal kosong\n";
            continue;
        }

        $profile_result = set_pppoe_profile_only(
            $customer['router_id'],
            $username,
            $profile
        );

        if (!$profile_result['success']) {
            echo "    GAGAL restore profile: "
                . ($profile_result['message'] ?? 'Unknown error') . "\n";
            continue;
        }

        $enable_result = enable_pppoe_user(
            $customer['router_id'],
            $username
        );

        if ($enable_result['success']) {
            echo "    OK: Profile normal dipulihkan ke $profile\n";
        } else {
            echo "    GAGAL enable secret: "
                . ($enable_result['message'] ?? 'Unknown error') . "\n";
        }
    }

    echo "[$now] SELESAI\n";

} catch (Throwable $e) {
    echo "[$now] ERROR: " . $e->getMessage() . "\n";
}
