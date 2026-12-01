<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header("Location: /index.php");
    exit();
}

require_once '../../includes/genieacs_functions.php';

// Ambil 5 device untuk test
$devices = getGenieACSDevices(5);

echo "<h2>Test Get Devices</h2>";
echo "Total devices: " . count($devices) . "<br><br>";

foreach ($devices as $device) {
    echo "<div style='border:1px solid #ccc; padding:10px; margin:10px 0;'>";
    echo "<strong>ID:</strong> " . ($device['id'] ?? '-') . "<br>";
    echo "<strong>SSID:</strong> " . ($device['ssid'] ?? '-') . "<br>";
    echo "<strong>Active Clients:</strong> " . ($device['active_clients'] ?? '0') . "<br>";
    echo "<strong>Status:</strong> " . ($device['status'] ?? '-') . "<br>";
    echo "<strong>IP PPPoE:</strong> " . ($device['ip_pppoe'] ?? '-') . "<br>";
    echo "<strong>Last Comm:</strong> " . ($device['last_comm'] ?? '-') . "<br>";
    echo "</div>";
}

// Tampilkan parameter lengkap device pertama
if (!empty($devices)) {
    echo "<h3>Parameter lengkap device pertama:</h3>";
    echo "<pre>";
    print_r($devices[0]['parameters'] ?? []);
    echo "</pre>";
}
?>
