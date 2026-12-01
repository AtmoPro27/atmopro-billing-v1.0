#!/bin/bash
# Script untuk sinkronisasi semua pelanggan bertahap

echo "Mulai sinkronisasi semua pelanggan..."

# Proses 50 per batch
for i in {1..10}; do
    echo "Batch $i..."
    php "$(dirname "$0")/sync_to_mikrotik.php"
    sleep 2
done

echo "Selesai semua batch!"
