<?php
session_start();
if (!isset($_SESSION['user_id'])) die('Akses ditolak');

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../vendor/autoload.php';

use Dompdf\Dompdf;
use Dompdf\Options;

$pdo = Database::getInstance()->getConnection();

$dari = $_GET['dari'] ?? date('Y-m-01');
$sampai = $_GET['sampai'] ?? date('Y-m-t');

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dari) ||
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $sampai) || $dari > $sampai) {
    die('Periode tanggal tidak valid.');
}

$stmt = $pdo->prepare("
    SELECT tanggal, keterangan, jumlah
    FROM pengeluaran
    WHERE jenis = 'zakat' AND DATE(tanggal) BETWEEN ? AND ?
    ORDER BY tanggal
");
$stmt->execute([$dari, $sampai]);
$pemasukan = $stmt->fetchAll(PDO::FETCH_ASSOC);

$stmt = $pdo->prepare("
    SELECT tanggal, keterangan, jumlah
    FROM zakat_pengeluaran
    WHERE tanggal BETWEEN ? AND ?
    ORDER BY tanggal, id
");
$stmt->execute([$dari, $sampai]);
$pengeluaran = $stmt->fetchAll(PDO::FETCH_ASSOC);

$tahun_periode = (int) date('Y', strtotime($dari));
$stmt_saldo = $pdo->prepare("SELECT saldo FROM zakat_saldo_awal WHERE tahun = ?");
$stmt_saldo->execute([$tahun_periode]);
$saldo_tahun_lalu = (float) ($stmt_saldo->fetchColumn() ?: 0);

$total_masuk_tahun_ini = array_sum(array_column($pemasukan, 'jumlah'));
$total_masuk = $saldo_tahun_lalu + $total_masuk_tahun_ini;
$total_keluar = array_sum(array_column($pengeluaran, 'jumlah'));
$saldo = $total_masuk - $total_keluar;

$stmt = $pdo->query("SELECT key_setting, value FROM pengaturan");
$settings = [];
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $settings[$row['key_setting']] = $row['value'];
}

$company = htmlspecialchars($settings['company_name'] ?? 'ISP Billing');
$tagline = htmlspecialchars($settings['company_tagline'] ?? '');
$address = htmlspecialchars($settings['company_address'] ?? '');
$phone = htmlspecialchars($settings['company_phone'] ?? '');

$logo = $settings['company_logo'] ?? '';
$logo_path = ($logo && file_exists(__DIR__ . '/../../' . $logo))
    ? realpath(__DIR__ . '/../../' . $logo) : '';

$rupiah = function($value) {
    return number_format((float)$value, 0, ',', '.');
};

$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>
body{font-family:Arial,sans-serif;font-size:10px;color:#222}
.kop{position:relative;width:100%;border-bottom:3px double #4e4376;padding-bottom:8px;margin-bottom:10px;min-height:0}
h2{text-align:center;margin:8px 0 4px}
h4{text-align:center;font-weight:normal;margin:0 0 15px}
.section{margin-top:18px;font-size:12px;font-weight:bold}
table{width:100%;border-collapse:collapse;margin-top:7px}
th,td{border:1px solid #555;padding:6px}
th{background:#e8e8e8}
.num{text-align:right}
.total{font-weight:bold;background:#eee}
.summary{width:55%;margin-left:auto;margin-top:20px}
.summary td{padding:8px}
.footer{text-align:center;margin-top:25px;color:#666;font-size:9px}
</style></head><body>
<div class="kop" style="position:relative;width:100%;border-bottom:3px double #4e4376;padding-bottom:8px;margin-bottom:10px;min-height:0;">
    ' . ($logo_path ? '<img src="' . htmlspecialchars($logo_path, ENT_QUOTES) . '" style="position:absolute;left:0;top:0;max-height:70px;max-width:80px;">' : '') . '
    <div style="width:100%;text-align:center;">
        <h2 style="margin:0;">' . $company . '</h2>
        <small style="color:#666;">' . $tagline . '</small><br>
        <small style="color:#666;">' . $address . '</small><br>
        <small style="color:#666;">Telp/WA: ' . $phone . '</small>
    </div>
</div>
<h2>LAPORAN KEUANGAN ZAKAT</h2>
<h4>Periode ' . date('d-m-Y', strtotime($dari)) . ' s/d ' . date('d-m-Y', strtotime($sampai)) . '</h4>

<div class="section">A. PEMASUKAN ZAKAT</div>
<table><thead><tr><th width="35">No</th><th width="85">Tanggal</th><th>Keterangan</th><th width="120">Jumlah (Rp)</th></tr></thead><tbody>';

$no_masuk = 1;
if ($saldo_tahun_lalu > 0) {
    $html .= '<tr style="background:#f8fafc;"><td>' . ($no_masuk++) . '</td><td>01-01-' . $tahun_periode . '</td><td><strong>Saldo Zakat Tahun Lalu (' . ($tahun_periode - 1) . ')</strong></td><td class="num"><strong>' .
        $rupiah($saldo_tahun_lalu) . '</strong></td></tr>';
}
foreach ($pemasukan as $row) {
    $html .= '<tr><td>' . ($no_masuk++) . '</td><td>' .
        date('d-m-Y', strtotime($row['tanggal'])) . '</td><td>' .
        htmlspecialchars($row['keterangan'] ?? '') . '</td><td class="num">' .
        $rupiah($row['jumlah']) . '</td></tr>';
}
if ($no_masuk === 1) $html .= '<tr><td colspan="4" style="text-align:center">Tidak ada pemasukan</td></tr>';

$html .= '<tr class="total"><td colspan="3">TOTAL PEMASUKAN</td><td class="num">' . $rupiah($total_masuk) . '</td></tr></tbody></table>

<div class="section">B. PENGELUARAN / PENYALURAN ZAKAT</div>
<table><thead><tr><th width="35">No</th><th width="85">Tanggal</th><th>Keterangan / Penerima</th><th width="120">Jumlah (Rp)</th></tr></thead><tbody>';

foreach ($pengeluaran as $i => $row) {
    $html .= '<tr><td>' . ($i+1) . '</td><td>' .
        date('d-m-Y', strtotime($row['tanggal'])) . '</td><td>' .
        htmlspecialchars($row['keterangan']) . '</td><td class="num">' .
        $rupiah($row['jumlah']) . '</td></tr>';
}
if (!$pengeluaran) $html .= '<tr><td colspan="4" style="text-align:center">Tidak ada penyaluran</td></tr>';

$html .= '<tr class="total"><td colspan="3">TOTAL PENYALURAN</td><td class="num">' . $rupiah($total_keluar) . '</td></tr>
</tbody></table>

<table class="summary">
<tr><td>Total Pemasukan</td><td class="num">Rp ' . $rupiah($total_masuk) . '</td></tr>
<tr><td>Total Penyaluran</td><td class="num">Rp ' . $rupiah($total_keluar) . '</td></tr>
<tr class="total"><td>SALDO ZAKAT</td><td class="num">Rp ' . $rupiah($saldo) . '</td></tr>
</table>
<div class="footer">Dicetak: ' . date('d-m-Y H:i:s') . '</div>
</body></html>';

$options = new Options();
$options->set('isRemoteEnabled', true);
$options->set('chroot', realpath(__DIR__ . '/../../'));
$options->set('isHtml5ParserEnabled', true);

$pdf = new Dompdf($options);
$pdf->loadHtml($html, 'UTF-8');
$pdf->setPaper('A4', 'portrait');
$pdf->render();
$pdf->stream('Laporan-Zakat-' . $dari . '-sd-' . $sampai . '.pdf', ['Attachment' => false]);
exit;
