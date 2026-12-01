#!/bin/bash
# Ambil IP router dari database via PHP config
ROUTERS=$(php -r '
require __DIR__ . "/../config/database.php";
$pdo = Database::getInstance()->getConnection();
$r = $pdo->query("SELECT ip_address FROM routers WHERE status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
echo implode("\n", $r);
')

for ip in $ROUTERS; do
    if ping -c 1 -W 1 $ip > /dev/null 2>&1; then
        echo "$ip is UP"
    else
        echo "$ip is DOWN"
    fi
done
