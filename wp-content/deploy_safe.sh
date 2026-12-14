#!/usr/bin/env bash
set -euo pipefail

# ====== НАСТРОЙКИ ======
WP=/var/www/virtuals/kreul.com.ua
REPO=~/deploy/paint-shop
PLUG="$WP/wp-content/plugins"
THEMES="$WP/wp-content/themes"
THEMES_PLUG="$THEMES/plugins"
PLUGIN_MANIFEST="$REPO/wp-content/deploy_plugins.list"
LOG=~/deploy.log
BACKUP_DIR=/mnt/backup/backups_kreul

mkdir -p "$BACKUP_DIR"

# Ротация лога (если > 1 МБ — сдвигаем)
if [ -f "$LOG" ] && [ "$(wc -c <"$LOG")" -gt 1048576 ]; then
  mv -f "$LOG" "$LOG.$(date +%Y%m%d-%H%M%S)"
fi

# Логируем всё на экран и в файл
exec > >(tee -a "$LOG") 2>&1
echo "==== $(date +'%F %T') deploy_safe.sh start ===="
[ "${DRY_RUN:-0}" = "1" ] && echo "▶ DRY RUN: никакие файлы на сервере изменены не будут"

command -v git >/dev/null || { echo "❌ git не найден"; exit 1; }

# Базовый rsync: без прав/владельцев/времён (для учётки без sudo)
RSYNC_BASE=( -rtiv --delete --exclude .DS_Store --no-perms --no-owner --no-group --omit-dir-times --no-times --checksum )
if [ "${DRY_RUN:-0}" = "1" ]; then
  echo ">> DRY_RUN=1: rsync будет с -n (без изменений)"
  RSYNC=( "${RSYNC_BASE[@]}" -n )
else
  RSYNC=( "${RSYNC_BASE[@]}" )
fi

# Проверки наличия инструментов до первого использования
command -v /opt/remi/php83/root/bin/php >/dev/null || { echo "❌ PHP не найден"; exit 1; }
[ -f /bin/wp-cli.phar ] || { echo "❌ wp-cli.phar не найден в /bin"; exit 1; }

echo "== Git pull =="
if [ ! -d "$REPO/.git" ]; then
  echo "❌ Репозиторий не найден: $REPO"
  exit 1
fi

cd "$REPO"
REMOTE_URL=$(git config --get remote.origin.url || echo "<unknown>")
BEFORE=$(git rev-parse --short HEAD || echo "<none>")
git pull --ff-only
AFTER=$(git rev-parse --short HEAD || echo "<none>")

echo "Repo: $REMOTE_URL"
echo "From $BEFORE -> $AFTER"
if [ "$BEFORE" = "$AFTER" ]; then
  echo "✓ В репозитории нет новых коммитов."
else
  echo "== Новые коммиты =="
  git log --oneline "${BEFORE}..${AFTER}" || true
fi


# Use the versioned manifest, not an unrelated composer.json at repository root.
COMPOSER_DIR="$REPO/wp-content"
PHP_BIN=/opt/remi/php83/root/bin/php
COMPOSER_PHAR="$HOME/composer.phar"
if [ ! -f "$COMPOSER_DIR/composer.lock" ] || [ ! -f "$COMPOSER_DIR/composer.json" ]; then
  echo "❌ Не найден wp-content/composer.lock или wp-content/composer.json"
  exit 1
fi
echo "== Composer install (wp-content) =="
# ~/bin/composer is a shell launcher. PHP prints its contents and exits 0,
# which could silently reuse a stale vendor directory from an earlier release.
if [ ! -f "$COMPOSER_PHAR" ] || [ ! -r "$COMPOSER_PHAR" ]; then
  echo '❌ Не найден или недоступен для чтения ~/composer.phar' >&2
  exit 1
fi
# The Remi ZIP package can install its ini outside this CLI's scan directory.
# Load the installed module only for these processes, never change the host.
COMPOSER_PHP=("$PHP_BIN")
if ! "$PHP_BIN" -r 'exit(extension_loaded("zip") ? 0 : 1);'; then
  COMPOSER_PHP+=(-d extension=zip.so)
fi
if ! "${COMPOSER_PHP[@]}" -r 'exit(extension_loaded("zip") && class_exists("ZipArchive", false) ? 0 : 1);'; then
  echo '❌ Не удалось загрузить ext-zip и ZipArchive для PHP 8.3. Проверьте модуль ZIP на сервере.' >&2
  exit 1
fi
if ! composer_version=$("${COMPOSER_PHP[@]}" "$COMPOSER_PHAR" --no-plugins --no-scripts --no-ansi --version) ||
   ! grep -Eq '^Composer version [0-9]+\.' <<< "$composer_version"; then
  echo '❌ Не удалось подтвердить запуск Composer через PHP 8.3 и ~/composer.phar' >&2
  exit 1
fi
"${COMPOSER_PHP[@]}" "$COMPOSER_PHAR" -d "$COMPOSER_DIR" install --no-dev --no-interaction --no-plugins --no-scripts -o
if [ ! -r "$COMPOSER_DIR/vendor/autoload.php" ]; then
  echo '❌ Composer не создал wp-content/vendor/autoload.php' >&2
  exit 1
fi
"${COMPOSER_PHP[@]}" -r '
require $argv[1];
foreach (["Dompdf\\Dompdf", "PhpOffice\\PhpSpreadsheet\\Spreadsheet"] as $class) {
    if (!class_exists($class)) {
        fwrite(STDERR, "❌ В vendor отсутствует класс $class\n");
        exit(1);
    }
}' "$COMPOSER_DIR/vendor/autoload.php"
mkdir -p "$WP/wp-content/vendor"
rsync "${RSYNC[@]}" "$COMPOSER_DIR/vendor/" "$WP/wp-content/vendor/"

# копируем свои переводы Loco
if [ -d "$REPO/wp-content/languages/loco" ]; then
  mkdir -p "$WP/wp-content/languages/loco"
  # не тащим резервные файлы вида *.po~
  rsync "${RSYNC[@]}" \
    --exclude '*~' \
    "$REPO/wp-content/languages/loco/" \
    "$WP/wp-content/languages/loco/"
fi

# == Ops-скрипты из репозитория -> в $HOME ==
# Скрипты лежат в репозитории в wp-content; на сервере должны жить в $HOME и быть исполняемыми.
# ВАЖНО: сюда НЕ включаем сам deploy_safe.sh, чтобы не перезаписывать работающий скрипт.
OPS_SRC_DIR="$REPO/wp-content"
OPS_TARGET_DIR="$HOME"
OPS_SCRIPTS=( deploy_db.sh export_and_push.sh )

for s in "${OPS_SCRIPTS[@]}"; do
  if [ -f "$OPS_SRC_DIR/$s" ]; then
    # копируем только если изменился (быстрее и безопаснее)
    rsync -rt --checksum "$OPS_SRC_DIR/$s" "$OPS_TARGET_DIR/$s"
    # делаем исполняемым
    chmod 755 "$OPS_TARGET_DIR/$s" || true
    echo "✓ Обновлён $OPS_TARGET_DIR/$s"
  else
    echo "ℹ Скрипт отсутствует в репо: $OPS_SRC_DIR/$s"
  fi
done

# Алиасы для быстрого запуска (идемпотентно)
ALIASES_FILE="$HOME/.bashrc"
grep -q 'alias dcode='     "$ALIASES_FILE" 2>/dev/null || echo 'alias dcode="~/deploy_safe.sh"' >> "$ALIASES_FILE"
grep -q 'alias ddb='       "$ALIASES_FILE" 2>/dev/null || echo 'alias ddb="~/deploy_db.sh site.sql.gz"' >> "$ALIASES_FILE"
grep -q 'alias dcode-dry=' "$ALIASES_FILE" 2>/dev/null || echo 'alias dcode-dry="DRY_RUN=1 ~/deploy_safe.sh"' >> "$ALIASES_FILE"
# при желании активировать сразу в текущей сессии — выполни вручную:
# source ~/.bashrc

grep -q 'umask 002' ~/.bashrc || echo 'umask 002' >> ~/.bashrc
grep -q '. ~/.bashrc' ~/.bash_profile || echo '. ~/.bashrc' >> ~/.bash_profile

echo "== Preflight =="
mkdir -p "$PLUG"

if [ ! -f "$PLUGIN_MANIFEST" ]; then
  echo "❌ Не найден manifest собственных плагинов: $PLUGIN_MANIFEST"
  exit 1
fi

CUSTOM_PLUGINS=()
ENSURE_ACTIVE_PLUGINS=()
while IFS='|' read -r plugin_slug activation_policy; do
  plugin_slug="${plugin_slug%%[[:space:]]*}"
  activation_policy="${activation_policy%%[[:space:]]*}"
  [ -z "$plugin_slug" ] && continue
  [[ "$plugin_slug" == \#* ]] && continue
  if [[ ! "$plugin_slug" =~ ^[a-z0-9][a-z0-9-]*$ ]]; then
    echo "❌ Некорректный slug в $PLUGIN_MANIFEST: $plugin_slug"
    exit 1
  fi
  if [ "$activation_policy" != "manual" ] && [ "$activation_policy" != "ensure-active" ]; then
    echo "❌ Некорректная политика активации для $plugin_slug: $activation_policy"
    exit 1
  fi
  if [ ! -d "$REPO/wp-content/plugins/$plugin_slug" ]; then
    echo "❌ В manifest указан отсутствующий каталог: wp-content/plugins/$plugin_slug"
    exit 1
  fi
  CUSTOM_PLUGINS+=( "$plugin_slug" )
  [ "$activation_policy" = "ensure-active" ] && ENSURE_ACTIVE_PLUGINS+=( "$plugin_slug" )
done < "$PLUGIN_MANIFEST"

if [ "${#CUSTOM_PLUGINS[@]}" -eq 0 ]; then
  echo "❌ Manifest собственных плагинов пуст: $PLUGIN_MANIFEST"
  exit 1
fi

# 0) Быстрые бэкапы (не блокируют работу)
TS=$(date +%Y%m%d-%H%M%S)

# Проверка, что можем писать в BACKUP_DIR
if ! ( : > "$BACKUP_DIR/.write_test" ) 2>/dev/null; then
  echo "⚠ $BACKUP_DIR недоступен для записи — переключаюсь на \$HOME"
  BACKUP_DIR="$HOME"
  mkdir -p "$BACKUP_DIR"
else
  rm -f "$BACKUP_DIR/.write_test" 2>/dev/null || true
fi

# Бэкап плагинов
tar -C "$WP/wp-content" -czf "$BACKUP_DIR/backup-plugins-$TS.tgz" plugins 2>/dev/null || true

# Бэкап темы (вариант 1: только child-тему)
tar -C "$WP/wp-content/themes" -czf "$BACKUP_DIR/backup-theme-generatepress-child-$TS.tgz" generatepress-child 2>/dev/null || true

# (или вариант 2: весь каталог themes)
# tar -C "$WP/wp-content" -czf "$BACKUP_DIR/backup-themes-$TS.tgz" themes 2>/dev/null || true

echo "Backups: $BACKUP_DIR/backup-plugins-$TS.tgz, $BACKUP_DIR/backup-theme-generatepress-child-$TS.tgz"

# Функция ротации
rotate_keep_latest() {
  local pattern="$1"
  local keep="${2:-2}"   # по умолчанию оставляем 2
  # No backups of this kind yet is a normal state, including with pipefail.
  compgen -G "$pattern" >/dev/null || return 0
  ls -1t $pattern 2>/dev/null | tail -n +$((keep+1)) | xargs -r rm -f
}

# Ротация именно в каталоге BACKUP_DIR
(
  cd "$BACKUP_DIR" 2>/dev/null || exit 0
  rotate_keep_latest "backup-plugins-*.tgz" 2
  rotate_keep_latest "backup-theme-generatepress-child-*.tgz" 2

  # безопасный вывод списка (не роняет скрипт, если какого-то паттерна нет)
  ls -lh backup-plugins-*.tgz backup-theme-generatepress-child-*.tgz 2>/dev/null | sed 's/^/  /' || true
)

# 1) Если по ошибке существует themes/plugins — вернём в plugins
if [ -d "$THEMES_PLUG" ]; then
  echo "Found $THEMES_PLUG -> moving back to $PLUG"
  rsync -rtv "$THEMES_PLUG"/ "$PLUG"/
  rm -rf "$THEMES_PLUG"
fi

mkdir -p "$WP/wp-content/mu-plugins" \
         "$WP/wp-content/themes/generatepress-child"

for plugin_slug in "${CUSTOM_PLUGINS[@]}"; do
  mkdir -p "$PLUG/$plugin_slug"
done

# 2) Синхроним ТОЛЬКО наши каталоги
rsync "${RSYNC[@]}" wp-content/mu-plugins/                 "$WP/wp-content/mu-plugins/"
rsync "${RSYNC[@]}" wp-content/themes/generatepress-child/  "$WP/wp-content/themes/generatepress-child/"
for plugin_slug in "${CUSTOM_PLUGINS[@]}"; do
  echo "== Plugin: $plugin_slug =="
  rsync "${RSYNC[@]}" "$REPO/wp-content/plugins/$plugin_slug/" "$PLUG/$plugin_slug/"
done

# Сброс OPcache (если включён)
( /opt/remi/php83/root/bin/php -r 'if(function_exists("opcache_reset")){opcache_reset();echo "✓ OPcache reset\n";}else{echo "ℹ OPcache not available\n";}' ) || true

# Автоматически активируем только плагины с политикой ensure-active в manifest.
# Новые и финансовые интеграции должны оставаться manual до явного решения оператора.
if [ "${DRY_RUN:-0}" != "1" ]; then
  for plugin_slug in "${ENSURE_ACTIVE_PLUGINS[@]}"; do
    /opt/remi/php83/root/bin/php /bin/wp-cli.phar --path="$WP" plugin activate "$plugin_slug" || true
  done
fi

# 3) Права (мягко; ошибки игнорируем)
DEPLOY_PATHS=(
  "$WP/wp-content/mu-plugins"
  "$WP/wp-content/themes/generatepress-child"
)
for plugin_slug in "${CUSTOM_PLUGINS[@]}"; do
  DEPLOY_PATHS+=( "$PLUG/$plugin_slug" )
done

for p in "${DEPLOY_PATHS[@]}"
do
  find "$p" -type d -exec chmod 755 {} \; 2>/dev/null || true
  find "$p" -type f -exec chmod 644 {} \; 2>/dev/null || true
done

echo "== Статус собственных плагинов =="
ACTIVE_PLUGIN_LIST="$(/opt/remi/php83/root/bin/php /bin/wp-cli.phar --path="$WP" plugin list --status=active --field=name 2>/dev/null || true)"
while IFS='|' read -r plugin_slug activation_policy; do
  plugin_slug="${plugin_slug%%[[:space:]]*}"
  activation_policy="${activation_policy%%[[:space:]]*}"
  [ -z "$plugin_slug" ] && continue
  [[ "$plugin_slug" == \#* ]] && continue
  if grep -Fqx "$plugin_slug" <<< "$ACTIVE_PLUGIN_LIST"; then
    echo "✓ $plugin_slug: файлы обновлены, плагин активен"
  elif [ "$activation_policy" = "manual" ]; then
    echo "⚠ $plugin_slug: файлы обновлены, плагин НЕ активен (manual)"
    echo "  Для активации: wp --path=$WP plugin activate $plugin_slug"
  else
    echo "❌ $plugin_slug: политика ensure-active, но плагин не активен"
  fi
done < "$PLUGIN_MANIFEST"

# 4) Post-sync проверка записи в plugins
TEST_FILE="$PLUG/deploy-test.txt"
if /opt/remi/php83/root/bin/php /bin/wp-cli.phar --path="$WP" eval \
   "file_put_contents('$TEST_FILE','ok: '.date('c'));" >/dev/null 2>&1; then
  if [ -f "$TEST_FILE" ]; then
    echo "✓ WP-CLI смог записать файл в plugins/: $(ls -l "$TEST_FILE")"
    rm -f "$TEST_FILE"
  else
    echo "⚠ WP-CLI отработал, но файл не появился в $PLUG"
  fi
else
  echo "❌ Ошибка: WP-CLI не смог записать в $PLUG"
fi

# перед блоком "Очистка кэша", один раз создадим мост
MU_LOADER="$WP/wp-content/mu-plugins/00-composer-autoload.php"
if [ ! -f "$MU_LOADER" ]; then
  mkdir -p "$WP/wp-content/mu-plugins"
  cat > "$MU_LOADER" <<'PHP'
<?php
/**
 * Autoload Composer vendor placed in wp-content/vendor
 */
$autoload = WP_CONTENT_DIR . '/vendor/autoload.php';
if ( file_exists( $autoload ) ) {
    require_once $autoload;
}
PHP
  echo "✓ Создан MU-plugin для автозагрузчика: $MU_LOADER"
fi

rotate_keep_latest() {
  local pattern="$1"
  local keep="${2:-2}"   # по умолчанию оставлять 2
  compgen -G "$pattern" >/dev/null || return 0
  ls -1t $pattern 2>/dev/null | tail -n +$((keep+1)) | xargs -r rm -f
}

(
  cd "$HOME" || exit 0
  rotate_keep_latest "backup-db-*.sql.gz" 2
  rotate_keep_latest "backup-plugins-*.tgz" 2
  rotate_keep_latest "backup-themes-plugins-*.tgz" 2
)

# 5) Очистка кэша WP
/opt/remi/php83/root/bin/php /bin/wp-cli.phar --path="$WP" cache flush || true

# == Self-update deploy_safe.sh (обновится для следующего запуска) ==
SELF_SRC="$REPO/wp-content/deploy_safe.sh"
SELF_DST="$HOME/deploy_safe.sh"

if [ -f "$SELF_SRC" ]; then
  if ! cmp -s "$SELF_SRC" "$SELF_DST"; then
    cp -f "$SELF_SRC" "$SELF_DST.next"
    chmod 755 "$SELF_DST.next" || true
    mv -f "$SELF_DST.next" "$SELF_DST"
    echo "✓ Обновлён $SELF_DST (вступит в силу со следующего запуска)"
  else
    echo "✓ $SELF_DST уже актуален"
  fi
else
  echo "ℹ В репозитории нет $SELF_SRC — пропускаю self-update"
fi

echo "Done."
echo "==== $(date +'%F %T') deploy_safe.sh end ===="
