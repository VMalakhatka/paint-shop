# Операции и регламенты

Для Paint Shop UX 1.18.0 проверяйте состав XML и JSON-LD по
`docs/OPERATIONS_RUNBOOK.md#catalog-seo`. После возврата видимости товара
дождитесь освобождения блокировки обмена и события `psu_verify_product_sitemaps`.
Сверьте `psu_catalog_sitemap_v1`, XML товара, бренда и ветки категории.
Не добавляйте URL вручную и не снимайте запрет индексации с архива.
При отсутствии Product проверьте фото и цену в карточке. Для GTIN сверяйте
штрихкод с упаковкой, не подставляйте артикул или код ФОЛІО.

Для Paint Shop UX 1.17.1 сверяйте холодную генерацию корневого XML по
`docs/OPERATIONS_RUNBOOK.md#sitemap-index`. Состав категорий для дат должен
совпадать с порядком в отдельных файлах. Тесты `tests/sitemap-index.php` и
`tests/category-sitemap.php` запускаются из каталога плагина. Не сбрасывайте
рабочий кеш для замера. Отдельно сопоставляйте примеры из Search Console
с текущими XML и HTTP. Для категорий проверяйте видимость с учётом потомков.

Для товарных XML после Lavka Total Sync 0.2.2 проверяйте отложенное событие
`psu_verify_product_sitemaps` и `psu_product_sitemap_health` из Paint Shop UX 1.17.0.
Сопоставляйте реестр с физическими файлами сайта. При `partial` дождитесь
создания карт. После изменения видимости сравнивайте адреса с текущим каталогом
и сохраните прямую 404 для скрытых. Супервизор 0.19.0 раздельно учитывает
служебные AJAX и некорректные GET Woo. Процедура проверки и отката приведена
в `docs/OPERATIONS_RUNBOOK.md#catalog-integrity`.

Супервизор 0.18.0 проверен локально 30.12.2026 по `tests/page-check.php`,
`tests/page-check.cjs`, `tests/ajax-rejections.php` и `tests/review-outcomes.cjs`
плагина `lavka-customer-analytics`. Проверки загрузки требуют расширенного
согласия и выполнения раннего скрипта. Сверяйте их с независимой проверкой
полного HTML. Отказы WordPress AJAX могут быть фоновыми. Используйте
`docs/CUSTOMER_ANALYTICS.md#supervisor-integrity`, отличайте прочерк от нуля
и успешный пересчёт от завершения заказа. Выпуск и откат в
`docs/OPERATIONS_RUNBOOK.md#lca-018`.

Супервизор 0.17.0 проверен локально 22.12.2026 по checkout-outcomes.php и
observation-receipts.php. Различайте попытки классической кассы без идентификаторов,
наблюдения после согласия, журнал поддержки и фактическую оплату. Для проверки
готовности квитанций нужен обычный admin_init, не выставляйте флаг вручную.
См. `docs/OPERATIONS_RUNBOOK.md#lca-017` и `docs/CUSTOMER_ANALYTICS.md#supervisor-checkout`.

После выпуска витрины сравнивайте интервалы UTC по `docs/CUSTOMER_ANALYTICS.md#storefront-window`.
Проверено 20.12.2026 по `scripts/storefront_window.py` и `scripts/storefront-window.php`.
Источники — HTTP, Apache, Woo, журнал с отдельным согласием и опциональный GA4.
Число AJAX POST не доказывает добавление товара, отметка заказа не доказывает оплату.

Для выпуска 0.15.0 и поиска 1.13.0 см. `docs/OPERATIONS_RUNBOOK.md#lca-coverage-release`
и `docs/CUSTOMER_ANALYTICS.md#coverage-search`. Проверено локально 21.12.2026.
Оценивайте согласие, готовность тега, события Woo и статистику GA4 отдельно.
Не восстанавливайте старые гостевые события без подтверждения текущей сессии.
Проверяйте поиск по выдаче и подсказкам с теми же фильтрами и видимостью.
Сверяйте синонимы с индексом названий. В отчёте используйте только фиксированные
темы. После выноса статики полный HTML может быть меньше 128 КиБ, поэтому
сопоставляйте `homepage_get_200_size_bands` с результатом проверки HTML.

Для проверки полного HTML используйте `python3 -B scripts/check_storefront_home.py`.
После выпуска супервизора 0.14.1 сверяйте миграцию и раздельные показатели
по `docs/OPERATIONS_RUNBOOK.md#lca-delivery-release`. Получение пакета браузером
не доказывает обработку события Google. Проверено 20.12.2026 на локальных тестах.

Для FastCGI используйте `--last-hours 24 --fastcgi` и сопоставляйте размеры
ответов главной с ошибками по минутам. Такая связь не устанавливает исход
конкретного заказа. При проверке кабинета сначала проверьте сводку Woo,
затем обе недели GA4. Доступ и согласие описаны в `docs/CUSTOMER_ANALYTICS.md`.

Scheduled retail/role prices (`lavka-price-sync` 0.7.1, 2026-12-15): inspect
`lps_price_sync_job`, its job-specific `lps_price_sync_continue` event and
`sample_json.progress.confirmed`. Never reconstruct the frozen SKU cursor from
legacy log totals. See “Автоматическое продолжение обмена продажных цен” in
`docs/OPERATIONS_RUNBOOK.md`. This is independent of accounting prices.

Scheduled full stock (`lavka-sync` 0.2.2, 2026-12-13): `inc/full-stock-job.php`
resumes through `lavka_full_stock_continue` with the shared lease and a fresh Java
quantity query for a frozen SKU page. Never reconstruct a cursor from log counts
or reuse the product-catalog job. See “Автоматическое продолжение полного обмена
остатков” in `docs/OPERATIONS_RUNBOOK.md` and `tests/full-stock-recovery-wp.php`.

`lavka-price-sync/inc/sync.php`: an absent or nonnumeric Folio value must not
overwrite retail or role metadata. An explicit zero is a price. Release order
and verification: `docs/OPERATIONS_RUNBOOK.md`, “Ноль и отсутствие цены ФОЛИО”.

Retail lookup (2026-12-30, plugin 0.7.3, isolated WooCommerce 11.3.2):
even an unchanged retail price must verify the stored `_price` range against
Woo lookup min/max before confirming a chunk. A role-only update must not
rebuild that range. Do not replace whole lookup rows or derive retail from
the index. See “Сверка розничного индекса WooCommerce” in
`docs/OPERATIONS_RUNBOOK.md` for preview, controlled repair and stop conditions.

## Durable full sync (2026-10-23)

`lavka-total-sync` 0.2.0 uses `/admin/sync/jobs` protocol 1, persisted ID and short
polling; Java V19 owns chunk checkpoints/history. Never release a protected
`full_sync_job_id` ecosystem lease on HTTP timeout or age. Only a validated
same-job terminal response with `safeToRelease:true` permits release. Recover
unknown acceptance using the same ID; an acknowledged missing job or uncertain
write requires reconciliation, not a fresh run. Deploy plugin/assets/i18n + MU
guard before Java, after the old synchronous writer is confirmed stopped.
Operator workflow and rollback: `docs/OPERATIONS_RUNBOOK.md`, full-sync section.
Tests are offline/isolated; code completion is not production deployment.
Production auth check (2026-10-23): Total Sync and price-sync may use different
tokens. Preserve shared `LAVKA_TOKEN` and Woo options; Java's dedicated
`LAVKA_FULL_SYNC_TOKEN` scopes authentication to `/admin/sync/jobs/**`, falling
back to the shared token only when unset. Check auth with global exception advice
enabled (401/503, never a masked 500). Runtime/rollback:
`docs/JAVA_DOCKER_RUNTIME.md`, dedicated full-sync token section.

## Пути групп в условиях аналитики

Проверено 2026-10-19: `analytics-conditions.css` явно скрывает карточки с
`data-lps(-as)-selection[hidden]`, поскольку `display:grid` в стилях страницы
перекрывает браузерное скрытие. Браузерный тест подключает реальные стили обеих
страниц и сохраняет возможность явного редактирования старого условия уровня.

Проверено по коду и тестам 2026-10-17: `analytics-conditions.js` общий для
аналитики и сценариев. `groupBranches` хранит полный путь, INCLUDE-ветки
объединяются, EXCLUDE всегда вычитаются; Java применяет предикат ко всей выборке.
Не заменять пути независимыми списками уровней (даёт декартовы сочетания).
PHP требует `features.groupHierarchy.version=1` и совпадение appliedFilters.
Изменение не требует нового snapshot schema. Инструкция и границы старых
сценариев — «Дерево товарных групп и набор условий» в `docs/OPERATIONS_RUNBOOK.md`.

## Сравнение рентабельности групп

Проверено по коду и UI-тесту 2026-10-17: `product-analytics-v4.js` показывает
сравнение завершённых выборок из Java `totals.metrics`, не складывает page rows
и не усредняет SKU-ratios. GMROI умножается на 100 только для процентного вывода.
Строки фиксируют request/context/warnings завершённого ответа, живут до reload,
выгружаются в CSV. Это представление существующей аналитики без Java/Folio-write.
Маршрут пользователя, границы оценки и деплой: раздел «Сравнение рентабельности
групп товаров» в `docs/OPERATIONS_RUNBOOK.md`.

## Физическое наличие schema v5

Независимая очередь снимков на странице аналитики принадлежит
`lavka-price-sync/inc/analytics-snapshot-queue.php`; option/hook
`lps_analytics_snapshot_queue` / `lps_analytics_snapshot_queue_tick`.
Использует общий ecosystem lock, но не состояние/историю price campaign.
POST snapshot intent сохраняется перед отправкой; неизвестный ответ не повторяется.
Не вызывай перерасчёт учётных цен ради обновления schema аналитики.
Операторские шаги и WP-Cron диагностика: `docs/OPERATIONS_RUNBOOK.md`.

Владелец истории и группового расчёта: Java, контракт
`FOLIO_PRODUCT_AVAILABILITY_FRONTEND_V5.md`. PHP передаёт глобальные группы и
ревизию при выполнении; сценарий хранит только включение, контекст и отборы.
JS/экспорт не усредняют проценты и не превращают non-MEASURED в числа.
Нужны три capability gates и schema>=5; внедрение и операторская сверка описаны
в `docs/OPERATIONS_RUNBOOK.md`, раздел schema v5 (2026-09-06).
Расчёт закупки остаётся без автоматической поправки на потерянный спрос.

## Предварительный заказ поставщику

Владелец: `lavka-price-sync/inc/purchase-planning*.php`, страница
`lps-purchase-planning`. Расширение `purchasePlanning.version=1` хранится в JSON
существующего сценария с общей optimistic version/revision history; состав групп
разрешается server-side из глобальной карты. Java query остаётся источником метрик,
PHP считает только предварительную потребность/закупку по параметрам менеджера.
Подтверждено 2026-10-17: полный черновик закупки может превышать production
`max_allowed_packet`. `inc/purchase-drafts.php` сжимает большие снимки без потерь
и проверяет размер/SHA-256 при чтении; не обходить ошибку сохранения разрешением
экспорта неполного результата. Диагностика и rollback: раздел «Большой черновик
не сохраняется» в `docs/OPERATIONS_RUNBOOK.md`.
С 2026-10-17 `purchasePlanning.groups[].respectMaximumStock` задаёт учёт MAX
отдельно по группе (отсутствует → true). При false полный прогноз связанного
магазина включается в закупку группы-источника; план пополнения за период не
равен одному фактическому перемещению. Это PHP-политика сценария, не изменение
карточки ФОЛИО. Не отключать MIN/резервы вместе с MAX. Источник: модель закупки,
`tests/purchase-maximum.php` и runbook раздел MAX.
Уточнение владельца 2026-09-13: «Одесса распродажа» не участвует в пополнении
KREUL. Не возвращай склад распродажи в группу ради устранения неполных данных.
Изменение глобальной группы влияет также на отображение остатков и требует
нового preview; проверенные настройки и rollback — в `docs/OPERATIONS_RUNBOOK.md`.
Уточнение владельца 2026-09-12: любой MIN>0, включая 1 и 0,001, полностью
добавляется к прогнозу. Java отдаёт `FORECAST_PLUS_MINIMUM_STOCK` и точный
`reserveAboveForecast`; MIN=1 больше не означает прогноз без добавки. PHP не
переинтерпретирует MIN. Крупные разовые продажи KR-49600 обосновывают ручную
корректировку владельца, а не автоматическое включение разового спроса в прогноз.
Глобальные транспортные склады: `lavka-sync/inc/warehouse-map.php`, option
`lavka_transit_warehouse_ids`, helper `lavka_get_transit_warehouse_ids()`.
Отсутствующая option наследует legacy `[9]`, явный `[]` отключает вычитание.
Контракт Java `FOLIO_TRANSIT_WAREHOUSES_FRONTEND.md` подключён 2026-09-06:
capability-gated calculation.transit (до 16 ID + SHA-256 массива) в capabilities/query,
aggregate v3 + sources, context/generation/configuration guards и оба экспорта.
До деплоя обновлённой Java действует legacy guard, список не подменяется складом 9.
Sources показывают физический доступный остаток независимо от происхождения и
отдельно поставщицкую часть; это не два слагаемых. Независимые исторические snapshots
не подтверждают согласованность текущего запаса. Проверено production 2026-10-11:
previewVersion10 после загрузки истории принимает полный current-network-stock
из одной Java read-only SERIALIZABLE transaction, а исторические snapshots сохраняет
для продаж и дней отсутствия. Только принятый текущий срез разрешает единый вычет
транзита; частичный ответ или timeout не заменяется ручным числом либо нулём.
Источник: purchase-current-stock.php и docs/OPERATIONS_RUNBOOK.md,
раздел «Единый текущий срез и подтверждения сценария».
С 15.10.2026 проверять фактическую версию current-network-stock: для предзаказов
нужна v2 с `preorderReservations`/`preorderAsOfDate` (Java `c5659f7` или новее).
Production-проба выявила v1 при полном наборе карточек; перезапуск preview или
повторный deploy старого локального checkout это не исправляет. Сверять рабочую
копию сборки с нужным коммитом, не сбрасывая чужие правки. Точный регламент и
доказательство причины — в разделе предзаказов `docs/OPERATIONS_RUNBOOK.md`.
Смена настройки инвалидирует preview/export; пересечение транспорта с получателем
запрещено. Транзит уменьшает закупку, но не спрос. ETA/назначение и отсутствие дублей
в других поступлениях менеджер подтверждает при запуске. Для новых расчётов
WordPress сохраняет ответы в черновике, относит перечисленные поставки по SKU и
группе и использует однозначный минимум из закреплённой версии прайса.
При нескольких независимых закупающих группах положительный транзит распределяют отдельно.
Источник: `inc/purchase-planning.php`, `inc/purchase-assembly.php` плагина lavka-price-sync.
Java не заявляет автоматическую сверку партий; без подтверждения preview не готов.
Группы не пересекаются; транзит не вычитается дважды; неизвестные входные данные
не заменяются нулём; политики Java запрещают закупку независимо от ручного ввода.
Документы/резервы не создаются. Preview и правки пользователя временные (2 часа),
для сохранения есть CSV/XLSX. Формулы и приёмка: `docs/OPERATIONS_RUNBOOK.md`.
Экспорт заказа с2026-10-13: purchase-export.php строит одну сводную строку на
закупаемыйSKU из штатных results. XLSX сохраняет групповой расчёт отдельным листом;
CSV отдаёт сводку. Нельзя складывать конечные количества маршрутизируемых групп
с закупкой источника или повторять общий остаток как групповой. Физические запасы
групп и Транспорта/Приймання показываются раздельно и вместе; клиентский резерв
остаётся вычтенным только из свободного запаса. Точные правила и deploy status:
`docs/OPERATIONS_RUNBOOK.md`, раздел «Экспорт заказа: сводная строка и детализация».
Экранные фильтры preview работают над уже загруженными строками: точный
`dimensions.minimumStock=0`, подтверждённое отсутствие регулярных продаж,
`groupLevel1`, узлы `groupLevel2..6`, предварительная потребность и готовая
рекомендация. Неизвестные MIN/продажи не приравниваются к нулю. Фильтры не меняют
сессию расчёта и полный CSV/XLSX export. Единый текущий срез реализован в
previewVersion10. До готовой заявки остаются удобная работа с другими ожидаемыми
поставками и долговечный черновик заказа. Черновик должен переживать обновление страницы,
хранить сценарий/период/поколения снимков и ручные правки, а при изменении источника
становиться явно устаревшим без автоматического затирания корректировок. Его
сохранение не создаёт заказ, документ ФОЛІО или резерв (план уточнён 2026-09-12).

## Для оператора

### Полная синхронизация товаров

- Владелец: `lavka-total-sync` + Java `/sync/run`.
- Обычный run сравнивает `_ms_hash`; force-refresh принудительно обновляет существующие товары после изменения алгоритма.
- Full sync не владеет role prices и stock.
- После изменения индексируемых полей должен обновляться Relevanssi.
- Массовые запуски дроби на поддерживаемые UI batch/limit и не запускай параллельно соседнюю синхронизацию.

#### Скрытие и возврат товара на сайт

Проверено 2026-12-16 по коду Java и WordPress, оба перехода проверены локально.
Правило сайта действует с Paint Shop UX 1.9.11. За показ отвечает карточка ФОЛИО.

- Чтобы вернуть товар, разрешить показ в ФОЛИО (`DEPARTAM=1`), проверить рабочую
  группу вне `Я_НЕИСП` и дождаться синхронизации карточек. Сверить тот же SKU,
  `publish`, `catalog_visibility=visible`, снятие обоих исключений, выдачу
  в каталоге и поиске, прежний URL с HTTP 200 и возврат в XML при разрешённой
  индексации. Ручные SEO-ограничения сохраняются. Новую карточку не создавать.
- При отключении показа оба исключения `exclude-from-catalog` и
  `exclude-from-search` вместе дают `hidden`. Карточка остаётся в админке,
  публичная ссылка отвечает 404 с `noindex`, URL отсутствует в товарных картах.
  Одна метка или нулевой остаток сами по себе не закрывают ссылку.
- Источники Java — `CardTovExportDaoImpl` (`DEPARTAM` → `status`),
  `FullSyncHash` и `SyncServiceImpl` (`status=1` → `visible`, иначе `hidden`).
  Штатный путь — `lavka-total-sync` → Java `/sync/run` → Woo REST.
  В старом PHP-пути см. `inc/sync_goods.php` → `lts_upsert_product_from_item`.
  Сверять результат Woo по SKU, включая ошибки отдельных позиций.
- `paint-shop-ux/inc/hidden-products.php` закрывает карточку,
  `inc/archive-sitemap.php` обновляет XML по связям `product_visibility`.
  При расхождении сверить настройки ФОЛИО, охват запуска, хеш, Woo, меню,
  поиск и кеши. Не править `_ms_hash`, robots и таблицы вручную.
  Порядок проверки и условия принудительного обновления см. в разделе
  «Архив в XML Rank Math» в `docs/OPERATIONS_RUNBOOK.md`.

### Остатки

- Плановый обмен запрашивает у Java текущие остатки из ФОЛИО и применяет их в
  PHP через `lavka_sync_java_query_and_apply`. Отдельный CSV-путь использует
  `wp_stock_import`. Проверяй оба при изменении механизма публикации остатков.
- Перед подтверждением каждой порции сверяй сохранённые значения Woo с индексом
  даже при неизменных остатках. Сохраняй запреты продажи и видимость каталога,
  не замещай строку индекса целиком. Включай в проверку фильтр Store API и
  метку `outofstock`. См. «Проверка индекса наличия WooCommerce» в
  `docs/OPERATIONS_RUNBOOK.md`.
- Не устанавливай индивидуальный primary location товара: общий пользовательский выбор определяет приоритет Киев/Одесса.
- `lavka_folio_warehouses` задаёт внутренние Folio warehouses и priority внутри location group.
- Перед очисткой staging проверь ошибки и количество применённых строк.

### Цены по ролям

- Mapping Woo role -> Folio contract хранится в `lps_role_contract_map`.
- Если роли нет в mapping, цена договора пустая; не передавай slug роли как contract.
- Runtime-цена читается из `_wpc_price_role_<role>`.

### Учётные цены ФОЛИО

Менеджерский канон (2026-10-05): `docs/FOLIO_ACCOUNTING_PRICES_MANAGER_UK.md`.
Контекстная read-only справка `lps-accounting-prices&view=help` принадлежит
`inc/accounting-price-help.php` и отдельному домену `lps-accounting-help` UK/RU.
Не запускать preview/apply ради проверки справки. Различать XLSX состояния
склада и XLSX постоянного журнала с применёнными фильтрами: общего XLSX всех
складов у negative-view нет. Дата фильтра журнала — created_at UTC, не дата
документа. Trigger movement не доказывает бизнес-первопричину; пустое не ноль.
Источник: frontend/export code; production имеет журнал и библиотеку XLSX.

Основной регламент: Java `docs/api/FOLIO_ACCOUNTING_PRICE_OPERATIONS_FRONTEND.md`. UI обязан следовать текущим статусам, а не старому условию `warningCount === 0`.

- Point — один SKU.
- Native-range/skus — выбранный диапазон/список.
- Native-full — штатный полный алгоритм ФОЛИО и только maintenance window.
- Даже preview native-full вызывает safe procedure внутри транзакции и rollback; это не обычное read-only действие.
- `PREVIEW_READY` и `PREVIEW_READY_WITH_WARNINGS` разрешают apply.
- `COMPLETED` и `COMPLETED_WITH_WARNINGS` — успешный итог; skipped SKU остаются в отчёте.
- `QUARANTINE_PREPARATION` показывай как «Подготовка безопасного пропуска проблемных товаров» и продолжай polling.
- При `FAILED` показывай `failedChunk`: `inputArt`, `outputArt`, `nextArt`, `returnCode`, `currentUnits`, `totalUnits`, `problemDate`, `validationError`.
- Не предлагай auto-retry. При `committedChunks=0` сообщи, что изменения откатились.
- Склады обрабатываются последовательно. Следующий стартует только после `running=false` предыдущего.
- Cron после baseline выбирает server-side `NEW/DIRTY/FAILED`: ошибка могла быть исправлена менеджером без смены FAILED в снимке. `VERIFIED` и `REMOVED` не повторять; изоляцию неизвестного результата записи не обходить.

Ошибки отдельных SKU должны сохраняться подробно и не блокировать безопасные товары, если Java вернула supported warning/skipped contract. Системный неизвестный итог и ошибку rejected chunk не маскируй как предупреждение.

#### SKU campaign и расписание

Владелец WordPress-оркестрации: `lavka-price-sync/inc/accounting-price-campaign.php`; UI находится на странице «Облікові ціни ФОЛІО» во вкладке «Кампанія SKU та розклад». Кампания выполняет для каждого выбранного склада строгую последовательность:

1. `POST /snapshot/refresh` и polling `/snapshot/status` до нового `ACTIVE`.
2. Server-side выбор SKU из `folio_product_snapshot_item`: baseline — `UNVERIFIED`, `NEW`, `DIRTY`, `FAILED`; регулярный запуск — `NEW`, `DIRTY`, `FAILED`. Подтверждено кодом отбора и offline test 2026-10-06.
3. Последовательные apply-пакеты `POST /recalculate/native-range` с `skus[]`, не более 500 SKU, с polling status до terminal state.
4. Обязательный новый snapshot после последнего пакета или безопасной остановки.
5. Только затем переход к следующему складу.

Операции защищены общим `lavka_ecosystem_lock`; snapshot и native-range не должны пересекаться с другой массовой операцией Lavka. Размер первого пакета по умолчанию 100, максимальный 500; дальнейший размер ограничивается измеренным временем на SKU и остатком окна обслуживания.

Каждая автоматическая порция native-range выполняется только в однопроходном режиме:

```json
{
  "warehouseId": 5,
  "skus": ["KR-84127", "СТИ-741449R"],
  "previewOnly": false,
  "confirmApply": true,
  "applyMode": "SAFE_APPLY_ONLY"
}
```

Не смешивай `skus[]` с `fromSku/toSku` и не отправляй больше 500 SKU. После HTTP 202 сохраняй `jobId`; GET status принадлежит кампании только при совпадении `jobId`, склада, полного набора SKU, `previewOnly=false`, `confirmApply=true` и `applyMode=SAFE_APPLY_ONLY`. После timeout/409 разрешено присоединиться к уже завершившейся задаче, если всё это совпало; повторный POST запрещён. `accepted=false` в GET является нормальным.

Прогресс однопроходной порции считай только как `progressUnits/totalUnits` либо `processedSku/totalUnits`. Показывай `currentArt`, `committedChunks`, `warningCount` и процент. Не используй `procedureCurrentUnits/procedureTotalUnits`: это внутренние legacy-счётчики, и нулевой `procedureTotalUnits` для одного SKU допустим. В `SAFE_APPLY_ONLY` значение `preflightChunks=0` ожидаемо и подтверждает отсутствие отдельного rollback-preflight прохода.

- `COMPLETED` и `COMPLETED_WITH_WARNINGS` продолжают очередь. Проблемные SKU с `details.skipped=true` остаются в диагностике.
- Для порции отдельно показывай `processedSku`, подтверждённые `committedChunks` и разницу как skipped. Пропущенный SKU с `committed=false` не изменён в ФОЛІО и не получает `VERIFIED`; это не превращает безопасно завершённую порцию в ошибку склада.
- `ACCOUNTING_PRICE_DIVIDE_BY_ZERO` безопасно продолжает очередь только при структурированной диагностике Java с `skipped=true`, `committed=false` и `rollbackConfirmed=true`. Показывай базу, склад, SKU, job ID, этап, SQL `errorCode/sqlState/message`, подтверждение rollback, рекомендацию и кандидатов документов. `formulaConfirmed=false` и `documentConfirmed=false` означают, что точная формула и причинный документ не доказаны.
- Обычный `FAILED` завершает текущий склад, строит финальный snapshot и позволяет перейти к следующему складу.
- `FAILED_PARTIAL` и `OUTCOME_UNKNOWN` останавливают текущую кампанию; будущие запускаются с изоляцией только непроверенного склада до ручной проверки. Исключение разрешено только для точного верхнеуровневого Java-кода `FOLIO_LOCK_BUSY_RETRYABLE_AFTER_SNAPSHOT`, который гарантирует rollback текущего SKU и проверку всех более ранних commit. Тогда WordPress учитывает подтверждённый прогресс, ждёт 2 минуты, при наличии минимум 25 минут окна назначает retry, после ожидания проверяет резерв 15 минут и строит свежий snapshot перед выбором оставшихся SKU. Старый пакет не повторять. При недостатке времени выполнить финальный snapshot и `PAUSED_TIME_LIMIT`; недельное расписание не отключать. Не распознавать это состояние по тексту исключения или SQL. Точный контракт: `docs/api/FOLIO_ACCOUNTING_PRICE_LOCK_RETRY_BACKEND_TASK.md`.
- В старом ответе `FAILED` без `failedChunk` поля `currentArt`/`checkpointArt` являются только последним известным контекстом. Их нельзя подписывать как виновный или отклонённый SKU.
- После timeout/обрыва apply не повторяется. WordPress сначала проверяет status и принимает только доказанно совпадающий job.
- Для snapshot единственный признак реально выполняющейся задачи — `running=true` из `GET /admin/folio/accounting-prices/snapshot/status`. Значения `status=BUILDING` или `QUEUED` сами по себе не подтверждают активный процесс.
- Если начальный snapshot до запуска `native-range` завершился точным кодом `PRODUCT_SNAPSHOT_ACCOUNTING_MODE_UNSUPPORTED`, пропусти только этот склад со статусом `WAREHOUSE_SKIPPED_UNSUPPORTED_MODE`, сохрани `accountingRawCode`, `accountingMode`, `recommendation`, увеличь warning/skipped counter и продолжи следующий склад. Не менять `SCLAD_R.N_2` автоматически. Не применять это исключение к финальному snapshot после apply и не распознавать ошибку по тексту: все остальные snapshot failures остаются строгими и останавливают кампанию.
- Если `running=false` и Java вернула `status=INTERRUPTED`, `phase=RECOVERY_REQUIRED` либо оставила старый `BUILDING/QUEUED`, считай snapshot прерванным рестартом Java: освободи ecosystem lock, останови campaign ticks/polling и переведи текущую кампанию в `MANUAL_REVIEW / SNAPSHOT_INTERRUPTED`. Календарь не выключай: новый плановый запуск начинает новую кампанию со свежего snapshot, не продолжает apply по старому снимку.
- Успешно завершённый snapshot принимается при `running=false`, `status=ACTIVE`; `phase=COMPLETED` является явным подтверждением новой Java. Предыдущий активный snapshot при прерывании остаётся доступным, но прерванную кампанию автоматически по нему не продолжай.
- Безопасная остановка запрещает новый пакет, дожидается текущей операции и строит финальный snapshot.
- Исчерпание бюджета нового пакета сохраняется как `stop_reason=time_limit`: после финального снимка останавливается вся очередь, даже если wall-clock deadline ещё не наступил. История склада хранит `PARTIAL_TIME_LIMIT`/`NOT_PROCESSED_TIME_LIMIT` и `remaining_skus`; очередное недельное расписание не отключается. Источник: `accounting-price-campaign.php`, регламент: `docs/OPERATIONS_RUNBOOK.md`.
- Детальный CSV-отчёт выгружается из вкладки кампании. Он содержит результаты пакетов, skipped warnings, ошибки и `failedChunk`; формульные значения Excel экранируются.
- После Java/Flyway V14 постоянный журнал `folio_accounting_price_diagnostic` доступен из строки склада независимо от новой кампании. Обязательны фильтры `source_database + warehouse_id`; дополнительные точные фильтры — SKU, job ID, preview/apply и диапазон дат. Интерфейс и CSV читают записи по `id DESC` с keyset pagination. До V14 блок показывает понятное предупреждение, не ломая текущие campaign/snapshot отчёты.
- После финального snapshot блок «Звіт за станами знімка» раскрывает реальные товары `UNVERIFIED`, `NEW`, `DIRTY`, `FAILED` и `REMOVED` с пагинацией и отдельным CSV для выбранного состояния. Для каждого товара показываются причина состояния, ошибка, период движений, последнее наблюдение/применение и последняя зафиксированная смена состояния. `UNVERIFIED` означает присутствующий в текущем снимке SKU без подтверждённого успешного перерасчёта; `REMOVED` означает отсутствие SKU в текущем снимке после присутствия в предыдущем и само по себе не является ошибкой.
- `NEGATIVE_CHRONOLOGICAL_STOCK` показывается не только как код: интерфейс и CSV должны содержать склад, документ и дату, запись/позицию движения, начальное количество, остаток до операции, вид и количество операции, остаток после неё, дефицит и текущий физический/учётный остаток. Это позволяет найти конкретный документ ФОЛІО, который нарушил хронологию.
- Постоянный блок «Стан обробки всіх складів ФОЛІО» не зависит от выбранного текущего склада. Он объединяет Java warehouse directory, сохранённое расписание и snapshot tables, поэтому показывает также склад, который ещё ни разу не обрабатывался. Для каждого склада доступны последний snapshot, дата последнего apply, все snapshot states и переход в товары `UNVERIFIED`, `NEW`, `DIRTY`, `FAILED`, `REMOVED`.
- Последний итог и подробные issues сохраняются отдельно для каждого склада в non-autoload options `lps_accounting_price_sku_campaign_warehouse_<id>`. Новая обработка заменяет историю только своего склада. Общие действия «від'ємні залишки», «попередження» и «помилки» собирают последнюю диагностику всех складов; `COMPLETED_WITH_WARNINGS` не приравнивается к ошибке склада. Для старых кампаний, завершённых до появления постоянной истории, гарантированы snapshot states и `last_error`, но не полная структура movement/document.

Расписание выключено по умолчанию и запускает склады последовательно. Для первого массового прохода используй ручной запуск одного склада и проверь snapshots, отчёт и lock; только после этого включай подтверждённое расписание.

Параметры `campaign_initial_batch_size`, `campaign_max_batch_size`, `campaign_window_minutes` и `campaign_horizon_months` общие для ручной SKU-кампании и запуска по расписанию. Переключатель расписания, склады очереди, день и время относятся только к автоматическому запуску. Источник: `wp-content/plugins/lavka-price-sync/inc/accounting-price-campaign.php` и `inc/accounting-prices-cron.php`, проверено 2026-08-27.

Проверено локально: 2026-10-06. Историческая ошибка и `paused_reason` не блокируют будущие SKU-кампании. Ошибки завершившегося snapshot повторяются через 2 минуты в пределах окна. `FAILED_PARTIAL/OUTCOME_UNKNOWN` изолируют только затронутый склад в переносимом `pending_reviews`; остальные склады запускаются. Для снятия изоляции выбранного склада нужен ручной `reviewedCampaignId`, исходный audit сохраняется. Активные jobs не дублировать, текст deadlock не доказывает безопасность повтора финансового apply. Старые выключенные расписания не включать автоматически. Регламент восстановления и rollback с pending reviews: `docs/OPERATIONS_RUNBOOK.md`, раздел «Календарь после ошибок и ожидание блокировок».

### Медиа

Подробный workflow: `docs/MEDIA_MANAGER_GUIDE_UK.md`.

1. Сохрани XLSX текущего mismatch report.
2. Проверь suggested S3 match и attachment WordPress.
3. Выполни Folio preview; затем отдельный apply.
4. Добавь исправленные SKU в накопительную очередь.
5. Запусти targeted `/admin/media/sync`, не жди недельной полной синхронизации.
6. Для новых файлов: validation -> upload через Media Library/Media Cloud -> refresh S3 index -> Folio preview/apply -> Woo assignment.

Если объект есть только в S3, но WordPress attachment отсутствует, строку блокируй до безопасного восстановления attachment: Woo хранит attachment ID для main/gallery/thumbnails. Совпадение basename в S3 не всегда ошибка; разрешай reuse существующего attachment и не загружай дубликат.

### Импорт заказа

- `pc-order-import-export` принимает CSV/XLSX/XLS, создаёт cart или `pc-draft`.
- После import список drafts должен включать только что созданный order и кнопку загрузки в корзину.
- Export/import labels и инструкции поддерживаются через i18n.

### Баланс, должники и документы

- Баланс одного клиента доступен по short Folio name из user meta.
- Общий список должников берёт состав последнего полного снимка и более свежие индивидуальные балансы из Java до фильтрации и расчёта итогов. Status endpoint не запускает расчёт.
- При расхождениях сравни `asOfDate` списка с `balanceAsOfDate` и `calculatedAt` строки по Киеву. После сверки по всем складам перечитай выборку с прежними фильтрами. Не подставляй итоги ограниченного периода и не скрывай общее предупреждение после обновления одного клиента.
- При `BUILDING` показывай предыдущий `activeSnapshot`, если он есть, и polling 30–60 секунд.
- Refresh снимка является отдельной admin-командой и не должен стартовать второй параллельный расчёт.
- Документы клиента по умолчанию запрашивай за последний месяц; активный ledger и архивы не смешивай без поддержки Java.

### Отчёт прибыли

- Владелец: `lavka-reports`; контракт — Java `FOLIO_PROFIT_REPORT_*`.
- После клика сразу показывай процесс, disable кнопки и ошибку с raw response/reqId.
- Ручные параметры не превращай в ноль, если значение не подтверждено: пустое означает «не задано».

### Статистика товара и движения

- Владелец WordPress consumer: `lavka-price-sync/inc/product-analytics.php` и
  `assets/product-analytics.js`. Все таблицы одного ответа связывай по
  `source_database + warehouse_id + generation_id`; используй только завершённое
  поколение `ACTIVE` и schema v2 для поставщиков/regular/one-off/движений.
- Экран одного склада поддерживает server-side фильтры supplier include/exclude,
  supplier quality, остатков, regular/one-off спроса, финансов, дат и alerts, а
  также именованные наборы фильтров в user meta WordPress.
- `filter_options` возвращает поставщиков объектами `value/products/state` и
  диагностику `assignedProducts/missingProducts/distinctSuppliers`. Ошибку AJAX
  никогда не маскируй сообщением об отсутствии поставщиков. Значение поставщика
  `1` помечай как служебный код для проверки.
- Справочник поставщиков берётся из активного поколения
  `folio_product_metric_current` и не зависит от доступности таблицы фактов
  движений; ошибку движения показывай только во вкладке движений.
- Вкладка движений читает `folio_product_movement_fact` того же поколения и
  фильтруется server-side. Не повторяй классификацию Java по тексту `VID_DOC` и не
  выдавай фильтр фактов за перерасчёт агрегированных товарных метрик.
- Несколько складов в одном отчёте и группы/подгруппы/бренд не рассчитывай в PHP
  из готовых метрик. Java должна опубликовать стабильные
  справочники и агрегированный результат по `warehouseIds[]`; суммы складываются,
  а coverage, turns, GMROI, health и alerts пересчитываются сервером.
- Товарную группу/подгруппу нельзя определять по названию Woo. Отбор движения
  обязан пересчитать период из `folio_product_movement_fact` либо готовой Java
  агрегации. Точный план и минимальный контракт:
  `docs/FOLIO_PRODUCT_ANALYTICS_FILTERS_PLAN.md`.
- После миграции movement snapshot запусти новый полный refresh каждого
  участвующего склада последовательно; удалять старые поколения не нужно.
  Новые поля разрешено показывать как рассчитанные только при
  `analyticsSchemaVersion=2`.
- Общие продажи показывают фактические деньги, включая разовые заказы.
- Coverage, ликвидность, ABC/XYZ для заказа и прогноз используют только
  `REGULAR`; `ONE_OFF_ORDER` показывается отдельной колонкой/фильтром.
- Предоплата и отсрочки разрешены только как фильтр условий оплаты и не меняют
  количество или класс продажи.
- Для закупки группируй по `current_supplier`, но показывай `MISSING` и не
  подменяй им контрагента исторического прихода.
- Для schema v4 браузер передаёт ссылку на WordPress-сценарий как `id + version`
  только в proxy `v4_query`. WordPress проверяет доступ, активность и текущую
  версию сценария, не передаёт эту ссылку в Java и добавляет к успешному ответу
  `scenarioContext` с UUID, именем, версией и режимом `SAVED`, `MODIFIED` либо
  `LEGACY_CONVERTED`. При сравнении с сохранённым сценарием cursor и порядок
  значений фильтра игнорируются; устаревшая версия даёт HTTP 409
  `ANALYTICS_SCENARIO_VERSION_CONFLICT`. Полный контракт и приёмка:
  `docs/api/FOLIO_PRODUCT_ANALYTICS_FRONTEND_V4.md` и
  `docs/OPERATIONS_RUNBOOK.md` (проверено 2026-09-02).
- Capabilities для многоскладского сценария могут загружаться десятки секунд.
  Запросы должны иметь sequence guard: устаревший ответ не обновляет DOM и не
  снимает busy-state актуального запроса. На это время блокируй сценарий, склады и
  запуск отчёта, показывай spinner и понятный статус.
- Неизменённый сценарий формирует query из сохранённого профиля текущей версии, а
  не из потенциально перестроенного DOM. Построение отчёта является read-only для
  таблиц сценариев; сохранять профиль разрешено только явным действием редактора.
  Отсутствующее в новом справочнике сохранённое значение показывай явно и сохраняй,
  но никогда молча не превращай его в `ANY` (проверено 2026-09-02).
- `coverageDays` — покрытие текущего запаса регулярным спросом, а не процент дней
  присутствия товара. Подневную доступность показывай только после capability
  backend. Для группы складов считай дневное объединение `ANY eligible member`,
  не среднее процентов; физическую детализацию сохраняй. `MIN_TVRZAP=0` означает,
  что склад неприменим к stockout этого SKU. Контракт:
  `docs/api/FOLIO_PRODUCT_AVAILABILITY_BACKEND_TASK.md` (зафиксировано 2026-09-03).

## Для менеджера

- Assembly preview (production evidence + session tests, 2026-10-09): recipes can
  reference children absent from every selected active snapshot. Handle only the
  exact Java missing-SKU rejection in child loading; retain unknown child stock
  and block ancestors. Never send an empty INCLUDE or suppress root/transport
  errors. An empty batch must verify both sales and transit generations through
  capabilities. Contract: `docs/api/FOLIO_ASSEMBLY_PURCHASE.md`.

- Проверяй бизнес-результат, а не только зелёный HTTP: суммы, склад, роль/контракт, количество документов, missing stock и видимость товара.
- Перед массовой коррекцией экспортируй отчёт до изменений.
- Для ошибки сохраняй SKU, понятную причину, документ/дату/склад и reqId; не пересылай секретную конфигурацию.
- Если процесс занят, не запускать дубликат. Проверить lock/status и дождаться результата.

## Для разработчика

- Начинай с `git status` и ownership search.
- Для PHP: `php -l` изменённых файлов и существующие tests.
- Для JS: syntax/lint, AJAX success/error/timeout и loading state.
- Для i18n: POT/PO/MO и runtime locale.
- Для WP: проверка HPOS, capability, nonce, idempotency и повторного запроса.
- Для UI: desktop/mobile screenshot и отсутствие overflow/наложения.
- Для длительной операции: общий lock, poll interval, terminal statuses, unknown outcome и recovery path.

### Profit report и потеря native-range job (2026-09-05)

Источник: `lavka-reports/profit-report.js`, `inc/class-profit-report.php`,
`lavka-price-sync/inc/accounting-price-campaign.php`, Java profit DTO/контракт
после `6a9186d`. Java владеет автоматическим `masterClass`; PHP/JS не отправляют
legacy ручные МК. Default зарплаты не превращать в request override без ввода.
При `IDLE`/утрате ожидаемого job ID кампания сохраняет контекст и останавливает
apply до проверки результата; snapshot не доказывает исход COMMIT. Подробный
операторский сценарий — `docs/OPERATIONS_RUNBOOK.md`, отложенная ревизия —
`docs/KNOWN_GAPS.md`.


### Purchase scenario extension, 2026-09-12

Канон: [поправка на отсутствие и маршрут пополнения](../../../../docs/OPERATIONS_RUNBOOK.md#поправка-на-дни-отсутствия-и-маршрут-одесса--киев-опт).
Проверено по коду 2026-09-19: purchase preview запрашивает историю наличия и при
выключенной поправке спроса, чтобы показать дни наличия/отсутствия по каждой группе
в таблице и экспорте. `lps_purchase_availability` принимает только MEASURED-историю
с совпадающими code и demandWarehouseIds; неизвестная история остаётся null.
Показ истории не включает поправку спроса. Операторская трактовка — в
`docs/OPERATIONS_RUNBOOK.md`, раздел формирования заказа.

Purchase profile v2 сохраняет packRounding NONE/UP/DOWN, stockoutCorrectionEnabled,
maxDemandMultiplier и group.supplyFromGroupCode. Сначала округление штук half-down,
затем MOQ/упаковка. Java владеет согласованной с available-day mask оценкой потерь,
PHP только ограничивает её фактическими регулярными продажами × (K−1).
Не подменять оценку totalSales/availableDays. Маршрут назначения → источник
сначала резервирует плановое выбытие, затем считает закупку источника; план не
доказывает готовность физического перемещения. `group.minimumWarehouseId` выбирает
единственный источник `reserveAboveForecast`; без поля используется receivingWarehouseId.
Не суммировать MIN участников. Источник должен входить в full-analytics часть
группы и иметь подтверждённую разрешающую политику; состав продаж/истории и MAX
не меняется. Preview version 4 отклоняет сессии со старым суммированием MIN; он временный,
долговечный черновик остаётся отдельным этапом. Текущий сетевой срез реализован
в previewVersion10; не объявлять старые независимые снимки согласованными.


### Warehouse usage per scenario, 2026-09-13

Канон: [режим использования склада](../../../../docs/OPERATIONS_RUNBOOK.md#режим-использования-склада-в-сценарии).
`calculation.stockOnlyWarehouseIds` — положительные ID внутри scope; отсутствие
поля сохраняет FULL. STOCK_ONLY даёт только текущие количества, исключая склад из
продаж, политики MIN/MAX, упаковки/MOQ, финансов и маски наличия. Java capability
`features.warehouseUsage.version=1` и appliedFilters обязательны до принятия
результата; PHP purchase использует отдельные demandWarehouseIds. Не удалять такой
склад из stock scope и не включать в availability union. Проверено на production 2026-09-13 после деплоя обеих частей: рабочие сценарии
№3 v5 и №4 v3 используют stock-only 15. Пересчёт №4 подтвердил отсутствие склада
15 в спросе/истории и сохранил его текущие количества. Старые preview не переносить.

## Внутренние резервы в закупке (2026-09-20)

Уточнение владельца: все активные учитываемые счета *ПЕРЕМЕЩЕНИЕ прибавляются
к свободному остатку склада, на котором находятся их строки, независимо от получателя.
Java schema 7 выделяет эти резервы; WordPress суммирует поправку по исходным складам
группы. Не строить маршруты и не требовать дополнительную сверку сети для этой
поправки. Клиентские резервы остаются вычтенными. SourceInfo — только подпись счёта.
Отдельный существующий контроль физического транзита не изменяется. Правило применяется
к потребности, излишкам и лимиту склада приёмки. Источники: purchase-planning-model.php,
Java FolioProductMovementClassifier и docs/OPERATIONS_RUNBOOK.md («Активные счета
на внутреннее перемещение»). Новая поправка требует только обновления сайта и нового
preview v6, если Java и снимки schema 7 уже установлены.
При `Column count doesn't match value count` на публикации снимка сначала
сверяйте live/staging movement_fact и Flyway V16, а не повторяйте очередь.
Подтверждено read-only на production 20.09.2026: live имела два новых поля,
staging — нет, Java создавала schema 6. Порядок восстановления описан в
`docs/OPERATIONS_RUNBOOK.md`, идемпотентная миграция принадлежит Java.
Production recovery 21.09.2026: Java `ac629d9`, V16 success, обе таблицы имеют
34 колонки в одинаковом порядке; контрольный склад 1, generation 336, schema 7
успешно опубликован (`ACTIVE`), строки сверены с MariaDB. Сохранённое расписание
восстановлено на следующий разрешённый запуск, maintenance lock снят. После
восстановления runtime сначала один
контрольный snapshot под собственным общим lock, затем разрешённое включение
сохранённого расписания; не запускать native apply вне окна. Не переписывать
старый failed-отчёт успехом. Rollback контейнера не откатывает DDL. Источник:
`docs/OPERATIONS_RUNBOOK.md`, раздел «Восстановление production после частичной V16».

## Supplier catalogue staging

Проверено по коду 2026-09-21: `lavka-product-media-upload` содержит отдельные
`SupplierFeed` / `SupplierCatalog`. XML/Drive и ежедневный cron меняют только staging
каталога; фото проходят существующий multipart dry-run и подтверждённый upload.
Не подменять это прямой записью URL в товар или импортом цены поставщика.
Конфигурация источников требует `manage_options`; персональные URL и серверный
Drive key не переносить в Git. Точный lifecycle и ограничения — README плагина;
операторские действия — `docs/MEDIA_MANAGER_GUIDE_UK.md`.

Проверено 2026-12-17 по `SupplierCatalog` и локальному тесту WordPress с лимитом
128 МиБ. Для XLSX запрашивать только идентификаторы выбранных позиций, при
импорте обрабатывать поток частями. Искать всех владельцев этих идентификаторов
среди товаров и вариаций. Фильтр по сохранённым product_id скроет новые дубли.
Регрессионная проверка — `tests/supplier-lookup-test.php` в плагине.

Проверено 2026-09-22 по решению владельца и коду: `canonical_stem` преобразует
украинскую и русскую кириллицу посимвольно по фиксированной таблице, включая
суффиксы; `Ж→g`, `Ц→c`, `К→k`. Имена `kcm-…` подтверждены по назначенным
production media. Сохраняется исключение `РСУ→rcy` и prefix-map extension hook.
SKU не изменяется; неизвестные символы и конфликты имён остаются блокирующими.

## Ручной шаблон прибыли

Проверено по `lavka-reports/profit-manager.js` и формулам шаблона 2026-10-07: для
`ALL_TAXES_KYIV` H — ручные ячейки и сохранённые формулы владельца, I — исходные
суммы Java. Их нельзя смешивать или подменять итог API ручной формулой. Адреса
строк фиксированы для копирования: Киев 4–38, Одесса 4–31. Базовая валовая прибыль в H — сумма пяти категорий
(Киев H30, Одесса H23), затем прибавляется чистый вклад МК один раз.
I остаётся авторитетным итогом Java с поправкой на МК уже в базе. После удаления владельцем дублирующей строки
НЕРЕГУЛ отображается единственный KYIV_HOUSEHOLD; сумму и отборы берём из
снимка Java, не складываем две строки на фронте. Новое правило отбора
без соответствующей строки Java означает недоступность, не нулевую сумму.
Отборы остаются в Java; обновление frontend не меняет сохранённый расчёт.
Инструкция и ограничения ручной формулы: `docs/PROFIT_REPORT_MANAGER_RU.md`.

Проверено кодом 2026-10-09: `coldCoverageEnabled` задаёт отдельные горизонты для
BALL2=1/2 на каждом узле сборки, включая детей, до распространения дефицита.
Не делить граф на независимые прогнозы по морозоустойчивости: компонент и ребёнок
могут иметь разные классы. UNKNOWN требует проверки, если включены разные сроки.
Java graph требует envelope `ok:true` и runtime `LAVKA_TOKEN`; успешный health
не доказывает готовность рецептов. Контракт и acceptance: `docs/api/FOLIO_ASSEMBLY_PURCHASE.md`.

Purchase reporting (2026-10-15): owner column order and zero-receipt MAX semantics
are documented in `docs/api/FOLIO_ASSEMBLY_PURCHASE.md`. An already overstocked
recipient with zero replenishment must not block its procurement source.

Confirmed 2026-10-15: purchase drafts are persistent WordPress records owned by
the creating user. Open/export uses the pinned calculation, not fresh Folio reads;
only explicit new calculation refreshes source data. Accepted edits and exports
require current draft revision. See OPERATIONS_RUNBOOK saved purchase drafts.


### Signed forecast balance and supplier export, 2026-10-20

Owner: `lavka-price-sync/inc/purchase-stock-report.php` and `purchase-export.php`.
`forecastBalance` is a view derived from frozen draft inputs: local planning stock
+ allocated confirmed transit/other receipts − uncapped inventory target (forecast,
selected MIN, component demand, additional preorders). It excludes new purchases
and proposed transfers; unknown inputs stay null. Do not substitute clipped
`excessStock` or sum the shared transit pool into each group. Opening an old draft
adds this view without saving or recalculating its order. Supplier `uploaded` is
not active; export must use pinned versions, never refresh prices from today's
active head. Updated owner layout and activation recovery are documented in
`docs/OPERATIONS_RUNBOOK.md` under «Формат заказа и излишки по группам».


### Large supplier preview storage, 2026-10-20

`inc/supplier-prices.php`: keep `lps_sp_json` canonical for approval hashes;
use `lps_sp_encode_preview` only at both `preview_json` write sites (build and
activation/partial merge). All consumers use `lps_sp_decode`, which reads legacy
JSON and bounded, checksummed gzip envelopes. Do not discard raw supplier rows
or increase production DB limits as the default fix for packet overflow.
Uploading XLSX does not prove parsed preview persistence or activation. The
owner recovery flow and rollback reader requirement are in
`docs/OPERATIONS_RUNBOOK.md`, «Большой прайс остаётся “Завантажено”».


### Main-photo replacement confirmation (2026-10-22)

`lavka-product-media-upload` owns per-row keep/remove decisions after the checked
batch. `MainImageReplacement` stores server-owned Woo snapshots; `WorkflowService`
plans old-gallery changes and main replacement together before Woo assignment.
Java must support optimistic `remove_gallery` before plugin 0.5.0 deployment.
Generated replacement names preserve old objects; never bypass the operator decision,
S3 proof, shared lock or Folio preview/apply. The manager workflow is documented in
`docs/MEDIA_MANAGER_GUIDE_UK.md`; endpoint details in
`docs/api/FOLIO_PRODUCT_MEDIA_API.md`. No production writes are implied by this code.

Confirmed by code and owner decisions 2026-10-22: `lavka-price-sync` manager operations use `/admin/folio/manager/*`, only Paint_Ua. Four card operations use preview/apply with shared locks; BASE and assembly return results without creating Folio invoices. Description inserts missing keys then updates; assembly sums component costs by owner decision. Full technical assembly input is implemented; simplified manager columns and reference comparison are pending. Operator/source-of-truth: `docs/FOLIO_MANAGER_OPERATIONS.md`; Java API contract of the same name. Production not deployed.

Folio assembly UI (2026-10-24): `lps-folio-assembly` is a separate Lavka Folio submenu, with fixed ASSEMBLY input and calculation/export controls. `lps-folio-manager` retains five card/selection operations; filter shared history by operation without migrating records. Future Folio invoice generation belongs to the assembly screen but is not implemented or authorized by this navigation change. Java calculation and Paint_Ua-only scope are unchanged. See `docs/FOLIO_MANAGER_OPERATIONS.md`.

Nova Poshta history (live read-only evidence, 2026-10-25): `InternetDocument.getDocumentList`
rejects a single range over three months even when pagination is enabled. The owner
is `paint-nova-poshta-multishipping/src/Registry`: 0.10.1 walks calendar months and
pages, preserving the selected overall range. An empty page ends one month, not
the whole import unless it is the last window. 0.10.0 requires manual monthly
selection. Do not infer incoming/history completeness from a successful empty
response. Canonical contract: `docs/api/NOVA_POSHTA_SHIPMENT_CONTRACT.md`; manager
steps: `docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-registry`.

NP Folio selectors (code/local checks, 2026-10-25): `Registry/Catalog.php` reuses
the customer partner directory, mailing warehouse directory and existing customer
documents/receipt catalogue APIs. Never infer a supplier from a receipt list:
it has no supplier identity. Warehouse filtering follows customer pagination, so
an empty filtered page is not completion. Selection fills preview fields only;
retain persisted-partner/revision checks, explicit link confirmation and account
before expense. No Java change or Folio write is needed for 0.10.3. Manager steps:
`docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-registry`; technical scope: NP README.

Classification handoff 0.10.4 (local code/browser, 2026-10-25): mirror the pending
partner for display, but enable document reads only after explicit classification
save returns the accepted snapshot/revision. Refresh all record forms without
discarding warehouse/date filters. Never turn partner selection or document reads
into an implicit write. Ignore late preview responses after classification changes.

NP→Woo links 0.10.5 (local code/tests, 2026-10-25): registry associations use Woo
CRUD reads and `WOO_ORDER` / `woo_order` in existing link/audit tables. Keep the
Woo/blog identity namespace separate from Paint_Ua. Confirm a fresh order snapshot
and registry revision; never convert these links into Woo shipment creation,
order/meta/status writes, payment evidence or automatic Folio matches. Multiple
orders/TTNs are allowed; do not sum parent/child totals as separate sales.
0.10.6 (2026-10-26, local code/tests): the Woo comment is optional; actor/time and
explicit confirmation remain. Show saved Woo Folio headers separately from saved
shipment classification/active confirmed Folio links. Never treat an unsaved
picker selection or saved carrier response as a document association. Older Woo
snapshots without captured Folio data mean unknown, not no documents. Manager
steps: `docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-registry`; contract: NP README.


NP expense rule superseded by owner 2026-10-26 (0.10.7): EXPENSE alone suffices;
ACCOUNT and Woo are optional. Do not restore the old account-first UI/server guard.
The read-only Java expense-basis endpoint matches exact partner/number/suffix/date
across active/archive headers; only a unique match enters a manager-confirmed atomic
link bundle. Unavailable/ambiguous/missing matches allow expense alone. Never infer
Woo order identity from suffix Woo, nor restore/mutate an archived account. Archive
identity is separate from active IDs. See NP README and manager guide #np-registry.

NP grouped Folio picker 0.10.8 (local code/tests, 2026-10-26): multiple warehouse
checkboxes and operation substring scope the read-only list before Java pagination.
Keep selections across pages, invalidate on changed filters/classification. Re-read
every selected header; max 20 links per explicit preview/atomic confirmation.
Internal transfers use EXPENSE/other; no account/Woo requirement or inferred sale.
Receipt lists remain supplier-unverified and cannot filter by operation. Human
steps and deployment boundary: docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-registry.

NP values/package evidence 0.10.9 (2026-10-26, code/tests and read-only inspection):
Folio link snapshots preserve full-document UAH header/goods/accounting amounts with
read time and missing-line counts. Cost comes from the authenticated manager values
route; never expose it through the customer DTO/proxy or derive it from NP declared
cost. Same-document refresh requires preview/confirmation and retains audit. These
are not per-TTN allocations; account/expense, repeated TTNs and internal transfers
must not become duplicate sales. NP OptionsSeat and our creation request already
persist per-place kg/cm data; show source-separated facts, never guessed dimensions.
See NP README 0.10.9 and manager guide #np-registry for workflow/deployment limits.

### Registry link refresh date contract — verified 2026-10-26

NP registry `/values` reads can return Java LocalDate as `[year, month, day]`;
normalize and validate it before exact document identity matching. A refresh
with unavailable/mismatching values must not replace existing evidence.
Link correction is audited revocation plus normal selection/confirmation; it
never deletes or edits Folio documents. Sources: `DocumentValues.php`,
`Service::run(refresh_link_preview)`, `Store::unlink`, read-only production check.
Operator steps remain in `docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-registry`.

### Expense account proposals — verified 2026-10-26

Prefer Folio header NUMSCHETPL + SCH_DATE; use OSNOVANIE only when both are absent.
They are editable account/tax-invoice references, not a parent document ID.
Incomplete/conflicting references never select an account automatically. Search
active/archive by exact number/suffix/date/partner; confirm the proposal separately
from the expense. Checkbox keys are validated against the immutable registry preview.
Sources: FolioExpenseBasisService/Dao, captured column schema, Структура7.doc
NUMSCHETPL/SCH_DATE descriptions; manager steps in the NP registry guide.

## Последний сохранённый результат прибыли (31.10.2026)

Решение владельца: просмотр месяца/диапазона по умолчанию выбирает последний
COMPLETED/PROVISIONAL с отчётом. Выбор принадлежит Java; PHP/JS используют
вернувшиеся revisionId/totals, а не подменяют ID или складывают суммы сами.
FAILED/RUNNING — отдельная последняя попытка, publishedRevisionId — отдельный
признак публикации, не критерий текущего просмотра. Явные исторические версии,
предупреждения и зафиксированные ID экспорта/сравнения сохраняются. Деплой Java
и фронта проверяется отдельно от тестов; GET не изменяет историю или ФОЛИО.
Канон: [сохранённая прибыль](../../../../docs/api/FOLIO_PROFIT_SAVED_REPORTS_FRONTEND.md).

Folio assembly input (owner/manager instruction 2026-11-04): parent mode supplies ARTIC_roditel/KOL_rod_razob; child mode supplies ARTIC_rebenok/kol_reb_pol. WordPress expands fresh Access defaults (other article NULL, other numeric fields 0 including SLOG), then calls the unchanged six-column ASSEMBLY Java contract. Do not force SLOG=1 for child mode; macro step 13 classifies by recipe. IMPORT_DBF concatenates columns ARTIC/KOL_R/PRICE from outputs 18/9/91 without aggregation; preserve technical sheets/history. Actual DBF generation and invoice creation remain outside this change. Canonical manager instructions and remaining Access comparison: `docs/FOLIO_MANAGER_OPERATIONS.md`.

### Registry completeness and date sorting — verified 2026-11-06

Registry listing uses carrier/document calendar dates before pagination, not import
IDs. Read chunks remain bounded; full filtered scan is required without a persisted
date index. Reconcile checks supplied unique TTNs against all saved directions and
never imports/changes classification or links. Cabinet outgoing/incoming coverage
cannot be inferred from getDocumentList completion or matching aggregate counts.
Evidence: Store::listing/reconcile, isolated fixtures, production cabinet/preview
and import coverage UI. Operator steps: docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-registry.

NP discovery limitation — verified 2026-11-06: live page 1/full-list/general-model
queries for the same November range returned one record; page 2 was empty, while
the cabinet showed more. Do not prescribe another deploy/reimport as a coverage
fix. 0.10.13 reads an explicit list of up to 100 known incoming/outgoing TTNs via
tracking, with all-or-nothing preview and the existing explicit confirmation.
This does not discover unknown numbers or prove full event history. Current
contract/evidence: docs/api/NOVA_POSHTA_SHIPMENT_CONTRACT.md; operator workflow:
docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-registry.

Date-range traversal — 0.10.14: the manager UI reads all monthly API pages before
one confirmation. Do not instruct managers to save every empty page manually.
Resume replays the last server-owned step after a lost response; no business
imports occur until the entire range is read. Confirm uses the existing lock and
atomic idempotent apply. This improves traversal only and does not resolve the
November discovery limitation above. Keep `account_document_list_only` coverage.
No schema/Java migration; manager guide and plugin README own limits and steps.

Tracking summary contract — verified 2026-11-06: DocumentCost is delivery,
AnnouncedPrice is declared value, DateCreated uses dd-mm-yyyy. Do not reuse
getDocumentList Cost/CostOnSite mapping for tracking. All 12 checked November
TTNs were already saved; the old date parser hid them at the end of the list.
Check registry presence before prescribing reimport; 0.10.15 fixes display only.
