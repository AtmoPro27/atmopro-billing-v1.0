<?php
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../vendor/autoload.php';

use Dompdf\Dompdf;
use Dompdf\Options;

$pdo = Database::getInstance()->getConnection();

// Data sama persis dengan tabel Daftar Investor & Bagi Hasil.
$stmt = $pdo->query("
    SELECT
        nama,
        modal,
        prosentase,
        bagi_hasil_per_bulan AS total_bagi_hasil
    FROM investor
    ORDER BY nama ASC
");
$data = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Profil perusahaan.
$stmt = $pdo->query("SELECT key_setting, value FROM pengaturan");
$company = [];

foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $company[$row['key_setting']] = $row['value'];
}

$company_name = $company['company_name'] ?? 'Billing System';
$tagline = $company['company_tagline'] ?? '';
$address = $company['company_address'] ?? '';
$phone = $company['company_phone'] ?? '';
$logo = $company['company_logo'] ?? '';

$logo_path = ($logo && file_exists(__DIR__ . '/../../' . $logo))
    ? realpath(__DIR__ . '/../../' . $logo)
    : '';

$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$html = '<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<style>
    @page { margin: 35px; }
    body { font-family: Arial, sans-serif; font-size: 10px; color: #333; }
    .kop {
        position: relative;
        border-bottom: 3px double #4e4376;
        padding-bottom: 10px;
        margin-bottom: 18px;
    }
    .kop img {
        position: absolute;
        left: 0;
        top: 0;
        max-height: 65px;
        max-width: 80px;
    }
    .kop-text { text-align: center; }
    .kop h2 { margin: 0; font-size: 18px; color: #4e4376; }
    .kop small { color: #666; }
    h3 { text-align: center; margin: 15px 0; }
    table { width: 100%; border-collapse: collapse; }
    th, td { border: 1px solid #bbb; padding: 8px; }
    th { background: #4e4376; color: white; text-align: center; }
    .num { text-align: right; white-space: nowrap; }
    .center { text-align: center; }
    .footer { text-align: center; margin-top: 18px; font-size: 9px; color: #666; }
</style>
</head>
<body>';

$html .= '<div class="kop">';

if ($logo_path) {
    $html .= '<img src="' . $e($logo_path) . '">';
}

$html .= '<div class="kop-text">
    <h2>' . $e($company_name) . '</h2>
    <small>' . $e($tagline) . '</small><br>
    <small>' . $e($address) . '</small><br>
    <small>Telp/WA: ' . $e($phone) . '</small>
</div>
</div>

<h3>DAFTAR INVESTOR &amp; BAGI HASIL</h3>

<table>
<thead>
<tr>
    <th width="35">No</th>
    <th>Nama Investor</th>
    <th width="140">Modal</th>
    <th width="100">Prosentase</th>
    <th width="150">Bagi Hasil / Bulan</th>
</tr>
</thead>
<tbody>';

if (!$data) {
    $html .= '<tr><td colspan="5" class="center">Belum ada data investor</td></tr>';
} else {
    foreach ($data as $i => $row) {
        $html .= '<tr>
            <td class="center">' . ($i + 1) . '</td>
            <td><strong>' . $e($row['nama']) . '</strong></td>
            <td class="num">Rp ' . number_format((float)$row['modal'], 0, ',', '.') . '</td>
            <td class="num">' . number_format((float)$row['prosentase'], 2, ',', '.') . '%</td>
            <td class="num">Rp ' . number_format((float)$row['total_bagi_hasil'], 0, ',', '.') . '</td>
        </tr>';
    }
}

$html .= '</tbody>
</table>

<div class="footer">Dicetak: ' . date('d-m-Y H:i:s') . '</div>
</body>
</html>';

$options = new Options();
$options->set('isRemoteEnabled', true);
$options->set('chroot', realpath(__DIR__ . '/../../'));
$options->set('isHtml5ParserEnabled', true);

$pdf = new Dompdf($options);
$pdf->loadHtml($html, 'UTF-8');
$pdf->setPaper('A4', 'landscape');
$pdf->render();

$pdf->stream('daftar_investor_bagi_hasil.pdf', [
    'Attachment' => false
]);
