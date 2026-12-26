#!/usr/bin/env bash
set -euo pipefail

if ! command -v mysql >/dev/null 2>&1; then
  echo "mysql client not found" >&2
  exit 1
fi

PW="$(openssl rand -hex 16)"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

mysql -uroot <<SQL
CREATE DATABASE IF NOT EXISTS pasture_editor CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'pasture'@'127.0.0.1' IDENTIFIED BY '$PW';
ALTER USER 'pasture'@'127.0.0.1' IDENTIFIED BY '$PW';
GRANT ALL PRIVILEGES ON pasture_editor.* TO 'pasture'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL

mkdir -p "$ROOT/core"
cat > "$ROOT/core/config.local.php" <<PHP
<?php
return [
    'dsn' => 'mysql:host=127.0.0.1;dbname=pasture_editor;charset=utf8mb4',
    'user' => 'pasture',
    'password' => '$PW',
    'prefix' => 'farm_',
];
PHP

chown "$(id -un):$(id -gn)" "$ROOT/core/config.local.php" 2>/dev/null || true
chmod 600 "$ROOT/core/config.local.php"
echo "Created database pasture_editor and local config in $ROOT."
