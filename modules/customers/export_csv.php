<?php
require_once __DIR__ . '/../../includes/auth_check.php';

try {
    require_once __DIR__ . '/../../config/database.php';
    require_once __DIR__ . '/../../vendor/autoload.php';

    $pdo = Database::getInstance()->getConnection();

    $status_filter = $_GET['status'] ?? '';
    $status_labels = [
        ''         => 'SEMUA PELANGGAN',
        'active'   => 'PELANGGAN AKTIF',
        'inactive' => 'PELANGGAN ISOLIR',
        'blocked'  => 'PELANGGAN BLOKIR'
    ];

    if (!array_key_exists($status_filter, $status_labels)) {
        http_response_code(400);
        exit('Kategori ekspor tidak valid.');
    }

    $where = " WHERE (p.tipe_pelanggan = 'reguler' OR p.tipe_pelanggan IS NULL)";
    $params = [];

    if ($status_filter !== '') {
        $where .= " AND p.status = ?";
        $params[] = $status_filter;
    }

    $sql = "
        SELECT
            p.id_pelanggan,
            p.nama_lengkap,
            p.alamat,
            p.no_telepon,
            pk.nama_paket,
            pk.harga,
            p.jatuh_tempo,
            p.status,
            p.created_at
        FROM pelanggan p
        LEFT JOIN paket_internet pk ON p.paket_id = pk.id
        $where
        ORDER BY p.nama_lengkap ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $escape = static function ($value) {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    };

    $rows = '';
    $no = 1;

    foreach ($customers as $cust) {
        $status_text = [
            'active'   => 'AKTIF',
            'inactive' => 'ISOLIR',
            'blocked'  => 'BLOKIR'
        ][$cust['status']] ?? strtoupper((string)$cust['status']);

        $status_color = [
            'active'   => '#198754',
            'inactive' => '#dc3545',
            'blocked'  => '#343a40'
        ][$cust['status']] ?? '#555';

        $harga = ($cust['harga'] !== null)
            ? 'Rp ' . number_format((float)$cust['harga'], 0, ',', '.')
            : '-';

        $jatuh_tempo = !empty($cust['jatuh_tempo'])
            ? date('d-m-Y', strtotime($cust['jatuh_tempo']))
            : '-';

        $rows .= '<tr>
            <td class="center">' . $no++ . '</td>
            <td>' . $escape($cust['id_pelanggan']) . '</td>
            <td>' . $escape($cust['nama_lengkap']) . '</td>
            <td>' . nl2br($escape($cust['alamat'])) . '</td>
            <td>' . $escape($cust['no_telepon']) . '</td>
            <td>' . $escape($cust['nama_paket'] ?: '-') . '</td>
            <td class="right">' . $harga . '</td>
            <td class="center">' . $jatuh_tempo . '</td>
            <td class="center"><span style="color:' . $status_color . ';font-weight:bold;">' . $status_text . '</span></td>
        </tr>';
    }

    if ($rows === '') {
        $rows = '<tr><td colspan="9" class="center">Tidak ada data pelanggan untuk kategori ini.</td></tr>';
    }

    $tanggal_cetak = date('d-m-Y H:i');
    $judul = $status_labels[$status_filter];

    // Profil perusahaan — mengikuti format export_income.php
    $stmt_company = $pdo->query("SELECT key_setting, value FROM pengaturan");
    $company = [];
    foreach ($stmt_company->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $company[$row['key_setting']] = $row['value'];
    }

    $company_name    = $company['company_name'] ?? 'Billing System';
    $company_tagline = $company['company_tagline'] ?? '';
    $company_address = $company['company_address'] ?? '';
    $company_phone   = $company['company_phone'] ?? '';
    $company_logo    = $company['company_logo'] ?? '';

    $logo_data = '';
    if (!empty($company_logo)) {
        $logo_file = __DIR__ . '/../../' . ltrim($company_logo, '/');
        if (is_file($logo_file)) {
            $mime = mime_content_type($logo_file);
            $logo_data = 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($logo_file));
        }
    }

    $html = '<!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <style>
            @page { margin: 25px 25px 35px 25px; }
            body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #222; }
            h2 { margin: 0; color: #0d5c1e; font-size: 16px; }
            .header { text-align: center; border-bottom: 2px solid #0d5c1e; padding-bottom: 8px; margin-bottom: 10px; }
            .header small { color: #666; }
            .info { margin-bottom: 15px; color: #555; font-size: 9px; }
            table { width: 100%; border-collapse: collapse; }
            th { background: #e9ecef; font-weight: bold; text-align: center; }
            th, td { border: 1px solid #999; padding: 5px 4px; vertical-align: top; }
            .center { text-align: center; }
            .right { text-align: right; }
            .footer { margin-top: 12px; text-align: right; font-size: 8px; color: #666; }
        </style>
    </head>
    <body>
        <div class="header" style="position:relative; width:100%; border-bottom:2px solid #0d5c1e; padding-bottom:8px; margin-bottom:10px;">
            ' . ($logo_data ? '<img src="' . $logo_data . '" style="position:absolute; left:0; top:0; max-height:70px; max-width:80px;">' : '') . '
            <div style="width:100%; text-align:center;">
                <h2>' . $escape($company_name) . '</h2>
                ' . ($company_tagline ? '<small>' . $escape($company_tagline) . '</small><br>' : '') . '
                ' . ($company_address ? '<small>' . $escape($company_address) . '</small><br>' : '') . '
                ' . ($company_phone ? '<small>Telp/WA: ' . $escape($company_phone) . '</small>' : '') . '
            </div>
        </div>
        <h2 style="text-align:center; margin:5px 0 8px; font-size:14px;">' . $judul . '</h2>
        <div class="info">Dicetak: ' . $tanggal_cetak . ' &nbsp; | &nbsp; Jumlah data: ' . count($customers) . '</div>
        <table>
            <thead>
                <tr>
                    <th style="width:4%">No</th>
                    <th style="width:9%">ID Pelanggan</th>
                    <th style="width:15%">Nama</th>
                    <th style="width:22%">Alamat</th>
                    <th style="width:10%">Telepon</th>
                    <th style="width:12%">Paket</th>
                    <th style="width:10%">Harga</th>
                    <th style="width:9%">Jatuh Tempo</th>
                    <th style="width:9%">Status</th>
                </tr>
            </thead>
            <tbody>' . $rows . '</tbody>
        </table>
        <div class="footer">Total pelanggan: ' . count($customers) . '</div>
    </body>
    </html>';

    $dompdf = new \Dompdf\Dompdf([
        'isRemoteEnabled' => false,
        'defaultFont' => 'DejaVu Sans'
    ]);
    $dompdf->loadHtml($html, 'UTF-8');
    $dompdf->setPaper('A4', 'landscape');
    $dompdf->render();

    $filename = 'data_pelanggan_' . $status_filter . '_' . date('Ymd_His') . '.pdf';
    $dompdf->stream($filename, ['Attachment' => false]);
    exit;

} catch (Throwable $e) {
    error_log('Export pelanggan PDF error: ' . $e->getMessage());
    http_response_code(500);
    exit('Gagal membuat PDF. Periksa log server.');
}
?>
