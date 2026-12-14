# Запуск с нуля, перенос и восстановление

Этот документ задаёт безопасную последовательность. Он ещё не является полностью
автоматизированной «одной кнопкой»: часть production topology, backup и внешних
договоров требует подтверждения. Такие места перечислены в
[KNOWN_GAPS.md](KNOWN_GAPS.md).

Проверено по WordPress и Java-репозиториям: 2026-08-29.

### WordPress deploy: отсутствие старых резервных копий

Проверено: 2026-09-10, production preview и `wp-content/deploy_safe.sh`.
Ротация должна успешно пропускать шаблон, по которому ещё нет архивов. Иначе
`set -euo pipefail` останавливает deploy после синхронизации, до очистки кэша,
из-за ненулевого результата `ls`. Обе функции ротации теперь сначала проверяют
совпадения через `compgen -G`; другие ошибки ротации не скрываются.
Перед первым запуском исправленного скрипта обновить `~/deploy_safe.sh` из
`~/deploy/paint-shop/wp-content/deploy_safe.sh` после fast-forward checkout.
`DRY_RUN=1` относится к rsync: подготовка, backup и ротация всё ещё выполняются.

<a id="folio-export-libraries"></a>

### PDF и Excel при деплое WordPress

Проверено 14.12.2026 по журналу запуска и локально на PHP 8.3 с Composer 2.8.6.
`~/bin/composer` на этом сервере запускает PHP из shell. Если передать эту
обёртку интерпретатору PHP, он выведет строку `exec` и вернёт код 0.
Следующий вызов упадёт при отсутствии `vendor/autoload.php`. При наличии
старого каталога `vendor` такая ошибка может остаться незамеченной.
Скрипт проверяет версию Composer через `/opt/remi/php83/root/bin/php` и
`~/composer.phar`, затем выполняет `install` по `wp-content/composer.lock`.

На сервере 14.12.2026 PHP 8.3 CLI не видел установленный модуль ZIP.
Для PhpSpreadsheet он обязателен. Если модуль ещё не загружен, скрипт
добавляет `-d extension=zip.so` только к процессам Composer и проверки
автозагрузки. При недоступном `ZipArchive` выпуск останавливается до
копирования библиотек. Проверка на сервере через `check-platform-reqs --lock --no-dev`
и `install --dry-run` прошла с этим параметром. Не отключайте проверку
требований платформы. Настройки PHP-FPM остаются прежними. Проверьте XLSX
отдельно через сайт. При отсутствии ZIP в веб-процессе передайте администратору
задачу проверить каталог ini-файлов PHP 8.3 для пула сайта и загрузку `zip.so`.

**Первый запуск после такого сбоя.** Остановка на Composer происходит до
копирования плагинов и самообновления `~/deploy_safe.sh`. Убедитесь, что
прошлый процесс завершён, в checkout нет местных правок и обновление
`main` согласовано. Проверьте резервные копии кода и `vendor`. На сервере
запустите проверку из обновлённого checkout под пользователем деплоя.
Режим `DRY_RUN=1` ограничивает только rsync. Он устанавливает зависимости
в checkout, запускает ротацию архивов, очистку кеша и обновление скрипта.

```bash
cd "$HOME/deploy/paint-shop" &&
git pull --ff-only &&
bash -n wp-content/deploy_safe.sh &&
DRY_RUN=1 bash wp-content/deploy_safe.sh &&
cmp wp-content/deploy_safe.sh "$HOME/deploy_safe.sh"
```

При ошибке остановитесь. Если PHAR отсутствует или не проходит проверку,
восстановите доверенную копию Composer. Сверьте список изменений и удалений
в `vendor` и остальных каталогах. Переход PhpSpreadsheet с 5.1.0 на 5.13.0
убирает из lock три прежние зависимости `psr/http-client`, `psr/http-factory`
и `psr/http-message`. Любые дополнительные удаления требуют проверки.
Если проверка завершилась строкой
`deploy_safe.sh end`, `cmp` успешен и изменения ожидаемы, выполните обычный
`dcode` после разрешения на выпуск. Проверьте окончание нового запуска
в `~/deploy.log` и сравните файлы checkout с рабочей копией сайта.
Сообщение Git об отсутствии новых коммитов допустимо после первого запуска.

Актуальный скрипт устанавливает версии из lock, проверяет классы Dompdf и
PhpSpreadsheet и синхронизирует vendor перед плагинами. Для приёмки откройте
одну видаткову в карточке менеджера и в тестовом оптовом кабинете. Сверьте
PDF и XLSX с документом, скачайте отдельный счёт. Проверяйте письма только
с тестовой учётной записью и перехватом отправки. При откате восстановите
код и vendor одного релиза. Java, новые плагины и миграция БД не требуются.

## Сначала выбрать сценарий

| Сценарий | Цель | Что нельзя предполагать |
|---|---|---|
| Локальная разработка | поднять безопасную копию сайта и Java | что локальные ID/config равны production |
| Новая production-платформа | перенести работающий магазин без потери данных | что deploy кода переносит БД, uploads и секреты |
| Disaster recovery | восстановить согласованное состояние после отказа | что наличие архива доказывает восстановимость |

Для каждого сценария заранее назначаются владелец, окно работ, RPO/RTO, источник
данных, точка возврата и критерии прекращения.

## Что нужно для воспроизводимого восстановления

Git недостаточно. Нужны отдельные проверенные объекты:

- WordPress-код и список версий сторонних plugins/theme;
- согласованный dump MariaDB и файлы, которые не восстанавливаются из S3;
- environment-specific WordPress config без передачи секретов в Git;
- Java-код или образ, schema/migration version и отдельный env contract;
- ФОЛИО/MSSQL backup, конфигурация клиента и runtime-зависимости;
- Media Library metadata, OVH/S3 objects и индекс их соответствия;
- inventory OVH services: contracts/renewals, domain/DNS/MX, compute/vRack и Object
  Storage project/bucket policy;
- DNS/TLS, cron/Action Scheduler, SMTP, cache и внешний proxy;
- конфигурация WayForPay, Checkbox и Nova Poshta с безопасно выключенной записью;
- доказательство test restore и контрольные данные для приёмки.

## Локальное окружение WordPress

1. Установить поддерживаемую локальную среду WordPress/MariaDB и создать сайт
   `paint.local` либо согласованный новый alias.
2. Разместить checkout этого репозитория в document root.
3. Создать ignored `wp-config.local.php`; отслеживаемые `wp-config.php` и
   `wp-config.common.php` должны содержать только несекретную логику/defaults.
4. Восстановить согласованный локальный dump и uploads либо документированную
   обезличенную dev-копию. Не считать пустую установку эквивалентом магазина.
5. Проверить PHP, MariaDB, WordPress/Woo versions и требуемые extensions.
6. Проверить активные обычные plugins, автоматическую загрузку MU-плагинов, child
   theme, Woo pages, HPOS, permalinks и cron.
7. Проверить frontend, admin, контрольный товар, корзину и один read-only отчёт.
8. Реальные payment/fiscalization/TTN writes и production endpoint должны оставаться
   выключенными.

Полную замену production-базы локальной копией не использовать как обычный deploy.
Это отдельная разрушающая операция с backup, точным target, URL rewrite, проверкой
пользователей/заказов и отдельным разрешением владельца.

### Витрина падает, а админка открывается

Проверено локально 2026-09-07: после расширения клиентских документов для менеджера
обработчик `pc_folio_documents_enqueue_assets` получил необязательный числовой ID.
При `wp_enqueue_scripts` WordPress передавал пустую строку и вызывал `TypeError`
на главной и в категориях. Регистрация обработчика теперь принимает ноль аргументов;
менеджерская страница передаёт ID отдельным прямым вызовом.

При таком симптоме проверяйте свежий fatal в WooCommerce logs и `wp-content/debug.log`,
а не перезапускайте БД вслепую. После исправления проверьте витрину в браузере и
`wp eval-file wp-content/plugins/pc-order-import-export/tests/frontend-document-assets.php`
на локальном сайте. Активация или изменение настроек для этого исправления не нужны.

## OVH preflight для новой платформы

До provisioning или переключения `$manage-ovh-infrastructure` должен сопоставить:

`OVH service ID → DNS/network → SSH alias/hostname → application → data/backups`.

1. Проверить текущие contracts, renewal и ongoing provider operations.
2. Сохранить DNS zone и TTL; установить зависимые website/API/mail/certificate records.
3. Подтвердить Dedicated/VPS/vRack mapping, region, routes, monitoring и rescue access.
4. Для Object Storage подтвердить project/service, bucket, region, policy, CORS,
   lifecycle, versioning/retention, quotas, billing alerts и credential consumers.
5. Проверить off-provider backup и test restore; OVH resource или snapshot не является
   единственной достаточной копией.

Не выводить принадлежность проекта из DNS name или SSH alias. Provider changes,
DNS/MX, network/firewall, resize/reinstall и bucket policy являются отдельными
операциями с точным target, zone/config backup и rollback.

## Java API: локальный запуск

Подробные команды, network/env model, диагностика и stopping conditions находятся в
[JAVA_DOCKER_RUNTIME.md](JAVA_DOCKER_RUNTIME.md). Здесь остаётся место Java в общем
bootstrap и переносе всей платформы.

Подтверждённая платформа текущего проекта: Spring Boot 3.2.3, Java 17, Maven,
jTDS 1.3.1 для SQL Server 2000 и MariaDB driver. Доступен Dockerfile.

1. Получить checkout `kreul_com_ua` и убедиться, что используется Java 17.
2. Создать ignored локальную environment-конфигурацию. Не использовать tracked shell
   script с literal credentials как источник для нового окружения.
3. Настроить отдельные группы параметров без вывода значений:
   - MS SQL/Folio DataSource;
   - WordPress/MariaDB DataSource;
   - Woo base URL и application credentials;
   - WordPress proxy/Lavka API;
   - OVH/S3;
   - timeouts, batch limits и logging;
   - feature flags учётных цен, snapshots и отчётов.
4. Оставить apply/full-apply/live-write flags выключенными.
5. Для self-signed `paint.local` использовать отдельный dev truststore. Изменение
   системного Java truststore не должно быть единственным воспроизводимым вариантом.
6. Выполнить узкие тесты и сборку под Java 17.
7. Запустить приложение, проверить health и один безопасный endpoint каждой реально
   настроенной зависимости.
8. Только после этого связать WordPress proxy с локальным Java.

Не заменять jTDS или legacy SQL-диалект как побочную часть bootstrap: для этого нужна
отдельная миграция и стенд с проверкой CP1251, generated keys и транзакций.

## Новая production-платформа WordPress

### Подготовка

- Инвентаризировать текущие PHP/webserver/MariaDB/cache/cron/TLS и сторонние plugins.
- Снять согласованные backup БД и файлов и доказать чтение архивов.
- Зафиксировать DNS TTL, maintenance page, окно переключения и rollback target.
- Создать production-like staging, если перенос меняет платформу или версии runtime.
- Проверить совместимость Woo/HPOS, Media Cloud/S3, checkout и внешних callbacks.

### Развёртывание без трафика

1. Подготовить webserver, PHP runtime, MariaDB, TLS и закрытую конфигурацию.
2. Восстановить БД и обязательные файлы; проверить владельца файлов и права.
3. Разместить repository checkout отдельно от web-root и использовать контролируемый
   deploy собственных plugins/MU/theme.
4. Создать ignored `wp-config.production.php`; проверить только наличие constants и
   безопасные write-флаги, не печатать значения.
5. Проверить список `wp-content/deploy_plugins.list`. Политика `manual` означает, что
   наличие файлов не равно активации.
6. Активировать только принятые plugins после миграций/config precheck.
7. Проверить Woo pages из options, HPOS, admin, frontend, media attachment и cache.
8. Настроить system cron/Action Scheduler и доказать, что задания не дублируются.

### Переключение

- Запретить изменения на старой площадке либо выполнить согласованный delta-перенос.
- Повторить согласованный финальный dump/files sync.
- Выполнить DNS/proxy switch и проверить TLS/callback URLs.
- Пройти smoke tests без реальных внешних записей.
- Включать Java proxy, snapshots, синхронизации и внешние интеграции по одному.
- Сохранять возможность возврата трафика до окончания согласованного наблюдения.

## Java production deploy

Точный runtime-регламент и rollback: [JAVA_DOCKER_RUNTIME.md](JAVA_DOCKER_RUNTIME.md).

Текущий проект собирает Linux/amd64 Docker image, передаёт image и отдельный env на
сервер, запускает контейнер с host network и проверяет internal health. Основной
`deploy.sh` сохраняет предыдущий образ/env и пытается автоматический rollback, если
новый контейнер не проходит health-check.

Перед переносом на новую платформу нужно подтвердить:

- target host/architecture, Docker runtime и место для образов/логов;
- безопасный канал передачи env и минимальные права файла;
- volume/log retention и disk capacity;
- internal/external health endpoints;
- auth/authz и сетевой периметр `/admin` и `/sync`;
- совместимость сети с legacy MSSQL и MariaDB;
- rollback image, предыдущий env и stopping condition.

External health, завершившийся предупреждением, не должен превращать неуспешный
deploy в «готово». После deploy проверить container status, logs без секретов, health,
контракт WordPress proxy и одну read-only бизнес-операцию.

Runtime workflow этого раздела принадлежит `$build-java-docker-runtime`; OVH compute
и сеть — `$manage-ovh-infrastructure`/`$server-lavka`, а Java/Folio business code —
`$work-with-folio-mssql`.

## Медиа при переносе или восстановлении

Использовать `$image-in-woo` совместно с `$manage-ovh-infrastructure`:

1. Подтвердить bucket/policy/provider state, не меняя objects.
2. Восстановить WordPress DB с attachment records и относительными
   `_wp_attached_file`; один S3 bucket без metadata недостаточен.
3. Проверить Media Cloud config и безопасный доступ к original/generated sizes.
4. Сверить выборку attachments, exact S3 key/size/ETag через `HEAD`, Woo main/gallery
   IDs и storefront.
5. Перестроить индекс как projection; не считать reindex доказательством физического
   object и не очищать stale rows автоматически.
6. Только затем запускать Folio↔Woo reconcile, сначала dry-run/partial-safe режимом.

Для переноса legacy URLs проверить минимум пять attachments, `guid`,
`_wp_attached_file`, thumbnails, `_thumbnail_id` и gallery. Не overwrite canonical
filename другим содержимым и не присваивать Woo bare S3 URL.

## ФОЛИО и legacy server

Перенос сайта не означает автоматический перенос Windows/Folio. Сначала подтвердить
цепочку OVH service → host → VM → volume → MSSQL → Paint_Ua/Paint_Rus → Java clients.

- Windows Server 2003 R2 и SQL Server 2000 считаются legacy-зависимостью.
- До изменения VM hardware, сети, MSSQL или storage нужны console access, backup и
  проверяемое восстановление.
- Crash-consistent VM snapshot не является единственной достаточной копией MSSQL.
- CP1251, compatibility 80, типы данных и jTDS должны быть проверены на копии.
- Миграцию сайта/Java и миграцию ФОЛИО лучше разделить на разные контролируемые окна.

## Порядок ввода после восстановления

Для частичной Flyway V16 и несовпадающих live/staging movement snapshot таблиц
используйте [проверенный runtime-порядок](JAVA_DOCKER_RUNTIME.md#контролируемое-восстановление-v16)
и [проверку бизнес-результата](OPERATIONS_RUNBOOK.md#восстановление-production-после-частичной-v16).
Production recovery подтверждено 2026-09-21 на уровне миграции и runtime;
возврат старого контейнера не отменяет DDL, а успешный health не заменяет снимок.

1. Инфраструктура, DNS/TLS, storage и базы.
2. MSSQL/Folio read-only connectivity.
3. Java в safe/read-only режиме.
4. WordPress/Woo и server-side proxy.
5. Один контрольный snapshot склада.
6. Карточки, остатки и цены — последовательно, с контрольной выборкой.
7. Отчёты и кабинет клиента.
8. Автоматические расписания.
9. WayForPay, Checkbox и Nova Poshta writes — отдельно, после тестовых сценариев и
   явного production-разрешения.

## Критерии завершения

- есть подписанный inventory версий и конфигурационных ключей без значений;
- backup восстановлен на изолированной площадке и пройдена контрольная сверка;
- все health-checks и критические пользовательские сценарии прошли;
- snapshots/sync не пересекаются, lock освобождается, terminal statuses сохранены;
- сверены контрольные товары, цены, остатки, роли, заказ и отчёт;
- callbacks и live writes либо подтверждены тестом, либо явно остаются выключенными;
- мониторинг, уведомления, owner, RPO/RTO и rollback задокументированы.

## Снимок задолженности завис после деплоя Java

Проверено: 2026-09-24, production; источники: snapshot status/database-activity API,
Docker StartedAt и `FolioCustomerBalanceSnapshotService` / `FolioCustomerBalanceSnapshotDao`.

Версия до исправления heartbeat оставляет lease старого расчёта до двух часов.
Новая версия использует TTL 120 секунд и отдельное продление каждые 15 секунд;
после остановки процесса страница увидит истечение lease при очередной проверке,
watchdog проверяет восстановление каждые 30 секунд. Долгий SQL не мешает heartbeat.
Явные overrides TTL/периода recovery сохраняют заданные значения; перед деплоем
проверьте их. Уже выданная двухчасовая lease требует прежнего порядка ниже.
Перед ручным восстановлением сопоставьте время старта контейнера, heartbeat и
неизменяющийся прогресс BUILDING. Одно отсутствие активности MSSQL не доказывает
зависание: запрос мог завершиться между проверками. Проверьте отсутствие другого
живого исполнителя. Учитывайте различие часовых поясов Java, Docker и MariaDB.

При разрешённом восстановлении освободите только доказанно брошенную строку
`folio_balance_snapshot_lock`, условным UPDATE по прочитанным owner_id/updated_at
и ожидаемым id/status/heartbeat/progress поколения. Обнулите owner_id и locked_until,
обновите updated_at; при несовпадении условий остановитесь и перечитайте статус.
Не удаляйте поколения, не меняйте active_generation_id и не присваивайте READY вручную.
После сброса проверьте, не стартовал ли RECOVERY; иначе один раз вызовите штатный
POST `/admin/folio/customer-debtors/snapshot/refresh`. При timeout сначала проверьте
статус, не повторяйте запрос вслепую. Новый расчёт сам завершает брошенное поколение.

Подтверждение запуска — новое поколение и рост processedClients/heartbeat.
Подтверждение завершения — новое activeSnapshot и контрольная сверка баланса клиента.
До завершения сохраняется прежний активный снимок. Если новый расчёт завершился
ошибкой, сохраните прежний снимок и диагностируйте причину; старый lease не возвращайте.

Страница должников различает `BUILDING + running=false` и активный расчёт:
показывает «Оновлення перервано», разрешает повторный запуск и сохраняет доступ к
старому отчёту. Опрос продолжается, чтобы заметить автоматический RECOVERY.
При `running=true` кнопка остаётся заблокированной; для старого API без running
сохраняется прежнее поведение. Проверка интерфейса:
`node wp-content/mu-plugins/pc-folio-customer-balance/tests/customer-debtors-status.cjs`.

## Локальная активация Lavka Storefront (2026-10-22)

Подтверждено на `paint.local`: после явного решения владельца активирована
`lavka-storefront`; production не менялся. Операция использовала штатный
`switch_theme`, затем отдельную загрузку WordPress для `after_switch_theme`,
переноса меню/виджетов и обновления rewrite rules. Перед записью проверены
`WP_ENVIRONMENT_TYPE=local`, host `paint.local`, прежняя тема
`generatepress-child` и требования новой темы. Cron и внешние HTTP-запросы
в CLI-проверке отключены. Тестовые cart/role previews ограничены loopback GET,
не подменяют активную тему и не создают заказов или платежей.

Backup расположен вне web root: относительно `public/` это
`../theme-switch-backups/2026-10-22-lavka-storefront/`. Закрытый JSON содержит
71 исходную option row, menu/widget snapshot; отдельно сохранён `.htaccess`.
Права directory/file — 0700/0600; содержимое не включать в Git или public uploads.
Меню primary, все активные виджеты и их порядок сохранены. Core удалил одну
неактивную ссылку legacy widget, данные самого виджета остались. Image size hash
не изменился, новых задач регенерации нет. Результат: 59 activation checks и
103 integration checks; браузерная приёмка — README темы.

Локальная тема остаётся активной для ручной проверки владельцем. Для возврата
на этом же локальном сайте использовать штатное `wp theme activate generatepress-child`,
затем открыть сайт новым запросом и проверить меню/боковую колонку. Обе прежние
темы и их сохранённые настройки оставлены. Если нужен точный возврат назначения
неактивных виджетов, сверять private snapshot; не заменять всю БД ради темы.

Этот регламент не разрешает production activation. `deploy_safe.sh` по-прежнему
копирует только `generatepress-child` и не вызывает переключение темы.

## Production preflight Lavka Storefront (2026-10-22)

Владелец установил ZIP `lavka-storefront` 0.1.0 через админку, без активации.
Проверка после установки: сохранены `stylesheet=generatepress-child` и
`template=generatepress`; ожидающего `theme_switched` нет. Все 20 файлов ZIP и
45 runtime-файлов Paint Shop UX совпали с проверенной локальной копией;
13 PHP-файлов темы прошли lint серверным PHP. Активен PSU 1.9.0, WordPress 7.0
и PHP 8.3.8 удовлетворяют требованиям. Primary menu существует, два виджета
назначены в `sidebar-1`, конфликтующей пустой карты меню новой темы нет.
GeneratePress 3.6.1 и GeneratePress Child сохранены для возврата.

Обычный Customizer показывал пустой iframe и для действующей темы. Для проверки
использован штатный `?wp_theme_preview=lavka-storefront` под администратором с
правом `switch_themes`: это временный выбор темы для запроса, не активация.
Параметр нужно сохранять на каждом URL; `/my-account/` перенаправляет на
`/my-account/orders/` без него, поэтому кабинет проверен по конечному адресу
с параметром. Проверены каталог, изображение описания масляных красок,
закреплённый контекст Number One, бренд Clairefontaine, восемь фото и открытие
галереи, мобильное меню, пустая корзина, кабинет и юридическая страница.
Проверка размеров — desktop, 390 и 768 px в браузере; физический телефон,
production `after_switch_theme`, наполненная корзина, создание заказа и платёж
в эту проверку не входили. При открытой галерее на 390 px под администратором
обнаружено расширение документа до 425 px, воспроизводимое и на старой теме;
это не новая регрессия, требуется отдельная проверка гостевого сценария.

SSH-проверки использовали SHORTINIT, запрет SQL-записи и отключённые persistent
cache drop-ins/cron/external HTTP; плагины и темы CLI не запускались. Повторное
чтение после предпросмотра подтвердило прежние активную тему, меню, виджеты и
параметры изображений. Код production и активация не менялись.

Для точечного возврата сохранён закрытый снимок на локальном компьютере вне
`public/`: `../theme-switch-backups/2026-10-22-production-preflight/`.
Он содержит 86 raw option rows, отсутствующие ключи и `.htaccess`; права
каталога/файла — 0700/0600. Не включать содержимое в Git или web root. Это
снимок настроек темы, не полная копия БД и не резервная копия заказов.
Свежая полная копия БД в проверенных каталогах серверного backup и All-in-One
не подтверждена; существование внешних копий не исключалось. До активации
подтвердить актуальную полную копию либо создать её отдельной операцией.
Возврат темы — активация сохранённой GeneratePress Child; private snapshot
использовать только для нужных настроек, не перезаписывать всю БД ради меню.

Обычный code deploy по-прежнему не обновляет новую тему. Её будущие обновления
требуют отдельной доставки или согласованного расширения deploy-скрипта.

## Production activation Lavka Storefront (2026-10-22)

Подтверждено: после отдельного явного разрешения владельца `lavka-storefront`
0.1.0 активирована штатным `switch_theme` в 21:16:21 UTC. Свежая полная загрузка
WordPress завершила `after_switch_theme` в 21:16:40 UTC. Проверка в 21:16:50 UTC
прошла все 10 серверных условий: сохранённая тема — Lavka Storefront,
`theme_switched` очищен, primary menu существует и назначено в собственных
theme mods. Byte hash и количество виджетов не изменились (`sidebar-1`: два);
назначения Woo-страниц, настройки и hash размеров изображений остались прежними.
Pending/in-progress действия регенерации Action Scheduler и Woo batches — ноль.
Lock операции освобождён.

После реального переключения браузерная приёмка пройдена на обычных URL без
preview-параметра. Под администратором подтверждены активная Lavka Storefront,
только её theme CSS, каталог/боковая колонка/короткие названия и навигация кабинета.
Под гостем проверены один main, отсутствие битых изображений, бренд Clairefontaine,
восемь фото и открытие/переключение/закрытие галереи. На 390 px работают карточка,
мобильное меню, пустая корзина и формы входа/регистрации; горизонтального
переполнения нет, включая гостевую галерею. Описание масляных красок показывает
изображение, поиск расположен выше заголовка. Контекст Number One закрепляется
наверху при прокрутке и сохраняет компактные названия. Юридическая страница
проверена на 768 px, desktop — на 1280/1680 px. Временные viewport overrides сняты.

Границы приёмки: корзина проверялась пустой; реальный checkout/платёж, каждая
бизнес-роль и физические телефоны не проверялись. Товар в корзину не добавляли,
заказы, платежи, импорт, sync, ручную регенерацию и запись в S3 не запускали.

До активации созданы и проверены полные backup-файлы в закрытом серверном каталоге
`~/private-backups/kreul-db-20261022T205211Z/`: `database.sql.gz` и
`wordpress-files.tar.gz`. Для обоих проверка checksum завершилась `OK`.
Это последовательные снимки работающего сайта, а не единый атомарный снимок БД
и файлов; тестовое восстановление не выполнялось. Предшествующий закрытый
снимок 86 настроек и `.htaccess` сохранён для точечного возврата. Не включать
содержимое backups в Git, отчёт или публичный каталог.

GeneratePress и GeneratePress Child оставлены установленными. Для согласованного
возврата сначала штатно активировать `generatepress-child`, затем новым запросом
проверить меню, виджеты и покупательские страницы. Если требуется восстановить
назначение отдельного виджета/меню, сверять соответствующие option rows со снимком;
не восстанавливать всю БД ради оформления и не затирать новые заказы.

Обычный `deploy_safe.sh` пока не синхронизирует `lavka-storefront`: факт активации
не меняет deploy manifest. Будущие изменения темы нужно доставлять отдельно
или включить её в deploy в самостоятельной проверенной задаче.
