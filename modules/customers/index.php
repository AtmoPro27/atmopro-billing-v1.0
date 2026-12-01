<?php
require_once __DIR__ . '/../../includes/auth_check.php';

include '../../includes/header.php';

$user_role = $_SESSION['user_role'] ?? 'guest';
$is_admin = ($user_role == 'super_admin' || $user_role == 'admin');

// Filter status dari URL
$status_filter = isset($_GET['status']) ? $_GET['status'] : '';
$page_title = "Data Pelanggan";
if ($status_filter == 'inactive') {
    $page_title = "Data Pelanggan Isolir";
} elseif ($status_filter == 'active') {
    $page_title = "Data Pelanggan Aktif";
} elseif ($status_filter == 'blocked') {
    $page_title = "Data Pelanggan Blokir";
}

// Notifikasi dari berbagai sumber
$success_msg = '';
$error_msg = '';

if (isset($_GET['success'])) {
    if ($_GET['success'] == 1) $success_msg = 'Data berhasil ditambahkan!';
    elseif ($_GET['success'] == 2) $success_msg = 'Data berhasil diupdate!';
    elseif ($_GET['success'] == 'delete') $success_msg = 'Data berhasil dihapus!';
}

// Notifikasi dari aktivasi
if (isset($_GET['activation_success'])) {
    if (isset($_GET['msg']) && !empty($_GET['msg'])) {
        $success_msg = urldecode($_GET['msg']);
    } else {
        $success_msg = 'Pelanggan berhasil diaktifkan!';
    }
}
if (isset($_GET['activation_error'])) {
    $error_msg = 'Gagal aktivasi: ' . htmlspecialchars($_GET['activation_error']);
}

// Notifikasi dari session
if (isset($_SESSION['activation_message'])) {
    $success_msg = $_SESSION['activation_message'];
    unset($_SESSION['activation_message']);
}
?>

<link href="https://cdn.datatables.net/1.11.5/css/jquery.dataTables.min.css" rel="stylesheet">

<div class="card">
    <div class="card-header">
        <a href="sync_to_mikrotik.php" class="btn btn-info btn-sm float-end ms-2" ><i class="fas fa-sync-alt"></i> Sinkronisasi ke MikroTik</a>
        <i class="fas fa-users"></i> <?= $page_title ?>
        <div class="float-end">
            <?php if ($is_admin): ?>
                <select class="form-select form-select-sm d-inline-block"
                        style="width:auto; min-width:155px; border-color:#dc3545; color:#dc3545; font-weight:600;"
                        onchange="if(this.value){window.open(this.value, '_blank'); this.selectedIndex=0;}">
                    <option value="">Export PDF</option>
                    <option value="export_csv.php">Semua Pelanggan</option>
                    <option value="export_csv.php?status=active">Aktif</option>
                    <option value="export_csv.php?status=inactive">Isolir</option>
                    <option value="export_csv.php?status=blocked">Blokir</option>
                </select>
                <a href="import_excel.php" class="btn btn-info btn-sm me-1"><i class="fas fa-file-import"></i> Import CSV</a>
                <a href="add.php" class="btn btn-primary btn-sm"><i class="fas fa-plus"></i> Tambah</a>
            <?php else: ?>
                <select class="form-select form-select-sm d-inline-block"
                        style="width:auto; min-width:155px; border-color:#dc3545; color:#dc3545; font-weight:600;"
                        onchange="if(this.value){window.open(this.value, '_blank'); this.selectedIndex=0;}">
                    <option value="">Export PDF</option>
                    <option value="export_csv.php">Semua Pelanggan</option>
                    <option value="export_csv.php?status=active">Aktif</option>
                    <option value="export_csv.php?status=inactive">Isolir</option>
                    <option value="export_csv.php?status=blocked">Blokir</option>
                </select>
            <?php endif; ?>
        </div>
    </div>
    <div class="card-body">
        <?php if ($success_msg): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <i class="fas fa-check-circle"></i> <?= nl2br(htmlspecialchars($success_msg)) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>
        
        <?php if ($error_msg): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="fas fa-exclamation-circle"></i> <?= $error_msg ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>
        
        <!-- Tombol filter -->
        <div class="mb-3 d-flex flex-wrap gap-2 align-items-center">
            <?php
            $qs_filter = $search !== '' ? '&search=' . urlencode($search) : '';
            ?>
            <a href="index.php?<?= $qs_filter ? ltrim($qs_filter, '&') : '' ?>" class="btn btn-sm btn-secondary">Semua</a>
            <a href="index.php?status=active<?= $qs_filter ?>" class="btn btn-sm btn-success">Aktif</a>
            <a href="index.php?status=inactive<?= $qs_filter ?>" class="btn btn-sm btn-danger">Isolir</a>
            <a href="index.php?status=blocked<?= $qs_filter ?>" class="btn btn-sm btn-dark">Blokir</a>

        </div>
        
        <div class="table-responsive">
            <style>
    .rx-power-badge {
        font-size: 14px;
        padding: 6px 12px;
        font-weight: bold;
        display: inline-block;
    }
    </style>
    <table id="customersTable" class="table table-bordered table-striped">
                <thead>
                    <tr>
                        <th>ID Pelanggan</th>
                        <th>Nama</th>
                        <th>Alamat</th>
                        <th>Paket</th>
                        <th>Jatuh Tempo</th>
                        <th>RX Power</th>
                        <th>Status</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    try {
                        require_once __DIR__ . "/../../config/database.php";
                        require_once __DIR__ . "/../../includes/genieacs_functions.php";
                        $pdo = Database::getInstance()->getConnection();
                        
                        // Bangun kondisi WHERE
                        $where = " WHERE (p.tipe_pelanggan = 'reguler' OR p.tipe_pelanggan IS NULL)";
                        if ($status_filter == 'inactive') {
                            $where .= " AND p.status = 'inactive'";
                        } elseif ($status_filter == 'active') {
                            $where .= " AND p.status = 'active'";
                        } elseif ($status_filter == 'blocked') {
                            $where .= " AND p.status = 'blocked'";
                        }

                        // Ambil data
                        $sql = "SELECT p.id_pelanggan, p.nama_lengkap, p.alamat, p.no_telepon, p.jatuh_tempo, p.status, p.status_aktif, p.is_online, pk.nama_paket, pk.harga,
                                    inv.id AS invoice_id, inv.no_invoice, inv.status AS invoice_status, inv.jumlah AS invoice_jumlah
                                FROM pelanggan p
                                LEFT JOIN paket_internet pk ON p.paket_id = pk.id
                                LEFT JOIN invoice inv ON inv.pelanggan_id = p.id AND inv.status = 'pending'" . $where . "
                                ORDER BY p.id_pelanggan ASC";
                        $stmt = $pdo->query($sql);
                        
                        $today = new DateTime();
                        $today->setTime(0, 0, 0);
                        
                        // Ambil RX Power dari GenieACS (batch)
                        $rx_map = [];
                        if (function_exists('getGenieACSDevices')) {
                            $genieacs_devices = getGenieACSDevices(2000);
                            foreach ($genieacs_devices as $gd) {
                                $rx_map[$gd['id']] = $gd['rx'] ?? '-';
                            }
                        }
                        
                        while ($row = $stmt->fetch()) {
                            $is_online = ($row['is_online'] == 1);
                            $online_badge = $is_online ? '<span class="badge bg-success ms-1">ONLINE</span>' : '<span class="badge bg-secondary ms-1">OFFLINE</span>';
                            
                            if ($row['status'] == 'active') {
                                $status_text = 'AKTIF';
                                $status_class = 'bg-success';
                            } elseif ($row['status'] == 'inactive') {
                                $status_text = 'ISOLIR';
                                $status_class = 'bg-danger';
                            } else {
                                $status_text = 'BLOKIR';
                                $status_class = 'bg-secondary';
                            }
                            $status_badge = '<span class="badge ' . $status_class . '">' . $status_text . '</span> ' . $online_badge;
                            
                            $paket_info = $row['nama_paket'] ? $row['nama_paket'] . '<br><small>Rp ' . number_format($row['harga'], 0, ',', '.') . '</small>' : '<span class="text-muted">-</span>';
                            
                            $jatuh_tempo_text = '-';
                            $jatuh_tempo_class = '';
                            if (!empty($row['jatuh_tempo']) && $row['jatuh_tempo'] != '0000-00-00 00:00:00') {
                                $dueDate = new DateTime($row['jatuh_tempo']);
                                $dueDate->setTime(0, 0, 0);
                                $jatuh_tempo_text = $dueDate->format('d-m-Y');
                                if ($dueDate < $today) $jatuh_tempo_class = 'class="text-danger fw-bold"';
                                elseif ($dueDate->format('Y-m-d') == $today->format('Y-m-d')) $jatuh_tempo_class = 'class="text-warning fw-bold"';
                            }
                            
                            echo '<tr>';
                            echo '<td>' . htmlspecialchars($row['id_pelanggan']) . '</td>';
                            echo '<td>' . htmlspecialchars($row['nama_lengkap']) . '</td>';
                            echo '<td>' . nl2br(htmlspecialchars($row['alamat'])) . '</td>';
                            echo '<td>' . $paket_info . '</td>';
                            echo '<td ' . $jatuh_tempo_class . '>' . $jatuh_tempo_text . '</td>';
                            
                            // RX Power
                            $rx_power = $rx_map[$row['id_pelanggan']] ?? '-';
                            $rx_class = 'secondary';
                            $rx_val = floatval(preg_replace('/[^0-9.-]/', '', $rx_power));
                            if (is_numeric($rx_val)) {
                                if ($rx_val >= -18) $rx_class = 'primary';
                                elseif ($rx_val >= -24) $rx_class = 'success';
                                else $rx_class = 'danger';
                            }
                            echo '<td><span class="badge bg-' . $rx_class . ' rx-power-badge">' . htmlspecialchars($rx_power) . '</span></td>';
                            
                            // Badge status tagihan — sederhana
                            if (!empty($row['invoice_id'])) {
                                $tagihan_badge = '<span class="badge bg-warning text-dark ms-1">⏳ PENDING</span>';
                            } else {
                                $tagihan_badge = '<span class="badge bg-success ms-1">✅ LUNAS</span>';
                            }

                            echo '<td>' . $status_badge . '<br>' . $tagihan_badge . '</td>';
                            
                            echo '<td class="text-center">';
                            echo '<a href="detail.php?id=' . $row['id_pelanggan'] . '" class="btn btn-sm btn-info">Detail</a> ';

                            // Tombol Bayar — kalau ada invoice pending
                            if (!empty($row['invoice_id'])) {
                                echo '<a href="../invoices/pay.php?id=' . $row['invoice_id'] . '" class="btn btn-sm btn-success" >💰 Bayar</a> ';
                            }
                            
                            // Tombol Aktivasi untuk pelanggan yang masih on_progress
                            if ($row['status_aktif'] == 'on_progress') {
                                echo '<a href="activate_fix.php?id=' . $row['id_pelanggan'] . '" class="btn btn-sm btn-warning">Aktivasi</a> ';
                            }
                            
                            if ($is_admin) {
                                echo '<a href="edit.php?id=' . $row['id_pelanggan'] . '" class="btn btn-sm btn-primary">Edit</a> ';
                                echo '<a href="delete.php?id=' . $row['id_pelanggan'] . '" class="btn btn-sm btn-danger" onclick="return confirm(\'Yakin?\')">Hapus</a>';
                            }
                            echo '</td>';
                            echo '</tr>';
                        }
                    } catch(PDOException $e) {
                        echo '<tr><td colspan="8">Error: ' . $e->getMessage() . '</td></tr>';
                    }
                    ?>
                </tbody>
            </table>
        </div>

        

    </div>
</div>

<style>
/* Pagination DataTables — tampilan seragam */
.dataTables_wrapper .dataTables_paginate { margin-top: 10px; }
.dataTables_wrapper .dataTables_paginate .paginate_button {
    padding: 5px 10px !important;
    margin: 0 2px !important;
    border-radius: 4px !important;
    border: 1px solid #ddd !important;
    background: white !important;
    color: #0d5c1e !important;
    font-size: 13px !important;
}
.dataTables_wrapper .dataTables_paginate .paginate_button.current {
    background: #0d5c1e !important;
    color: white !important;
    border-color: #0d5c1e !important;
}
.dataTables_wrapper .dataTables_paginate .paginate_button:hover {
    background: #0d5c1e !important;
    color: white !important;
}
.dataTables_wrapper .dataTables_paginate .paginate_button.disabled {
    background: #f5f5f5 !important;
    color: #999 !important;
}
.dataTables_wrapper .dataTables_info { font-size: 13px; color: #666; }
</style>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.datatables.net/1.11.5/js/jquery.dataTables.min.js"></script>
<script>
$(document).ready(function() {
    $('#customersTable').DataTable({
        "paging": true,
        "pageLength": 10,
        "lengthMenu": [[10, 25, 50, -1], [10, 25, 50, "Semua"]],
        "info": true,
        "searching": true,
        "ordering": true,
        "language": {
            "url": "//cdn.datatables.net/plug-ins/1.11.5/i18n/id.json"
        },
        "order": []
    });

});
</script>

<?php include '../../includes/footer.php'; ?>
