#!/usr/bin/env bash
# Запуск из checkout: bash tests/integration/uninstall_reinstall.sh /path/to/moodle [/path/to/import.zip]
# LIFECYCLE_PHP задаёт путь PHP CLI, LIFECYCLE_PGBIN — каталог программ PostgreSQL.
# Тест создаёт свой кластер и копию Core, сохраняет логи в напечатанном временном каталоге.
set -euo pipefail
umask 077

usage='Usage: uninstall_reinstall.sh MOODLE_CORE [IMPORT_ZIP]'
if [[ $# -lt 1 || $# -gt 2 ]]; then
    echo "$usage" >&2
    exit 2
fi
core=$(realpath "$1")
[[ -f "$core/admin/cli/install_database.php" && -f "$core/public/lib/setup.php" ]]
fixture=${2:+$(realpath "$2")}
plugin=$(cd -- "$(dirname -- "$0")/../.." && pwd -P)
php=("${LIFECYCLE_PHP:-php}" -d upload_max_filesize=256M -d post_max_size=272M)
if ! "${php[@]}" -r 'exit(extension_loaded("pgsql") ? 0 : 1);'; then
    php+=(-d extension=pgsql)
fi
"${php[@]}" -r 'exit(PHP_VERSION_ID >= 80400 && extension_loaded("pgsql") ? 0 : 1);'
pgbin=${LIFECYCLE_PGBIN:-$(pg_config --bindir)}
run=$(mktemp -d "${TMPDIR:-/tmp}/smoothlingua-lifecycle.XXXXXXXX")
printf 'Lifecycle artefacts: %s\n' "$run"
cd "$run"
mkdir core data phpunitdata socket backups
# Новый config.php всегда указывает на приватный Unix-сокет, пустую БД и новый dataroot.
tar -C "$core" --exclude='./.git' --exclude='./config.php' --exclude='./public/mod/smoothlingua' -cf - . | tar -C core -xf -
mkdir core/public/mod/smoothlingua
tar -C "$plugin" --exclude='./.git' --exclude='./releases' -cf - . | tar -C core/public/mod/smoothlingua -xf -
cp "$plugin/tests/integration/lifecycle.php" .

"$pgbin/initdb" --no-locale --encoding=UTF8 --auth=trust -D pg > initdb.log
"$pgbin/pg_ctl" -D pg -l "$run/postgres.log" \
    -o "-k '$run/socket' -p 55471 -c listen_addresses='' -c unix_socket_permissions=0700" -w start
trap '"$pgbin/pg_ctl" -D "$run/pg" -m fast -w stop' EXIT
"$pgbin/createdb" -h "$run/socket" -p 55471 lifecycle
cat > core/config.php <<'PHP'
<?php
unset($CFG);
global $CFG;
$CFG = new stdClass();
$CFG->dbtype = 'pgsql';
$CFG->dblibrary = 'native';
$CFG->dbhost = 'localhost';
$CFG->dbname = 'lifecycle';
$CFG->dbuser = get_current_user();
$CFG->dbpass = '';
$CFG->prefix = 'lc_';
$CFG->dboptions = ['dbsocket' => dirname(__DIR__) . '/socket', 'dbport' => 55471];
$CFG->wwwroot = 'http://localhost:58970';
$CFG->dataroot = dirname(__DIR__) . '/data';
$CFG->phpunit_dataroot = dirname(__DIR__) . '/phpunitdata';
$CFG->phpunit_prefix = 'lct_';
$CFG->admin = 'admin';
$CFG->directorypermissions = 0700;
$CFG->noemailever = true;
$CFG->disableupdateautodeploy = true;
$CFG->disableupdatenotifications = true;
$CFG->debug = E_ALL;
$CFG->debugdisplay = true;
require_once(__DIR__ . '/lib/setup.php');
PHP

"${php[@]}" -d auto_prepend_file="$run/lifecycle.php" core/admin/cli/install_database.php --agree-license --lang=en \
    --adminpass="$(openssl rand -hex 18)" --adminemail=admin@example.invalid --fullname=Lifecycle --shortname=Lifecycle \
    > install.log 2>&1
"${php[@]}" lifecycle.php seed "$fixture" > seed.log 2>&1
"${php[@]}" core/admin/cli/backup.php --courseid="$(<course.txt)" --destination="$run/backups" > backup.log 2>&1
"${php[@]}" lifecycle.php before > before.log 2>&1
"${php[@]}" -d auto_prepend_file="$run/lifecycle.php" core/admin/cli/uninstall_plugins.php --plugins=mod_smoothlingua --run \
    > uninstall.log 2>&1
"${php[@]}" lifecycle.php uninstalled > uninstalled.log 2>&1
"${php[@]}" -d auto_prepend_file="$run/lifecycle.php" core/admin/cli/upgrade.php --non-interactive > upgrade.log 2>&1
"${php[@]}" lifecycle.php reinstalled > reinstalled.log 2>&1
"${php[@]}" lifecycle.php smoke "$fixture" > smoke.log 2>&1
"${php[@]}" lifecycle.php verify
