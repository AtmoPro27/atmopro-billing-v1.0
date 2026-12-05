<?php
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../vendor/autoload.php';

use Dompdf\Dompdf;
use Dompdf\Options;

$pdo = Database::getInstance()->getConnection();

$periode = $_GET['periode'] ?? 'bulanan';
$bulan = $_GET['bulan'] ?? date('Y-m');
$tahun = (int)($_GET['tahun'] ?? date('Y'));

if ($periode === 'tahunan') {
    if ($tahun < 2000 || $tahun > 2100) exit('Tahun tidak valid.');
    $dari = sprintf('%04d-01-01', $tahun);
    $sampai = sprintf('%04d-12-31', $tahun);
    $judul_periode = 'Tahun ' . $tahun;
} else {
    if (!preg_match('/^(\d{4})-(\d{2})$/', $bulan, $m) ||
        !checkdate((int)$m[2], 1, (int)$m[1])) {
        exit('Bulan tidak valid.');
    }

    $tahun = (int)$m[1];
    $dari = $bulan . '-01';
    $sampai = date('Y-m-t', strtotime($dari));

    $nama_bulan = [
        1=>'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
        'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'
    ];
    $judul_periode = $nama_bulan[(int)$m[2]] . ' ' . $tahun;
}

$stmt = $pdo->prepare("
    SELECT tanggal, jenis, keterangan, jumlah
    FROM pengeluaran
    WHERE DATE(tanggal) BETWEEN ? AND ?
    ORDER BY tanggal ASC, id ASC
");
$stmt->execute([$dari, $sampai]);
$data = $stmt->fetchAll(PDO::FETCH_ASSOC);
$total = array_sum(array_column($data, 'jumlah'));

$jenis_label = [
    'rutin' => 'Rutin',
    'maintenance' => 'Maintenance',
    'bagi_hasil' => 'Bagi Hasil',
    'psb' => 'PSB',
    'zakat' => 'Zakat'
];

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
    ? realpath(__DIR__ . '/../../' . $logo) : '';

$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$html = '<!DOCTYPE html><html><head><meta charset="UTF-8">
<style>
body{font-family:Arial,sans-serif;font-size:10px}
.kop{position:relative;width:100%;border-bottom:3px double #4e4376;padding-bottom:8px;margin-bottom:12px}
.kop img{position:absolute;left:0;top:0;max-height:70px;max-width:80px}
.kop-text{text-align:center}
.kop h2{margin:0;font-size:17px}
.kop small{color:#666}
h3{text-align:center;margin:12px 0 4px}
.periode{text-align:center;color:#666;margin-bottom:12px}
table{width:100%;border-collapse:collapse;margin-top:12px}
th,td{border:1px solid #333;padding:6px}
th{background:#4e4376;color:white;text-align:center}
.num{text-align:right;white-space:nowrap}
.total{background:#d4edda;font-weight:bold}
.footer{text-align:center;margin-top:20px;font-size:9px;color:#666}
</style></head><body>';

$html .= '<div class="kop">';
if ($logo_path) $html .= '<img src="' . $e($logo_path) . '">';
$html .= '<div class="kop-text">
<h2>' . $e($company_name) . '</h2>
<small>' . $e($tagline) . '</small><br>
<small>' . $e($address) . '</small><br>
<small>Telp/WA: ' . $e($phone) . '</small>
</div></div>';

$html .= '<h3>LAPORAN PENGELUARAN</h3>
<div class="periode">Periode: ' . $e($judul_periode) . '</div>
<table>
<thead><tr>
<th width="35">No</th><th width="80">Tanggal</th>
<th width="90">Jenis</th><th>Keterangan</th>
<th width="110">Jumlah (Rp)</th>
</tr></thead><tbody>';

if (!$data) {
    $html .= '<tr><td colspan="5" style="text-align:center">Tidak ada data pengeluaran.</td></tr>';
} else {
    foreach ($data as $i => $row) {
        $jenis = $jenis_label[$row['jenis']] ?? $row['jenis'];
        $html .= '<tr>
        <td style="text-align:center">' . ($i + 1) . '</td>
        <td>' . date('d-m-Y', strtotime($row['tanggal'])) . '</td>
        <td>' . $e($jenis) . '</td>
        <td>' . nl2br($e($row['keterangan'])) . '</td>
        <td class="num">' . number_format((float)$row['jumlah'], 0, ',', '.') . '</td>
        </tr>';
    }
}

$html .= '</tbody><tfoot>
<tr class="total">
<td colspan="4">TOTAL PENGELUARAN (' . count($data) . ' DATA)</td>
<td class="num">' . number_format($total, 0, ',', '.') . '</td>
</tr></tfoot></table>
<div class="footer">Dicetak: ' . date('d-m-Y H:i:s') . '</div>
</body></html>';

$options = new Options();
$options->set('isRemoteEnabled', true);
$options->set('chroot', realpath(__DIR__ . '/../../'));
$options->set('isHtml5ParserEnabled', true);

$pdf = new Dompdf($options);
$pdf->loadHtml($html, 'UTF-8');
$pdf->setPaper('A4', 'landscape');
$pdf->render();
$pdf->stream('pengeluaran_' . $dari . '_sd_' . $sampai . '.pdf', [
    'Attachment' => false
]);
