#!/usr/bin/php
<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

try {
    require_once __DIR__ . "/../config/database.php";
    $pdo = Database::getInstance()->getConnection();
} catch (PDOException $e) {
    die("Database error: " . $e->getMessage());
}

$bulan_ini = date('Y-m');

// Ambil semua pelanggan reguler aktif yang memiliki paket berbayar
$stmt = $pdo->query("
    SELECT p.id, p.id_pelanggan, p.nama_lengkap, p.jatuh_tempo, p.paket_id, pk.harga
    FROM pelanggan p
    LEFT JOIN paket_internet pk ON p.paket_id = pk.id
    WHERE p.status = 'active'
    AND pk.id IS NOT NULL
    AND pk.harga > 0
    AND (p.tipe_pelanggan = 'reguler' OR p.tipe_pelanggan IS NULL)
");

$customers = $stmt->fetchAll();
$created = 0;
$skipped = 0;
$log = date('[Y-m-d H:i:s]') . " - Sinkronisasi invoice (Periode aktif: {$bulan_ini})\n";

foreach ($customers as $customer) {
    $jatuh_tempo = $customer['jatuh_tempo'];
    if (empty($jatuh_tempo) || $jatuh_tempo === '0000-00-00' || $jatuh_tempo === '0000-00-00 00:00:00') {
        $skipped++;
        continue;
    }

    $ym_jatuh_tempo = date('Y-m', strtotime($jatuh_tempo));

    // Jika jatuh tempo pelanggan berada di bulan depan (atau lebih), jangan buat invoice dulu
    if ($ym_jatuh_tempo > $bulan_ini) {
        $skipped++;
        $log .= "  - Skip: {$customer['nama_lengkap']} (jatuh tempo bulan depan: " . date('d-m-Y', strtotime($jatuh_tempo)) . ")\n";
        continue;
    }

    $bulan_jatuh_tempo = date('m', strtotime($jatuh_tempo));
    $tahun_jatuh_tempo = date('Y', strtotime($jatuh_tempo));

    // Cek apakah sudah ada invoice untuk bulan & tahun jatuh tempo tersebut
    $cek = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE pelanggan_id = ? AND MONTH(tgl_jatuh_tempo) = ? AND YEAR(tgl_jatuh_tempo) = ?");
    $cek->execute([$customer['id'], $bulan_jatuh_tempo, $tahun_jatuh_tempo]);

    if ($cek->fetchColumn() == 0) {
        $no_invoice = 'INV/' . $tahun_jatuh_tempo . str_pad($bulan_jatuh_tempo, 2, '0', STR_PAD_LEFT) . '/' . str_pad(rand(1, 9999), 4, '0', STR_PAD_LEFT);
        $tgl_terbit = date('Y-m-d H:i:s');
        $tgl_jatuh_tempo = date('Y-m-d 23:59:59', strtotime($jatuh_tempo));

        $ins = $pdo->prepare("INSERT INTO invoice (pelanggan_id, no_invoice, jumlah, status, tgl_terbit, tgl_jatuh_tempo) VALUES (?, ?, ?, 'pending', ?, ?)");
        $ins->execute([$customer['id'], $no_invoice, $customer['harga'], $tgl_terbit, $tgl_jatuh_tempo]);
        $created++;
        $log .= "  ✓ Buat invoice {$no_invoice} untuk {$customer['nama_lengkap']} - jatuh tempo " . date('d-m-Y', strtotime($jatuh_tempo)) . "\n";
    } else {
        $skipped++;
    }
}

$log .= "Selesai! Dibuat: $created invoice, Dilewati: $skipped\n";

$log_dir = __DIR__ . '/../logs';
if (!is_dir($log_dir)) @mkdir($log_dir, 0755, true);
@file_put_contents($log_dir . '/sync_invoice.log', $log, FILE_APPEND);
if (php_sapi_name() === 'cli' && @is_writable('/var/log')) {
    @file_put_contents('/var/log/sync_invoice.log', $log, FILE_APPEND);
}

echo $log;
