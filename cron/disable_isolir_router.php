#!/usr/bin/php
<?php
/**
 * Isolir pelanggan dengan mengganti PPP Profile menjadi ISOLIR.
 * Secret tetap enabled; sesi aktif diputus oleh helper.
 * Profil ISOLIR dibaca dari database berdasarkan router.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/mikrotik_api.php';

$pdo = Database::getInstance()->getConnection();
date_default_timezone_set('Asia/Jakarta');

$now = date('Y-m-d H:i:s');
echo "[$now] START - Isolir pelanggan via PPP Profile\n";

try {
    $stmt = $pdo->query("
        SELECT
            p.id_pelanggan,
            p.nama_lengkap,
            pk.router_id,
            isolir.name AS isolir_profile
        FROM pelanggan p
        INNER JOIN paket_internet pk ON pk.id = p.paket_id
        LEFT JOIN mikrotik_ppp_profile isolir
            ON isolir.router_id = pk.router_id
            AND isolir.name = 'ISOLIR'
        WHERE p.status IN ('inactive', 'blocked')
          AND p.status_aktif = 'aktif'
          AND pk.router_id IS NOT NULL
        ORDER BY pk.router_id, p.id
    ");

    $customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$customers) {
        echo "[$now] Tidak ada pelanggan yang perlu diisolir\n";
        exit;
    }

    $success = 0;
    $failed = 0;
    $skipped = 0;

    foreach ($customers as $customer) {
        $username = trim((string)$customer['id_pelanggan']);
        $router_id = $customer['router_id'];
        $profile = trim((string)($customer['isolir_profile'] ?? ''));

        if ($username === '') {
            echo "  GAGAL: Username pelanggan kosong\n";
            $failed++;
            continue;
        }

        if ($profile === '') {
            echo "  SKIP: $username - Router ID $router_id tidak memiliki profil ISOLIR di database\n";
            $skipped++;
            continue;
        }

        // Ubah profile dan putus sesi aktif jika profile berubah.
        $profile_result = set_pppoe_profile_only(
            $router_id,
            $username,
            $profile
        );

        if (!$profile_result['success']) {
            echo "  GAGAL: $username - Ganti profile: "
                . ($profile_result['message'] ?? 'Unknown error') . "\n";
            $failed++;
            continue;
        }

        // Pastikan secret tetap enabled, termasuk pelanggan yang dahulu di-disable.
        $enable_result = enable_pppoe_user($router_id, $username);

        if (!$enable_result['success']) {
            echo "  GAGAL: $username - Enable secret: "
                . ($enable_result['message'] ?? 'Unknown error') . "\n";
            $failed++;
            continue;
        }

        echo "  OK: $username - {$customer['nama_lengkap']} -> $profile\n";
        $success++;
    }

    echo "\n[$now] SELESAI"
        . " | Berhasil: $success"
        . " | Gagal: $failed"
        . " | Dilewati: $skipped\n";

} catch (Throwable $e) {
    echo "[$now] ERROR: " . $e->getMessage() . "\n";
}
