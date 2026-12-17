<?php
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

// Beri jeda 8 detik agar tidak bentrok dengan cron kelipatan 5 menit di detik ke-0
sleep(8);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/olt_collector.php';

try {
    $pdo = Database::getInstance()->getConnection();
    $syncRes = syncOltDevices($pdo);
    $matchRes = autoMatchOnuCustomers($pdo);
    $cleanRes = cleanupStaleOnus($pdo, 15);

    // Pertahankan tampilan bersih: hapus auto-alias untuk ONU yang sudah punya nama di OLT
    $pdo->exec("
        DELETE a FROM olt_onu_aliases a
        JOIN olt_onus o ON REPLACE(UPPER(o.mac_address), ':', '') = a.mac_clean
        WHERE a.match_source != 'manual'
          AND o.onu_name NOT LIKE 'ONU-%'
          AND UPPER(o.onu_name) != 'NA'
    ");

    $logLine = sprintf(
        "[%s] OLT SYNC: ok=%d/%d | matched_na=%d | auto_deleted_15d=%d | %s\n",
        date('Y-m-d H:i:s'),
        $syncRes['success'],
        $syncRes['total_olts'],
        $matchRes['matched_tanpa_nama_na'],
        $cleanRes['deleted_count'],
        implode('; ', array_merge($syncRes['details'], $cleanRes['deleted']))
    );
    @file_put_contents(__DIR__ . '/../logs/sync_olt.log', $logLine, FILE_APPEND);
    echo $logLine;
} catch (Throwable $e) {
    $errLine = "[" . date('Y-m-d H:i:s') . "] OLT SYNC ERROR: " . $e->getMessage() . "\n";
    @file_put_contents(__DIR__ . '/../logs/sync_olt.log', $errLine, FILE_APPEND);
    echo $errLine;
}
