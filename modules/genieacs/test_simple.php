<?php
require_once '../../includes/genieacs_functions.php';

$devices = getGenieACSDevices(5);
echo "Total devices: " . count($devices) . "\n";

if (!empty($devices)) {
    foreach ($devices as $d) {
        echo "ID: " . ($d['id'] ?? '-') . " - SSID: " . ($d['ssid'] ?? '-') . "\n";
    }
} else {
    echo "TIDAK ADA DATA!\n";
}
?>
