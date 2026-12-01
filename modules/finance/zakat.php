<?php
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../config/database.php';

$pdo = Database::getInstance()->getConnection();

$tahun = (int)($_GET['tahun'] ?? date('Y'));
if ($tahun < 2000 || $tahun > 2100) {
    $tahun = (int)date('Y');
}

$tanggal_awal = sprintf('%04d-01-01', $tahun);
$tanggal_akhir = sprintf('%04d-12-31', $tahun);

function rupiahZakat($angka) {
    return 'Rp ' . number_format((float)$angka, 0, ',', '.');
}

// Simpan saldo tahun lalu
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'simpan_saldo') {
    $tahun_post = (int)($_POST['tahun'] ?? 0);
    $saldo_post = $_POST['saldo'] ?? '';

    if (
        $tahun_post !== $tahun ||
        !is_numeric($saldo_post) ||
        (float)$saldo_post < 0
    ) {
        header('Location: zakat.php?tahun=' . $tahun . '&error=' . urlencode('Saldo tidak valid.'));
        exit;
    }

    $stmt = $pdo->prepare("
        INSERT INTO zakat_saldo_awal (tahun, saldo)
        VALUES (?, ?)
        ON DUPLICATE KEY UPDATE saldo = VALUES(saldo)
    ");
    $stmt->execute([$tahun, $saldo_post]);

    header('Location: zakat.php?tahun=' . $tahun . '&success=' . urlencode('Saldo tahun lalu berhasil disimpan.'));
    exit;
}

// Hapus saldo tahun lalu
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'hapus_saldo') {
    $tahun_post = (int)($_POST['tahun'] ?? 0);
    if ($tahun_post !== $tahun) {
        header('Location: zakat.php?tahun=' . $tahun . '&error=' . urlencode('Tahun saldo tidak valid.'));
        exit;
    }

    $stmt = $pdo->prepare("DELETE FROM zakat_saldo_awal WHERE tahun = ?");
    $stmt->execute([$tahun]);
    header('Location: zakat.php?tahun=' . $tahun . '&success=' . urlencode('Saldo tahun lalu berhasil dihapus.'));
    exit;
}

// Ambil saldo tahun lalu yang diinput manual
$stmt = $pdo->prepare("SELECT saldo FROM zakat_saldo_awal WHERE tahun = ?");
$stmt->execute([$tahun]);
$saldo_awal_row = $stmt->fetch(PDO::FETCH_ASSOC);
$ada_saldo_awal = (bool)$saldo_awal_row;
$saldo_tahun_lalu = (float)($saldo_awal_row['saldo'] ?? 0);
$edit_saldo = ($_GET['edit_saldo'] ?? '') === '1';

// Ambil pemasukan zakat otomatis dan kelompokkan per bulan
$stmt = $pdo->prepare("
    SELECT MONTH(tanggal) AS bulan, SUM(jumlah) AS total
    FROM pengeluaran
    WHERE jenis = 'zakat'
      AND tanggal >= ?
      AND tanggal < DATE_ADD(?, INTERVAL 1 DAY)
    GROUP BY MONTH(tanggal)
");
$stmt->execute([$tanggal_awal, $tanggal_akhir]);
$data_bulanan = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

$nama_bulan = [
    1 => 'Januari', 2 => 'Februari', 3 => 'Maret',
    4 => 'April', 5 => 'Mei', 6 => 'Juni',
    7 => 'Juli', 8 => 'Agustus', 9 => 'September',
    10 => 'Oktober', 11 => 'November', 12 => 'Desember'
];

$total_pemasukan = 0;
foreach ($nama_bulan as $nomor => $nama) {
    $total_pemasukan += (float)($data_bulanan[$nomor] ?? 0);
}

// Ambil seluruh penyaluran zakat pada tahun terpilih
$stmt = $pdo->prepare("
    SELECT id, tanggal, keterangan, jumlah
    FROM zakat_pengeluaran
    WHERE tanggal BETWEEN ? AND ?
    ORDER BY tanggal DESC, id DESC
");
$stmt->execute([$tanggal_awal, $tanggal_akhir]);
$pengeluaran = $stmt->fetchAll(PDO::FETCH_ASSOC);

$total_keluar = array_sum(array_column($pengeluaran, 'jumlah'));
$total_tersedia = $saldo_tahun_lalu + $total_pemasukan;
$saldo_akhir = $total_tersedia - $total_keluar;

include '../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap">
    <h4><i class="fas fa-hand-holding-heart text-success"></i> KEUANGAN ZAKAT</h4>
    <a href="export_zakat_pdf.php?dari=<?= $tahun ?>-01-01&sampai=<?= $tahun ?>-12-31"
       target="_blank" class="btn btn-danger">
        <i class="fas fa-file-pdf"></i> Export PDF
    </a>
</div>

<?php if (!empty($_GET['success'])): ?>
    <div class="alert alert-success"><?= htmlspecialchars($_GET['success']) ?></div>
<?php endif; ?>
<?php if (!empty($_GET['error'])): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($_GET['error']) ?></div>
<?php endif; ?>

<div class="row mb-3">
    <div class="col-md-4 mb-2">
        <div class="card bg-success text-white h-100">
            <div class="card-body">
                <small>TOTAL SALDO TERSEDIA</small>
                <h3><?= rupiahZakat($total_tersedia) ?></h3>
                <small>Saldo tahun lalu + pemasukan tahun <?= $tahun ?></small>
            </div>
        </div>
    </div>
    <div class="col-md-4 mb-2">
        <div class="card bg-danger text-white h-100">
            <div class="card-body">
                <small>TOTAL PENYALURAN</small>
                <h3><?= rupiahZakat($total_keluar) ?></h3>
                <small>Penyaluran selama tahun <?= $tahun ?></small>
            </div>
        </div>
    </div>
    <div class="col-md-4 mb-2">
        <div class="card bg-primary text-white h-100">
            <div class="card-body">
                <small>SALDO AKHIR</small>
                <h3><?= rupiahZakat($saldo_akhir) ?></h3>
                <small>Saldo tersedia dikurangi penyaluran</small>
            </div>
        </div>
    </div>
</div>

<div class="card mb-3">
    <div class="card-body">
        <form method="GET" class="form-inline">
            <label class="mr-2">Tahun:</label>
            <select name="tahun" class="form-control mr-2">
                <?php for ($y = date('Y') + 1; $y >= 2020; $y--): ?>
                    <option value="<?= $y ?>" <?= $tahun === $y ? 'selected' : '' ?>><?= $y ?></option>
                <?php endfor; ?>
            </select>
            <button class="btn btn-primary"><i class="fas fa-filter"></i> Tampilkan</button>
        </form>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header bg-secondary text-white">
        <i class="fas fa-wallet"></i> SALDO TAHUN LALU
    </div>
    <div class="card-body">
        <?php if (!$ada_saldo_awal || $edit_saldo): ?>
            <form method="POST" class="form-inline">
                <input type="hidden" name="aksi" value="simpan_saldo">
                <input type="hidden" name="tahun" value="<?= $tahun ?>">
                <label class="mr-2">Saldo awal tahun <?= $tahun ?>:</label>
                <div class="input-group mr-2 mb-2">
                    <div class="input-group-prepend"><span class="input-group-text">Rp</span></div>
                    <input type="number" name="saldo" class="form-control"
                           min="0" step="0.01" required
                           value="<?= htmlspecialchars((string)$saldo_tahun_lalu) ?>"
                           style="min-width:180px">
                </div>
                <button type="submit" class="btn btn-success mb-2">
                    <i class="fas fa-save"></i> <?= $ada_saldo_awal ? 'Simpan Perubahan' : 'Simpan Saldo' ?>
                </button>
                <?php if ($ada_saldo_awal): ?>
                    <a href="zakat.php?tahun=<?= $tahun ?>" class="btn btn-light border mb-2 ml-2">Batal</a>
                <?php endif; ?>
            </form>
        <?php else: ?>
            <div class="d-flex justify-content-between align-items-center flex-wrap">
                <div>
                    <small class="text-muted d-block">Saldo awal tahun <?= $tahun ?></small>
                    <h4 class="mb-0"><?= rupiahZakat($saldo_tahun_lalu) ?></h4>
                </div>
                <div class="mt-2">
                    <a href="zakat.php?tahun=<?= $tahun ?>&edit_saldo=1" class="btn btn-warning btn-sm">
                        <i class="fas fa-edit"></i> Edit
                    </a>
                    <form method="POST" class="d-inline"
                          onsubmit="return confirm('Yakin ingin menghapus saldo tahun lalu <?= $tahun ?>?')">
                        <input type="hidden" name="aksi" value="hapus_saldo">
                        <input type="hidden" name="tahun" value="<?= $tahun ?>">
                        <button type="submit" class="btn btn-danger btn-sm">
                            <i class="fas fa-trash"></i> Hapus
                        </button>
                    </form>
                </div>
            </div>
        <?php endif; ?>
        <small class="text-muted d-block mt-2">
            Saldo ini diisi manual dan menjadi saldo awal untuk tahun <?= $tahun ?>.
        </small>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header bg-success text-white">
        <i class="fas fa-arrow-down"></i> TABEL PEMASUKAN ZAKAT TAHUN <?= $tahun ?>
        <small class="float-right">Sumber: Pengeluaran Keuangan Otomatis</small>
    </div>
    <div class="card-body table-responsive">
        <table class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th width="60">No</th>
                    <th>Bulan / Keterangan</th>
                    <th class="text-right">Jumlah</th>
                </tr>
            </thead>
            <tbody>
                <tr class="font-weight-bold table-info">
                    <td>-</td>
                    <td>SALDO TAHUN LALU</td>
                    <td class="text-right"><?= rupiahZakat($saldo_tahun_lalu) ?></td>
                </tr>
                <?php foreach ($nama_bulan as $nomor => $nama): ?>
                    <tr>
                        <td><?= $nomor ?></td>
                        <td><?= $nama ?></td>
                        <td class="text-right">
                            <?= rupiahZakat($data_bulanan[$nomor] ?? 0) ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr class="font-weight-bold">
                    <td colspan="2">TOTAL PEMASUKAN TAHUN <?= $tahun ?></td>
                    <td class="text-right"><?= rupiahZakat($total_pemasukan) ?></td>
                </tr>
                <tr class="font-weight-bold table-success">
                    <td colspan="2">SALDO TAHUN LALU + PEMASUKAN</td>
                    <td class="text-right"><?= rupiahZakat($total_tersedia) ?></td>
                </tr>
            </tfoot>
        </table>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header bg-danger text-white d-flex justify-content-between align-items-center">
        <span><i class="fas fa-hand-holding-heart"></i> PENGELUARAN / PENYALURAN ZAKAT</span>
        <a href="zakat_add.php" class="btn btn-light btn-sm">
            <i class="fas fa-plus"></i> Tambah Penyaluran
        </a>
    </div>
    <div class="card-body table-responsive">
        <table class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th width="50">No</th>
                    <th>Tanggal</th>
                    <th>Keterangan</th>
                    <th class="text-right">Jumlah</th>
                    <th width="110">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$pengeluaran): ?>
                    <tr><td colspan="5" class="text-center">Belum ada penyaluran zakat pada tahun ini.</td></tr>
                <?php else: foreach ($pengeluaran as $i => $row): ?>
                    <tr>
                        <td><?= $i + 1 ?></td>
                        <td><?= date('d-m-Y', strtotime($row['tanggal'])) ?></td>
                        <td><?= htmlspecialchars($row['keterangan']) ?></td>
                        <td class="text-right"><?= rupiahZakat($row['jumlah']) ?></td>
                        <td>
                            <a href="zakat_edit.php?id=<?= (int)$row['id'] ?>" class="btn btn-warning btn-sm" title="Edit">
                                <i class="fas fa-edit"></i>
                            </a>
                            <form method="POST" action="zakat_delete.php" class="d-inline"
                                  onsubmit="return confirm('Yakin ingin menghapus penyaluran zakat ini?')">
                                <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                <button type="submit" class="btn btn-danger btn-sm" title="Hapus">
                                    <i class="fas fa-trash"></i>
                                </button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
            <tfoot>
                <tr class="font-weight-bold">
                    <td colspan="3">TOTAL PENYALURAN</td>
                    <td class="text-right"><?= rupiahZakat($total_keluar) ?></td>
                    <td></td>
                </tr>
            </tfoot>
        </table>
    </div>
</div>

<?php include '../../includes/footer.php'; ?>
