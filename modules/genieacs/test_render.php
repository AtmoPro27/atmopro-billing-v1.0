<?php
require_once '../../includes/genieacs_functions.php';
$devices = getGenieACSDevices(5);
?>
<!DOCTYPE html>
<html>
<head><title>Test Render</title></head>
<body>
<h2>Test Data</h2>
<pre><?php print_r($devices); ?></pre>
<script>
const devices = <?= json_encode($devices) ?>;
console.log('Devices:', devices);
document.write('<h3>Total: ' + devices.length + '</h3>');
</script>
</body>
</html>
