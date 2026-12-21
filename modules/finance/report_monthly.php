<?php
require_once __DIR__ . '/../../includes/auth_check.php';

include '../../includes/header.php';

$bulan = $_GET['bulan'] ?? date('Y-m');

try {
    require_once __DIR__ . "/../../config/database.php";
    $pdo = Database::getInstance()->getConnection();

    // Ambil data invoice yang sudah paid untuk bulan yang dipilih
    $stmt = $pdo->prepare("
        SELECT i.*, p.nama_lengkap, DATE(i.tgl_bayar) as tgl_bayar_only
        FROM invoice i
        LEFT JOIN pelanggan p ON i.pelanggan_id = p.id
        WHERE i.status = 'paid' AND DATE_FORMAT(i.tgl_bayar, '%Y-%m') = ?
        ORDER BY i.tgl_bayar ASC
    ");
    $stmt->execute([$bulan]);
    $invoices = $stmt->fetchAll();

    $total = array_sum(array_column($invoices, 'jumlah'));

    // Rekap per hari, per metode bayar, dan per penerima
    $rekap_harian = [];
    $rekap_metode = [];
    $rekap_penerima = [];

    foreach ($invoices as $inv) {
        $tgl = $inv['tgl_bayar_only'];
        if (!isset($rekap_harian[$tgl])) {
            $rekap_harian[$tgl] = ['total' => 0, 'jml' => 0];
        }
        $rekap_harian[$tgl]['total'] += $inv['jumlah'];
        $rekap_harian[$tgl]['jml']++;

        $metode = !empty($inv['metode_bayar']) ? strtoupper(trim($inv['metode_bayar'])) : 'LAINNYA';
        if (!isset($rekap_metode[$metode])) {
            $rekap_metode[$metode] = ['total' => 0, 'jml' => 0];
        }
        $rekap_metode[$metode]['total'] += $inv['jumlah'];
        $rekap_metode[$metode]['jml']++;

        $penerima = !empty($inv['paid_by']) ? strtoupper(trim($inv['paid_by'])) : ($metode === 'PAYMENT GATEWAY' ? 'PG' : '-');
        $key_penerima = $metode . ' - ' . $penerima;
        if (!isset($rekap_penerima[$key_penerima])) {
            $rekap_penerima[$key_penerima] = [
                'metode' => $metode,
                'penerima' => $penerima,
                'total' => 0,
                'jml' => 0
            ];
        }
        $rekap_penerima[$key_penerima]['total'] += $inv['jumlah'];
        $rekap_penerima[$key_penerima]['jml']++;
    }

    arsort($rekap_metode);
    uasort($rekap_penerima, fn($a, $b) => $b['total'] <=> $a['total']);

} catch(PDOException $e) {
    $error = $e->getMessage();
    $invoices = [];
    $rekap_harian = [];
    $rekap_metode = [];
    $rekap_penerima = [];
    $total = 0;
}
?>

<div class="card">
    <div class="card-header">
        <i class="fas fa-calendar-alt"></i> Laporan Pendapatan Bulanan
        <a href="income.php" class="btn btn-secondary btn-sm float-end">Kembali</a>
    </div>
    <div class="card-body">
        <form method="GET" class="row mb-3">
            <div class="col-md-4">
                <input type="month" name="bulan" class="form-control" value="<?= htmlspecialchars($bulan) ?>">
            </div>
            <div class="col-md-2">
                <button type="submit" class="btn btn-primary">Tampilkan</button>
            </div>
        </form>

        <?php if (isset($error)): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <div class="alert alert-info">
            <strong>Bulan:</strong> <?= date('F Y', strtotime($bulan . '-01')) ?><br>
            <strong>Jumlah Transaksi:</strong> <?= count($invoices) ?> pembayaran<br>
            <strong>Total Pendapatan:</strong> Rp <?= number_format($total, 0, ',', '.') ?>
        </div>

        <div class="row mb-3">
            <div class="col-md-6 mb-3 mb-md-0">
                <div class="card h-100">
                    <div class="card-header bg-info text-white">Rekap per Metode Bayar</div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered mb-0">
                                <thead class="table-light">
                                    <tr><th>Metode Bayar</th><th>Transaksi</th><th>Total</th></tr>
                                </thead>
                                <tbody>
                                    <?php if (count($rekap_metode) > 0): ?>
                                        <?php foreach ($rekap_metode as $metode => $data): ?>
                                            <tr>
                                                <td><strong><?= htmlspecialchars($metode) ?></strong></td>
                                                <td><?= $data['jml'] ?> transaksi</td>
                                                <td>Rp <?= number_format($data['total'], 0, ',', '.') ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr><td colspan="3" class="text-center">Belum ada data pembayaran</td></tr>
                                    <?php endif; ?>
                                </tbody>
                                <tfoot class="table-info">
                                    <tr>
                                        <th>Total</th>
                                        <th><?= count($invoices) ?> transaksi</th>
                                        <th>Rp <?= number_format($total, 0, ',', '.') ?></th>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card h-100">
                    <div class="card-header bg-warning text-dark">Rekap per Penerima & Metode</div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered mb-0">
                                <thead class="table-light">
                                    <tr><th>Metode</th><th>Diterima Oleh</th><th>Transaksi</th><th>Total</th></tr>
                                </thead>
                                <tbody>
                                    <?php if (count($rekap_penerima) > 0): ?>
                                        <?php foreach ($rekap_penerima as $item): ?>
                                            <tr>
                                                <td><?= htmlspecialchars($item['metode']) ?></td>
                                                <td><strong><?= htmlspecialchars($item['penerima']) ?></strong></td>
                                                <td><?= $item['jml'] ?></td>
                                                <td>Rp <?= number_format($item['total'], 0, ',', '.') ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr><td colspan="4" class="text-center">Belum ada data pembayaran</td></tr>
                                    <?php endif; ?>
                                </tbody>
                                <tfoot class="table-info">
                                    <tr>
                                        <th colspan="2">Total</th>
                                        <th><?= count($invoices) ?></th>
                                        <th>Rp <?= number_format($total, 0, ',', '.') ?></th>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            <div class="col-md-6">
                <div class="card">
                    <div class="card-header bg-primary text-white">Rekap Harian</div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered">
                                <thead class="table-light">
                                    <tr><th>Tanggal</th><th>Jumlah</th><th>Transaksi</th></tr>
                                </thead>
                                <tbody>
                                    <?php if (count($rekap_harian) > 0): ?>
                                        <?php foreach ($rekap_harian as $tgl => $data_hari): ?>
                                            <tr>
                                                <td><?= date('d-m-Y', strtotime($tgl)) ?></td>
                                                <td>Rp <?= number_format($data_hari['total'], 0, ',', '.') ?></td>
                                                <td><?= $data_hari['jml'] ?> transaksi</td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr><td colspan="3" class="text-center">Belum ada data pembayaran</td></tr>
                                    <?php endif; ?>
                                </tbody>
                                <tfoot class="table-info">
                                    <tr>
                                        <th>Total</th>
                                        <th>Rp <?= number_format($total, 0, ',', '.') ?></th>
                                        <th><?= count($invoices) ?> transaksi</th>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card">
                    <div class="card-header bg-success text-white">Detail Transaksi</div>
                    <div class="card-body" style="max-height: 500px; overflow-y: auto;">
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered">
                                <thead class="table-light">
                                    <tr><th>No Invoice</th><th>Pelanggan</th><th>Jumlah</th><th>Tgl Bayar</th><th>Metode</th><th>Diterima Oleh</th></tr>
                                </thead>
                                <tbody>
                                    <?php if (count($invoices) > 0): ?>
                                        <?php foreach ($invoices as $inv): ?>
                                            <tr>
                                                <td><?= htmlspecialchars($inv['no_invoice']) ?></td>
                                                <td><?= htmlspecialchars($inv['nama_lengkap'] ?? '-') ?></td>
                                                <td>Rp <?= number_format($inv['jumlah'], 0, ',', '.') ?></td>
                                                <td><?= date('d-m-Y H:i:s', strtotime($inv['tgl_bayar'])) ?></td>
                                                <td><?= htmlspecialchars($inv['metode_bayar'] ?? '-') ?></td>
                                                <td><?= htmlspecialchars($inv['paid_by'] ?? '-') ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr><td colspan="6" class="text-center">Belum ada data pembayaran</td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include '../../includes/footer.php'; ?>
