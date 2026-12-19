#!/usr/bin/env bash
# Запуск: bash tests/integration/uninstall_reinstall.sh MOODLE_CORE RELEASE_ZIP IMPORT_ZIP
# LIFECYCLE_PHP задаёт PHP CLI, LIFECYCLE_PGBIN — каталог программ PostgreSQL.
# Запуск создаёт приватный кластер, копию Core и сохраняет отчёты в напечатанном каталоге.
set -euo pipefail
umask 077

if [[ $# -ne 3 ]]; then
    echo 'Usage: uninstall_reinstall.sh MOODLE_CORE RELEASE_ZIP IMPORT_ZIP' >&2
    exit 2
fi
core=$(realpath "$1")
release=$(realpath "$2")
fixture=$(realpath "$3")
[[ -f "$core/admin/cli/install_database.php" && -f "$core/public/lib/setup.php" ]]
[[ -f "$release" && -f "$fixture" ]]
plugin=$(cd -- "$(dirname -- "$0")/../.." && pwd -P)
php=("${LIFECYCLE_PHP:-php}" -d upload_max_filesize=256M -d post_max_size=272M)
if ! "${php[@]}" -r 'exit(extension_loaded("pgsql") ? 0 : 1);'; then
    php+=(-d extension=pgsql)
fi
"${php[@]}" -r 'exit(PHP_VERSION_ID >= 80400 && PHP_VERSION_ID < 80500 && extension_loaded("pgsql") ? 0 : 1);'
pgbin=${LIFECYCLE_PGBIN:-$(pg_config --bindir)}
run=$(mktemp -d "${TMPDIR:-/tmp}/smoothlingua-lifecycle.XXXXXXXX")
printf 'Lifecycle artefacts: %s\n' "$run"
cd "$run"
mkdir core data phpunitdata socket backups

phase() {
    local name=$1 status=0
    shift
    "$@" > "$name.log" 2>&1 || status=$?
    printf '%s %d\n' "$name" "$status" | tee -a exit-codes.log
    if (( status != 0 )); then
        tail -n 40 "$name.log" >&2
    fi
    return "$status"
}

unpack() {
    mkdir extracted &&
        unzip -q "$release" -d extracted &&
        [[ -f extracted/smoothlingua/version.php && -f extracted/smoothlingua/db/install.xml ]] &&
        [[ -z $(find extracted -type l -print -quit) ]] &&
        mv -T extracted/smoothlingua core/public/mod/smoothlingua &&
        rmdir extracted
}

# Оба этапа используют одну зафиксированную копию кандидата.
originalrelease=$release
release="$run/candidate.zip"
cp -- "$originalrelease" "$release"
cmp -- "$originalrelease" "$release"
sha256sum "$originalrelease" > release-source.sha256
sha256sum "$release" "$fixture" > sha256.log
"${php[@]}" --version > php-version.log
"$pgbin/postgres" --version > postgres-version.log
sha256sum "$core/public/version.php" > moodle-version.sha256
git -C "$core" rev-parse HEAD > moodle-revision.log 2>/dev/null || true
git -C "$plugin" rev-parse HEAD > suite-revision.log 2>/dev/null || true
sha256sum "$plugin/tests/integration/"{lifecycle.php,uninstall_reinstall.sh} > suite.sha256
unzip -Z1 "$release" > release-paths.log
awk '
    !/^smoothlingua\// || /(^|\/)\.\.(\/|$)|\\|^smoothlingua\/(tests|releases|\.git)(\/|$)/ { invalid = 1 }
    seen[$0]++ { invalid = 1 }
    END { exit (invalid || NR == 0) }
' release-paths.log
phase zip-integrity unzip -t "$release"
phase fixture-integrity unzip -t "$fixture"
# Новый config.php всегда указывает на приватный Unix-сокет, пустую БД и новый dataroot.
tar -C "$core" --exclude='./.git' --exclude='./config.php' --exclude='./public/mod/smoothlingua' -cf - . | tar -C core -xf -
phase extract unpack
cp "$plugin/tests/integration/lifecycle.php" .
cp "$plugin/tests/fixtures/assets/material.png" .
cp "$plugin/tests/fixtures/behat/statistics/tone.webm.b64" .

phase initdb "$pgbin/initdb" --no-locale --encoding=UTF8 --auth=trust -D pg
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

phase install "${php[@]}" -d auto_prepend_file="$run/lifecycle.php" core/admin/cli/install_database.php \
    --agree-license --lang=en --adminpass="$(openssl rand -hex 18)" --adminemail=admin@example.invalid \
    --fullname=Lifecycle --shortname=Lifecycle
phase installed "${php[@]}" lifecycle.php installed
phase seed "${php[@]}" lifecycle.php seed "$fixture"
phase backup "${php[@]}" core/admin/cli/backup.php --courseid="$(<course.txt)" --destination="$run/backups"
phase delete "${php[@]}" lifecycle.php delete
phase before "${php[@]}" lifecycle.php before
phase uninstall "${php[@]}" -d auto_prepend_file="$run/lifecycle.php" core/admin/cli/uninstall_plugins.php \
    --plugins=mod_smoothlingua --run
mv core/public/mod/smoothlingua removed-code
phase purge-caches "${php[@]}" core/admin/cli/purge_caches.php
phase uninstalled-purged "${php[@]}" lifecycle.php uninstalled-purged
# Очистка хранилищ и повторное обнаружение определений MUC — отдельные операции Moodle.
phase cache-definitions-rescan "${php[@]}" lifecycle.php cache-definitions-rescan
phase uninstalled "${php[@]}" lifecycle.php uninstalled
# Core invalidates its version hash on uninstall. Complete the native upgrade check with the plugin files absent.
phase maintenance-after-uninstall "${php[@]}" core/admin/cli/upgrade.php --non-interactive
phase cron "${php[@]}" core/admin/cli/cron.php
phase after-cron "${php[@]}" lifecycle.php after-cron
sha256sum --check sha256.log >> release-hash-check.log
phase extract-again unpack
phase reinstall "${php[@]}" -d auto_prepend_file="$run/lifecycle.php" core/admin/cli/upgrade.php --non-interactive
phase reinstalled "${php[@]}" lifecycle.php reinstalled
phase smoke "${php[@]}" lifecycle.php smoke "$fixture"
phase smoke-notices "${php[@]}" core/admin/cli/scheduled_task.php --execute='\mod_smoothlingua\task\dispatch_import_notices'
phase smoke-delivery "${php[@]}" lifecycle.php smoke-delivery
phase verify "${php[@]}" lifecycle.php verify
cat verify.log
