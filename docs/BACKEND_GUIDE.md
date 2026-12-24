# Backend Lavka / KREUL

## Актуальность отчёта должников ФОЛІО

Изменение от 17.12.2026 проверено локально на тестовых данных. В
`pc-folio-customer-balance` список и XLSX получают из Java
`GET /admin/folio/customer-debtors` дату полного снимка `asOfDate`,
а для каждой строки — `calculatedAt` (время Киева) и `balanceAsOfDate`
(дата баланса). PHP добавляет `businessDate` в часовом поясе `Europe/Kyiv`.
Старый снимок и старые строки отмечаются независимо. Для существующих клиентов
Java учитывает более свежие индивидуальные итоги до фильтрации и пагинации.
См. `docs/api/FOLIO_CUSTOMER_BALANCE_API.md` в Java-проекте.

Успешная сверка менеджера без предупреждений об обновлении баланса меняет
только метку времени `pc-folio-debtors-changed` в localStorage. Другие вкладки
этого сайта перечитывают уже открытый отчёт с применёнными фильтрами через
обычный AJAX с проверкой доступа и nonce. Данные клиентов в событие не попадают.
Полный перерасчёт запускается отдельно. См. [порядок проверки](OPERATIONS_RUNBOOK.md#актуальность-баланса-каждого-должника).

## Адреса доставки Новой почты · 0.16.0

Изменение от 15.12.2026 проверено локально. `Checkout/AddressBook` выводит общую
книгу в кабинете Woo, в классическом checkout, при подтверждении PCOE, в формах
менеджера и в подготовке отправки. `Infrastructure/DeliveryAddresses` хранит
до 50 записей и один необязательный основной адрес в `_pnpm_delivery_addresses`
пользователя WordPress. Сопоставление по общему контрагенту ФОЛІО недопустимо.
Для изменения нужны вход и nonce действия `pnpm_address_book`, привязанный к
владельцу и режиму. Менеджер проходит проверку `manage_woocommerce` и
`ManagerWorkspace::customer`. При записи сверяется ревизия под блокировкой
на владельца. Служебные адреса с комментариями менеджера остаются отдельными.

Checkout, новый черновик, импорт и быстрое оформление получают запись по ID и
ревизии, сверяют пункт по справочнику и фиксируют получателя в полях доставки
Woo и `_pnpm_recipient`. При разделении по складам
`pc_folio_copy_order_customer_data` переносит этот снимок в дочерние заказы.
Платёжные данные и согласованные ранее отправления не меняются. В подтверждении
клиента и подготовке ТТН выбор заполняет форму и сбрасывает предыдущую проверку.
Сохраняются штатные проверки тарифа, перевозчика и согласия на создание ТТН.

См. [инструкцию клиента](WHOLESALE_CUSTOMER_GUIDE_UK.md#np-address-book) и
[подготовку отправки](MANAGER_CUSTOMER_GUIDE_UK.md#np-preparation).

## Отправки по счетам ФОЛІО

В плагине НП AccountPanel разделяет общую и служебную книги. AccountDispatch
проверяет счета или расходные через Catalog и Folio. StoreTransfer резервирует
документы и создаёт отправление с источником folio_account. Реестр сохраняет
исходящую продажу и связи sale_account или sale_expense. Курьер вызывается отдельно.

С 0.21.0 доступен [наложенный платёж по документам ФОЛІО](api/NOVA_POSHTA_SHIPMENT_CONTRACT.md#folio-cod).
CashOnDelivery проверяет сумму и формирует параметры одной услуги для всей ТТН.
Стоимость берётся из действующих документов. Сумма из Woo не используется.
Оплата и создание ТТН остаются отдельными операциями.
`AccountDrafts` хранит до 100 общих черновиков в опции `pnpm_folio_dispatch_drafts`
без автозагрузки. Они содержат персональные данные. Доступ ограничен правами
на отправления и управление WooCommerce, а также текущей связью клиента с ФОЛІО.
Сохранение не резервирует счета. Версия черновика проверяется при записи,
удалении и перед резервированием под общей блокировкой курьера. Для создания ТТН
нужны свежая проверка и отдельное подтверждение. После фиксации `np_created`
сайт удаляет использованную версию. При неопределённом результате сверяйте историю
и кабинет НП, даже если в списке осталась черновая запись.
[Контракт](api/NOVA_POSHTA_SHIPMENT_CONTRACT.md) и
[хранение данных](../wp-content/plugins/paint-nova-poshta-multishipping/README.md).

Для перемещений `TransferInvoices` принимает `document_type` со значениями
`EXPENSE` (по умолчанию) и `ACCOUNT` (схема v3). Оба варианта ограничены
операциями перемещения для текущего контрагента и складов отправителя.
Счета резервируются в `pnpm_courier_account_documents` с `customer_id=0`,
накладные в `pnpm_courier_transfer_documents`. Источник `store_transfer`,
направление `internal`, назначение `transfer` и роль `other` сохраняются.
При однозначном ответе `basis-account` проверяется занятость ID исходного счёта.
При отсутствии связи направление и предыдущие ТТН проверяет менеджер.

## Плановый обмен продажных цен

`lavka-price-sync/inc/price-job.php` хранит подтверждённое смещение, ID строки
журнала и счётчики в `lps_price_sync_job`, неизменные SKU в `lps_price_sync_skus`
(без автозагрузки). Для каждого вызова нужен собственный токен общего lock.
До обращения к Java сохраняется номер попытки. Вызов запрашивает до пяти
страниц по 50–500 SKU; после каждых 50 записей проверяет мягкий бюджет 12 с.
На границе страницы или при исчерпании бюджета сохраняется прогресс. Если
процесс оборвался раньше, непроверенная часть снова запрашивается из ФОЛИО,
а абсолютные значения записываются без повторного учёта в итогах.
[Проверка и откат](OPERATIONS_RUNBOOK.md#автоматическое-продолжение-обмена-продажных-цен).

## Полный обмен остатков

В `lavka-sync/inc/full-stock-job.php` плановый запуск сохраняет ID и прогресс
в `lavka_full_stock_job`, а неизменный список SKU в `lavka_full_stock_skus`
(обе опции без автозагрузки). Количества в очереди не сохраняются. Продолжение
планируется до запроса к Java. За один вызов берётся общий lock на срок до пяти
минут; после пяти страниц по максимум 200 SKU или по достижении 12 секунд
новая страница в этом вызове не начинается. Это бюджет между страницами, не
гарантия времени отдельного запроса. Прогресс сдвигается только после обработки
страницы либо явного учёта её ошибки. Журнал не используется вместо курсора.
Проверка результата и откат: [регламент](OPERATIONS_RUNBOOK.md#автоматическое-продолжение-полного-обмена-остатков).

## Вес и габариты карточки ФОЛИО

Полный обмен получает массу в граммах и длину, ширину, высоту в миллиметрах.
При записи товара Lavka Total Sync переводит их в единицы магазина. Например,
66 г → 0,066 кг, 45 × 45 × 70 мм → 4,5 × 4,5 × 7 см. Ноль означает, что измерение
не задано; отсутствующее поле не перезаписывает значение в Woo. Литраж, единица
продажи и текст фасовки не служат источником веса. Глобальные настройки не меняются.

Порядок выпуска вне активного полного обмена: сначала
`paint-nova-poshta-multishipping` 0.11.8 и `lavka-total-sync` 0.2.1, затем Java.
Новая почта читает сохранённую единицу `_lts_weight_unit` у обработанных товаров,
а для остальных сохраняет прежний режим. Значения не нужно делить вручную.
После выпуска проверить штатный полный проход с начала и его итог в журнале:
смена контрольной суммы обновляет карточки с измерениями, но сам деплой их не меняет.
При последующем изменении единиц Woo нужен согласованный повторный пересчёт из
ФОЛИО; не отключать поддержку смешанного каталога у доставки до его завершения.

## Ассортиментный отчёт в кабинетах WooCommerce

Факты отгрузок и возвратов в активных поколениях Paint_Ua дополняет защищённый запрос Java `POST /admin/folio/assortment/supplement` по действующим документам остальных складов. Для результата нужны оба источника. PHP сводит количества на пару контрагент/артикул до отбора и показывает фактические границы периода. Порядок обновления — сначала Java, затем WordPress. Миграция БД и перестроение снимков не требуются. [Расчёт и действия пользователя](CUSTOMER_RECOMMENDATIONS_PLAN.md).

## Ветки групп в аналитике

С 2026-10-17 `lavka-price-sync/inc/analytics-conditions.php` сохраняет и проверяет
`productFilters.groupBranches`; общий UI `assets/analytics-conditions.js`
используется аналитикой и редактором сценариев. Java владеет деревом реальных
путей и SQL-предикатом, PHP проверяет feature version и echo применённых веток.
Пересчёт snapshot schema v7 не требуется. UI, совместимость старых сценариев,
порядок деплоя и проверки: [операционный регламент](OPERATIONS_RUNBOOK.md#дерево-товарных-групп-и-набор-условий).

## Оптовое списание с одного склада

В `pc-cart-guard.php` ноль из `pc_build_alloc_plan` для оптового `single`
окончателен. Строка остаётся в сумме с последним подтверждённым
количеством и пустым `pc_alloc_plan`. Ответ `pc_cart_update_item`
с `warehouse_unavailable` возвращает сохранённое количество. Сервер заново
проверяет корзину через `woocommerce_check_cart_items`. См.
[регрессию склада](CART_LAYOUT_QA.md#single-warehouse).

## Восстановление пересчёта классической корзины

Код в `wp-content/mu-plugins/pc-cart-guard.php` задаёт абсолютное количество
через `pc_cart_update_item`. При ответе WordPress 403 с телом `-1` до изменения
товара браузер запрашивает `pc_cart_refresh_nonce` для своей сессии. Этот
обработчик доступен гостям и авторизованным покупателям через AJAX с того же
источника. Он сверяет ключ строки и подтверждённое количество. При расхождении
возвращает 409. В ответе при успехе только новый nonce для обновления строки.
Проверка nonce и складских ограничений при записи остаётся обязательной.
[Проверка и выпуск](CART_LAYOUT_QA.md#cart-recovery).

## Список ожидания клиентов — первый этап

Список включён как production-пилот 2026-09-12. Фоновый email включён
для этого пилота 2026-09-13; WordPress/MariaDB тесты пройдены, production-транспорт
принял одно явно тестовое письмо. Это не подтверждение доставки во входящие.
Владелец — `pc-order-import-export`: `Waitlist`, `WaitlistStore`, `WaitlistModel`, `WaitlistMail`.
Это новый интерфейс; ранее существовавший список ожидания не подтверждался и,
по уточнению владельца, не был реализован. Наличие общее для клиентов; режим
распределения склада влияет на действие с корзиной, а не на принадлежность stock.

Woo хранит явные запросы и согласие на отслеживание, показывает уведомления в
кабинете. Новая таблица состояния создаётся только явным включением менеджером;
контракт, ограничения, тесты и rollback — в
[README плагина](../wp-content/plugins/pc-order-import-export/README.md#customer-waiting-list--stage-1).
При обработке отслеживаемого черновика HPOS-совместимые order meta сохраняют
исходные строки и отдельный результат добавления. `cart_added` не означает продажу.

ФОЛИО расходная накладная остаётся основным будущим источником потребления клиента.
Email использует отдельное согласие, CAS-журнал перед отправкой и фоновый
опрос общего наличия; неизвестный исход не повторяется автоматически.
Автоматическое погашение по покупкам и статистические рекомендации ещё не реализованы. План и предложения по Java-проекциям —
[план клиентских рекомендаций](CUSTOMER_RECOMMENDATIONS_PLAN.md).


Это единая точка входа для разработчика и администратора бэкенда. Документ связывает
WordPress/PHP, Java API, MariaDB, ФОЛИО/MS SQL, Docker и внешние сервисы, но не
дублирует точные API-контракты и длинные операционные процедуры.

Проверено по WordPress- и Java-репозиториям, проектным skills и поддерживаемым
runbook: 2026-08-29.

## Что в проекте считается бэкендом

Поиск каталога и подсказки используют общий поиск точных кодов в
`psu-search-filters.php`. В объектном кэше на 120 секунд остаются только
кандидаты из метаданных. Публикация, видимость, фильтры, цены и склады
проверяются заново. [Замеры и отдельная проверка индекса](OPERATIONS_RUNBOOK.md#catalog-search-1218)
не требуют автоматического изменения схемы. С версии 0.7.0 отчёт витрины
различает тип ошибки и код скрипта по закрытому справочнику.

Плагин `lavka-customer-analytics` ведёт агрегированные показатели витрины в GA4
по согласию и читает статусы исходных заказов через Woo CRUD. Локальный журнал
`lca_issues` требует дополнительного согласия. Его записи остаются в магазине.
С 0.17.0 технические результаты классической кассы записываются при завершении
PHP в `lca_health` по дням без связи с заказом. В отдельном запросе чтения
очереди `lca_events` одна транзакция InnoDB сохраняет квитанцию и разрешённые
наблюдения. [Границы измерений](CUSTOMER_ANALYTICS.md#supervisor-checkout)
и [миграция](OPERATIONS_RUNBOOK.md#lca-017) описаны отдельно.
В версии 0.6.0 переключатель `paint-core` сравнивает настройки до и после
сохранения, а `pc-cart-guard` подтверждает удаление выделенной строки.
Аналитика использует только признаки изменения. Административная сводка
группирует события по попытке и затем считает уникальные аккаунты.
Правила связи с заказами, статусы выпуска, очистка и откат описаны в
[инструкции по аналитике покупателей](CUSTOMER_ANALYTICS.md).

```text
Browser / Woo admin
        |
        v
WordPress + WooCommerce
  |-- собственные PHP plugins и MU-plugins
  |-- MariaDB: сайт, HPOS, options, logs, idempotency, projections
  |-- Media Library -> Media Cloud -> OVH/S3
  |
  +-- server-side proxy/AJAX/REST
              |
              v
       Spring Boot Java API
          |             |
          |             +-> WordPress MariaDB / Flyway projections
          +----------------> ФОЛИО / legacy MS SQL через jTDS
```

Отдельный инфраструктурный путь ФОЛИО:

```text
OVH service -> physical host -> hypervisor -> Windows VM
            -> MSSQL runtime -> Paint_Ua/Paint_Rus -> Java clients
```

Frontend не обращается напрямую к MSSQL или MariaDB. PHP не должен повторять
финансовые расчёты и классификацию документов, уже выполненные Java/ФОЛИО.

## Репозитории и владельцы

Выдача документов ФОЛІО (2026-12-14) принадлежит MU-плагину
`pc-folio-customer-balance`. `inc/customer-invoice.php` проверяет документ и
формирует Excel, `inc/expense-pdf.php` формирует PDF через Dompdf,
`inc/document-delivery.php` ведёт историю отправок. Менеджер входит через
`PCOE ManagerWorkspace::ajax` с проверкой прав, выбранного клиента и двух nonce.
Клиент использует только свою учётную запись. Проверка при выдаче повторно
читает документ через существующий Java API без записи в ФОЛІО. Экспорт
накладной не использует банковских реквизитов. [Эксплуатация и хранение](OPERATIONS_RUNBOOK.md#folio-copy-mail).

С 18.12.2026 менеджер может сформировать один платёжный XLSX по нескольким
расходным накладным. В `inc/combined-invoice.php` выборка из 2–20 EXPENSE проходит
через `pc_folio_customer_invoice` только в контексте менеджера. При предварительной
проверке и выдаче сервер читает каждую накладную по привязке клиента, сверяет
плательщика, суммы и строки. Для любого клиента одиночный и сводный счёт,
а также подтверждение с реквизитами берут выбранного получателя из
`pc_folio_wholesale_recipients` через `inc/wholesale-recipients.php`.
Код `inc/wholesale-admin.php` сохраняет весь список с одним основным получателем
под блокировкой с проверкой версии. У WooCommerce отдельный источник BACS.
Повторная проверка учитывает изменения документов, реквизитов и email профиля.
Предпросмотр и первый лист XLSX используют общий список товаров. Количества
и суммы складываются для совпадающих непустых артикулов с одинаковыми названием
и ценой. Для сверки второй лист сохраняет исходные строки. История привязана
к набору документов независимо от порядка их выбора. См.
[порядок проверки](OPERATIONS_RUNBOOK.md#один-счёт-на-оплату-нескольких-отгрузок).

Банковский QR (2026-11-14, код, без production deploy) принадлежит
`pc-folio-customer-balance/inc/bacs-qr.php`. Переиспользует подтверждённый Woo
BACS recipient, HPOS CRUD и приватные Woo order pages; ничего не записывает.
Payload НБУ 002 формируется в PHP, изображение — локальным JS с коррекцией Q
(M для длинного содержимого),
версией символа 10–17 и знаком гривны. Не использовать сторонний QR image API
и не превращать переход по ссылке в подтверждение оплаты/событие WFP.
Ограничения и выпуск: [инструкция менеджера](MANAGER_CUSTOMER_GUIDE_UK.md#payment-recipient).
Изолированный регресс: `php wp-content/mu-plugins/pc-folio-customer-balance/tests/bacs-qr.php`.
Browser/decode регресс: `node wp-content/mu-plugins/pc-folio-customer-balance/tests/bacs-qr-ui.cjs`
(Playwright, Chrome/Chromium, Python с Pillow и zxing-cpp; пути можно передать
через `CHROME_BIN`, `PHP_BIN`, `PYTHON_BIN`). Проверяет обычный и максимальный
payload на desktop/390px/320px, декодирование с гривной, отсутствие сети и
fallback без JS. На 14.11.2026 прошли 48 PHP-проверок и 6 декодирований;
это не проверка банковского приложения или полного Woo checkout.

| Область | Репозиторий/компонент | Владелец знания |
|---|---|---|
| WordPress, WooCommerce, PHP plugins, theme, proxy и deploy сайта | WordPress repository | `$lavka-woo` |
| Java controllers, DTO, services, DAO, Flyway и API contracts | `kreul_com_ua` | `$build-java-docker-runtime` для runtime; `$work-with-folio-mssql` для Folio-кода |
| ФОЛИО tables, procedures, documents и accounting semantics | Paint_Ua/Paint_Rus | live schema + `$work-with-folio-mssql` |
| Java image, Compose, env, health, deploy/rollback | `kreul_com_ua` | `$build-java-docker-runtime` |
| Host, VM, services, disks, MSSQL runtime | server layer | `$server-lavka` |
| OVH contracts, DNS, network/vRack и S3 policy | OVH provider layer | `$manage-ovh-infrastructure` |
| Media attachment/object/reconcile | WordPress + Java + OVH/S3 | `$image-in-woo`, provider changes отдельно |

MariaDB и ФОЛИО/MS SQL не имеют общей транзакции. Сквозной процесс обязан иметь
idempotency key, наблюдаемый terminal status и план восстановления после частичного
успеха.

## Карта исходного кода

### WordPress/PHP

Единый поиск каталога соединяет MU `psu-search-filters.php` (форма, категория и
ограничения основного запроса) с `paint-shop-ux/inc/catalog-search.php`
(read-only admin-AJAX подсказки Relevanssi). Фото и наличие берутся из Woo;
персональная цена рассчитывается в текущей сессии без общего кэша ответа.
Подсказки не обращаются к Java и не меняют корзину. Проверено локально 2026-09-24;
контракт, тесты и границы поставки — в [README владельца](../wp-content/plugins/paint-shop-ux/README.md).

Меню категорий каталога принадлежит `paint-shop-ux`: собственный виджет
«Категорії Лавки» хранит настройки независимо от WPB и читает ветки `product_cat`
через публичный GET endpoint без Java. До явного переноса сохранён адаптер старого
WPB widget. Перенос с резервной копией выполняется в **Вигляд → Категорії Лавки**;
WPB автоматически не отключается. Кэш, границы поддержки, проверка и откат описаны
в [README владельца](../wp-content/plugins/paint-shop-ux/README.md).

Версия меню 1.3.1 отделяет канонические URL общего кэша от quick-order
контекста. Владелец rewrite — MU `PCQO_Category_Links`; тема не дублирует его.
Видимость товара передаётся по цепочке ФОЛИО `DEPARTAM` → Java
`SyncServiceImpl` → WooCommerce `catalog_visibility`. Оба исключения из
каталога и поиска означают `hidden`. В `paint-shop-ux/inc/hidden-products.php`
публичная карточка такого товара получает 404 и `noindex`. Изменения связей
`product_visibility` и архивной ветки отслеживает `inc/archive-sitemap.php`.
Один фильтр исключает скрытые и архивные товары из подсчёта и выборки XML
Rank Math до пагинации с дополнительной сортировкой по ID.
[Проверка карт и управление кешем](OPERATIONS_RUNBOOK.md#архив-в-xml-rank-math).

Устаревшие ссылки каталога обрабатывает Paint Shop UX в `inc/catalog-recovery.php`
после того, как WordPress установил 404. Точная таблица маршрутов отделена от
проверки текущей видимости. Карточка без замены сохраняет статус и открывает
форму поиска по товарам. [Проверка и откат](OPERATIONS_RUNBOOK.md#старые-ссылки-каталога--paint-shop-ux-198).

Размер страницы каталога принадлежит `psu-force-per-page.php`: стабильный выбор
`pp`/`per_page`, одинаковые ограничения обоих query-полей и отсутствие viewport
reload. Переключатель Paint Shop UX и форма `psu-search-filters.php` используют
этот контракт. После deploy владельцем production smoke 2026-09-17 подтвердил
native widget 1.3.1, отключённый WPB, обычные гостевые ссылки и отсутствие прежнего
reload-скрипта; границы проверки — в [отчёте меню](CATEGORY_MENU_LOCAL_VERIFICATION_2026-09-15.md).

Локальная 1.3.2 добавляет `paint-shop-ux/inc/slw-assets.php`: узкий compatibility
layer для frontend URL Stock Locations. Версия ресурса зависит от версии SLW и
содержимого файла, а динамические складские данные и зависимости не меняются.
Серверные cache headers остаются вне этого модуля. Список handles, fallback,
проверка и точечный откат — в [README владельца](../wp-content/plugins/paint-shop-ux/README.md).

Оплата при получении в классическом checkout: адаптер PSU
`inc/checkout-cod.php` ограничивает штатный Woo `cod` одной допустимой посылкой НП.
Выбор сохраняет Woo CRUD; подтверждение суммы и создание ТТН принадлежат
менеджерскому модулю НП. Адаптер не включает gateway настройкой и не подтверждает
платёж. Требования совместного выпуска, проверки и откат —
[README PSU](../wp-content/plugins/paint-shop-ux/README.md#включение-и-проверка).

- `wp-content/plugins/` — обычные собственные плагины с activation lifecycle.
- `wp-content/mu-plugins/` — автоматически загружаемые integration/guard modules.
- `wp-content/deploy_plugins.list` — allow-list обычных собственных plugins для deploy.
- `wp-content/deploy_safe.sh` — выпуск WordPress-кода. [Установка PDF и Excel и восстановление после сбоя Composer](BOOTSTRAP_AND_RECOVERY.md#folio-export-libraries).
- `wp-config.php`, `wp-config.common.php` — отслеживаемая несекретная логика.
- `wp-config.local.php`, `wp-config.production.php` — ignored environment config.

Точный владелец каждой функции перечислен в [SYSTEM_OVERVIEW.md](SYSTEM_OVERVIEW.md)
и `.agents/skills/lavka-woo/references/plugins.md`.

### Java

- `controller/` — HTTP routes и transport-level validation.
- `dto/` — request/response contract.
- `service/` и `service/folio/` — orchestration и бизнес-инварианты.
- `dao/folio/` — legacy MSSQL/Folio access.
- `dao/wp/` — WordPress MariaDB projections и idempotency.
- `config/` и `property/` — data sources, binding, feature/write flags.
- `src/main/resources/db/wp/migration/` — Flyway migrations только для MariaDB.
- `docs/api/` — точные Java contracts; `docs/business/` — подтверждённые правила.
- `.agents/skills/work-with-folio-mssql/` — legacy compatibility и безопасная работа
  с Paint_Ua/Paint_Rus.

## Товарная аналитика: карта реализации

[Помесячные вложения по складам](FOLIO_PRODUCT_ANALYTICS_FILTERS_PLAN.md#помесячные-вложения-по-складам) читают текущую классификацию SKU и месячные экономические показатели выбранных складов в одной транзакции MariaDB. Отчёт читает доступные сценарии аналитики. Условия по уровням групп сопоставляются по кодам ФОЛИО, ветки сопоставляются по пути каталога. В режиме `catalogueScope=scenario` (по умолчанию) местные ветки уточняют сохранённые ограничения. В режиме `catalogueScope=custom` действуют только местные ветки, а пустой список открывает все группы. Режим не меняет поставщика, склады, период и учёт разовых продаж. Сценарий не перезаписывается. Экспорт XLSX получает показанные агрегаты с проверкой прав и привязанного к результату nonce, без повторного чтения снимков.

Для разовых продаж сначала развернуть Java с `features.oneOffSales.version=1`, затем WordPress. Дополнительная миграция и перестроение снимков не требуются. Параметр `calculation.oneOffSales` (`INCLUDE` / `EXCLUDE`) подтверждается в `appliedFilters.calculation` для каждой страницы. Без параметра действуют обычные фильтры. В заказе значение для нового расчёта берётся из `purchasePlanning.includeOneOffSales` или ответа перед запуском. Сумма `regularSoldUnits` и `oneOffSoldUnits` применяется только при включении. Помесячный отчёт использует опубликованные `sales_revenue` и `gross_profit` либо их версии с префиксом `regular_`.

Проверено: 2026-09-10, локальные исходники WordPress и Java; production не проверялся.
Доменный владелец — `$folio-inventory-profit-planning`; WordPress сопровождает
`$lavka-woo`, Java/ФОЛІО — `$work-with-folio-mssql`, документы —
`$lavka-project-documentation`.

| Область | Владелец кода | Подтверждённая реализация и граница |
|---|---|---|
| Лавка: сценарії аналітики | `lavka-price-sync/inc/analytics-scenarios.php`, `assets/analytics-scenarios-v4.js` | Имена, версии, таблица ревизий, архивирование, проверка конфликта версии; профиль v4 допускает наличие v5 и параметры purchase preview |
| Лавка: товарна аналітика | `lavka-price-sync/inc/product-analytics.php`, `assets/product-analytics-v4.js` | Несколько складов, товар/движения, поддержанные include/exclude, серверные итоги, cursor; неподтверждённые измерения определяются capabilities |
| Наличие и группы | `lavka-price-sync/inc/product-availability.php`; Java `FolioAvailabilityOptions`, `FolioProductAvailabilityHistory`, analytics service/DAO | Дни и проценты отсутствия, MIN=0, статусы качества; объединение по дням рассчитывает Java |
| Глобальные группы и транспорт | `lavka-sync/inc/warehouse-map.php` | Состав групп, ревизия, список транспортных складов; сценарий хранит коды групп |
| Учётные факты и метрики | Java `FolioProductSnapshotService`, source/snapshot DAO, `FolioProductAnalyticsService` и `FolioProductAnalyticsDao` | Движения, продажи, возвраты, остатки, себестоимость, валовая прибыль, GMROI, coverage; query читает MariaDB, снимок извлекается из ФОЛІО |
| Транспортный остаток и клиентские предзаказы | Java `FolioTransitAnalytics` для снимков; `FolioCurrentNetworkStockDao/Controller` для заказа; WordPress `purchase-current-stock.php` | queryv3 не объявляет независимые снимки согласованными; previewVersion12 получает единый текущий срез, привязывает транзитv4 и текущие строки ПРД-счетов к одному captureId. Неучитываемые ПРД-счета не влияют на свободный остаток ФОЛИО: их полное количество добавляется к потребности независимо от других резервов и покрывается остатком/поступлениями. [Действия и подтверждения](OPERATIONS_RUNBOOK.md#единый-текущий-срез-и-подтверждения-сценария-2026-10-11) |
| Формування замовлення постачальнику — попередній розрахунок | `lavka-price-sync/inc/purchase-planning.php`, `purchase-planning-model.php`, `assets/purchase-planning.js` | Групповая потребность, lead time/целевые/страховые дни, MOQ/упаковка, перемещения между группами, корректировка с причиной; только временный preview. `analytics-period.php` разрешает сохранённый `ROLLING_DAYS` в конкретный диапазон один раз при запуске; даты фиксируются для расчёта и экспорта. [Относительный период](OPERATIONS_RUNBOOK.md#относительный-период-анализа-сценария-2026-10-14) |
| Экспорт | `lavka-price-sync/inc/product-analytics-export.php`, purchase export | CSV/XLSX, контроль полноты и поколений; параметры и объяснение расчёта сохраняются в выгрузке. Закупочные SKU и аналитические дети/внуки — отдельные строки со списками связей; у детей заказ и сумма всегда 0, статистика и неизвестные значения сохраняются |
| Обновление снимков | `lavka-price-sync/inc/analytics-snapshot-queue.php` | Последовательная очередь под общим lock, без перерасчёта цен; потерянный POST не повторяется автоматически |

Подготовлено 2026-10-09: [прогноз компонентов](api/FOLIO_ASSEMBLY_PURCHASE.md).
Java read-only endpoint читает рецепты и BALL4 из ФОЛИО; PHP строит расчёт
по аналитическим метрикам schema7; previewVersion10 добавляет один текущий source cut. Потомки выбираются независимо от поставщика;
заказ ограничен исходными закупаемыми SKU выбранного поставщика. Java также отдаёт
`expenseQuantity` по учтённым движениям OUT; PHP `purchase-stock-report.php`
показывает расход, общий остаток, избыток и запас в месяцах. Формулы и границы —
в том же контракте. Deploy не выполнен.

Формат WordPress-сценария v4 и версия Java-снимка — разные версии.
Аудит 2026-09-10 относился к Java schema 5. Подготовленное 2026-09-11
исправление свободного остатка ввело schema 6. Изменение 2026-09-20 требует
`ANALYTICS_SCHEMA_VERSION=7`, Flyway V16 и новых снимков: Java классифицирует
текущие внутренние резервы, WordPress прибавляет их к свободному остатку
исходного склада без зависимости от получателя. Маршруты и сверка сети для этой
поправки не нужны; отдельный контроль физических транспортных остатков сохранён. Точные запросы и границы потребителя:
[контракт WordPress](api/FOLIO_PRODUCT_ANALYTICS_FRONTEND_V4.md).
Настройка и формулы preview остаются в
[операторском регламенте](OPERATIONS_RUNBOOK.md#формирование-заказа-поставщику-preview).

Проверено исполнением шести изолированных PHP suites в
`wp-content/plugins/lavka-price-sync/tests/`: `purchase-planning.php`,
`purchase-planning-session.php`, `product-availability.php`,
`transport-warehouses.php`, `configurable-transit.php`, `analytics-snapshot-queue.php`.
Все завершились PASS. Они не загружают рабочую ФОЛІО. Java-тесты analytics,
availability и transit изучены по исходникам; новый запуск Maven не выполнялся.
Браузерная приёмка desktop/mobile, реальная выдача файлов и сверка Paint_Ua
в этом аудите не выполнены. Изменена только документация: i18n и deploy приложения
не требуются. Перед будущим выпуском нужны совместимая Java, снимки v5 и UI-приёмка
всех трёх разделов по регламенту.

Оставшиеся ограничения и порядок развития:
[аналитика и закупки](KNOWN_GAPS.md#аналитика-и-закупки).

## Основные потоки

| Поток | Последовательность | Где точный контракт |
|---|---|---|
| Карточки/категории | WordPress `lavka-total-sync` -> Java `/admin/sync/jobs` -> Woo, durable chunks + short polling | [OPERATIONS_RUNBOOK.md](OPERATIONS_RUNBOOK.md#полная-синхронизация-карточек) |
| Остатки | Java/Folio -> `wp_stock_import` -> Woo location stock | [OPERATIONS_RUNBOOK.md](OPERATIONS_RUNBOOK.md) |
| Цены по ролям | Folio contract -> Java -> role-price meta -> runtime Woo price | plugin README + runbook |
| Woo-заказ -> ФОЛИО | Woo order -> PHP preview/proxy -> Java allocation/idempotency -> Folio documents | [FOLIO_ORDER_JSON_CONTRACT.md](FOLIO_ORDER_JSON_CONTRACT.md) + Java API |
| Учётные цены | WordPress campaign -> Java job/status -> Folio procedure -> postcheck/snapshot | Java `FOLIO_ACCOUNTING_PRICE_*` docs |
| Товарная аналитика | Folio read-only snapshot -> Java calculation -> MariaDB `folio_product_*` -> WordPress nonce/capability proxy -> PHP screen | Java `FOLIO_PRODUCT_ANALYTICS_API.md` + [WordPress frontend schema v4](api/FOLIO_PRODUCT_ANALYTICS_FRONTEND_V4.md) |
| Баланс/должники/документы | Woo user mapping -> PHP proxy -> Java read/snapshot -> Folio | Java `FOLIO_CUSTOMER_*` docs |
| Изображения | Media Library -> Media Cloud/S3 -> Java/Folio preview/apply -> Woo attachment assignment | [MEDIA_MANAGER_GUIDE_UK.md](MEDIA_MANAGER_GUIDE_UK.md) |

Для точного поля, статуса или JSON всегда открывать текущий controller/DTO и
соответствующий файл Java `docs/api`; эта таблица только маршрутизирует.

## Окружения

| Режим | WordPress | Java | Важная граница |
|---|---|---|---|
| Локальная разработка | `paint.local`, local MariaDB, ignored config | IDE/Maven или Docker Desktop | local IDs и endpoints не равны production |
| Docker Desktop | WordPress остаётся на Mac | Compose + `.env.docker` | host services доступны через `host.docker.internal` |
| Production | webserver/PHP/MariaDB + ignored production config | Linux container + отдельный runtime env | текущий Java deploy использует host networking |
| Recovery/staging | изолированная восстановленная копия | safe/read-only profile | live writes и callbacks включаются последними |

`127.0.0.1` в bridge-container — сам container. Имя env-файла не доказывает
безопасность значений: перед start отдельно классифицируются endpoints и write flags.

## Конфигурационный контракт

Документация хранит только имена, назначение и safe default, без значений.

### WordPress

- environment-specific database/cache/log configuration;
- server-side Java proxy URL, authentication и timeout;
- options владельцев plugins: warehouse labels, location-term warehouse groups,
  role contracts, schedules, batch limits;
- Для WayForPay 1.0 адаптер `pc-wayforpay-checkbox` 0.2.3 формирует позиции
  на `woocommerce_receipt_wayforpay` и передаёт их в `fillPayForm` шлюза.
  Расчёт в `OrderLines` общий для формы и чека. Только проверенное серверное
  подтверждение оплаты запускает продажу Checkbox и приход ФОЛИО.
  [Проверка суммы и действия менеджера](WAYFORPAY_TEST_ACCESS.md#проверка-суммы-перед-оплатой).
- Другие внешние сервисы включают Nova Poshta и Media Cloud/S3.
  Клиентские ТТН НП с версии плагина 0.6.0 принимаются `ExternalTtnCheckout`,
  сохраняются транзакционно в `ExternalShipmentStore` до обработки ФОЛИО,
  проверяются/подтверждаются `ExternalTtnPanel`. Shipment остаётся у исходного
  заказа при Folio split; это не платёж COD и не создание отправления нашим API.
  Контракт, ограничения и тесты: [README НП](../wp-content/plugins/paint-nova-poshta-multishipping/README.md).
- аварийные live-write flags с выключенным default.

WordPress не загружает `.env` автоматически. Фактическая модель конфигурации и
безопасный перенос описаны в [BOOTSTRAP_AND_RECOVERY.md](BOOTSTRAP_AND_RECOVERY.md)
и project skill `deployment-and-configuration.md`.

### Java

- runtime: profile, port, language и logging;
- Folio/MS SQL DataSource;
- WordPress MariaDB DataSource и Flyway;
- Woo API и server-side Lavka API;
- OVH/S3;
- timeouts, page/batch/parameter limits;
- accounting-price, snapshot, report, scheduler и apply feature flags.

Сейчас нужен отдельный versioned template с полями `required`, `secret`, safe
default, environments и restart/migration requirement. До его завершения актуальный
набор key names проверяется без вывода values; пробел отслеживается в
[KNOWN_GAPS.md](KNOWN_GAPS.md).

## Владение данными

| Данные | Источник истины | Проекция/consumer |
|---|---|---|
| Товары, partners, Folio documents, stock, accounting prices | ФОЛИО/MS SQL | Java и Woo projections |
| Woo products, users, HPOS orders, options | WordPress/MariaDB | PHP/Woo CRUD |
| Folio snapshot, metrics, idempotency и operation state | MariaDB tables владельца | WordPress admin и Java jobs |
| Media binary objects | OVH/S3 | Media Cloud/WordPress attachment metadata |
| Woo main/gallery relation | WordPress attachment IDs | storefront |

HPOS-заказы изменяются только через Woo CRUD. Snapshot является проекцией, а не
заменой записи ФОЛИО. Ключ товарного snapshot:
`source_database + warehouse_id + sku`; join только по SKU неверен.

## Запуск с нуля

Полный checklist и порядок восстановления находится в
[BOOTSTRAP_AND_RECOVERY.md](BOOTSTRAP_AND_RECOVERY.md). Backend-часть проходит такие
gates:

1. Инвентаризация версий, сервисов, DNS/TLS, storage, databases и backup evidence.
2. Восстановление WordPress MariaDB/files и проверка PHP/Woo без внешних writes.
3. Проверка host/VM/MSSQL/Folio read-only и legacy compatibility.
4. Подготовка Java 17, env key contract, network routes и safe flags.
5. Tests/package, image/container start и `/healthz`.
6. Один безопасный запрос к каждой реально настроенной dependency.
7. Подключение WordPress proxy к Java и проверка read-only business path.
8. Последовательные snapshots/sync с общим ecosystem lock.
9. Schedulers, payments, fiscalization, реальные ТТН и другие live writes — только
   после отдельной приёмки и решения владельца.

Java commands и rollback: [JAVA_DOCKER_RUNTIME.md](JAVA_DOCKER_RUNTIME.md). Простого
восстановления Git недостаточно: нужны согласованные базы, ignored config, media
metadata/objects, внешние contracts и доказанный test restore.

## Разработка изменения

### Изменения Java до переезда KREUL

Решение владельца от 24.12.2026 действует до подтверждённого переключения
рабочего магазина. На старой VPS продолжает работать текущая версия. Разработка
WordPress продолжается. Если для задачи требуется менять Java в любой ветке,
сначала объясните владельцу, почему правка не может ждать, каковы её риски,
как её проверить и отменить. Приступайте только при острой необходимости
и после явного согласования конкретного изменения.

1. Вносите согласованную рабочую правку в Java-ветку `main`. Проверьте её
   совместимость со старой VPS.
2. Сразу перенесите ту же правку в `codex/kreul-vps-full` для новой VPS.
   Сохраните её настройки сборки отдельно. При конфликте остановите перенос,
   сохраните обе версии и сообщите владельцу о расхождении.
3. Проверьте результат в обеих ветках и запишите пару коммитов и результаты
   проверок в отчёте по задаче. Выкладку на рабочий сервер согласуйте отдельно.

### Общий порядок работы

1. Найти владельца route/hook/table и сильный источник текущего поведения.
2. Определить read/write scope, transaction manager и partial-failure boundary.
3. Проверить capability/auth, nonce/request ID, idempotency, lock и unknown outcome.
4. Реализовать минимальное изменение в owning component.
5. Добавить focused tests и проверить legacy SQL/CP1251/HPOS при необходимости.
6. Обновить точный API/plugin contract и один основной human document.
7. Выполнить local smoke test, затем deploy dry-run/preview.
8. Production apply, activation или live-write выполнять отдельным решением.
9. Проверить бизнес-результат, rollback readiness и остаточный риск.

## Проверки по слоям

| Слой | Минимальная проверка |
|---|---|
| PHP | `php -l`, существующие tests, capability/nonce, HPOS, повтор запроса |
| Java | focused unit tests, package под Java 17, controller/service/DAO boundaries |
| MSSQL/Folio | SQL Server 2000 syntax, jTDS, CP1251, parameter limits, preview/read first |
| MariaDB/Flyway | migration ownership, forward/backward compatibility и backup plan |
| Docker | build context, image architecture, container state, `/healthz` и logs без secrets |
| Сквозной поток | WordPress proxy, request/job/run ID и контрольный business object |

HTTP 200, запущенный process или зелёный health не заменяют проверку суммы, склада,
цены, остатка, документа, attachment или terminal job status.

## Deploy, rollback и неизвестный результат

- WordPress и Java имеют разные deploy-скрипты и rollback-модели.
- Code rollback не откатывает Flyway, plugin migration, Folio write или внешний API.
- После timeout сначала определяется фактическое состояние; мутирующий запрос или
  deploy не повторяется вслепую.
- Перед production нужны backup, maintenance impact, postcheck, rollback target и
  stopping condition.
- Подробности: [BOOTSTRAP_AND_RECOVERY.md](BOOTSTRAP_AND_RECOVERY.md) и
  [JAVA_DOCKER_RUNTIME.md](JAVA_DOCKER_RUNTIME.md).

## Наблюдаемость

Для сквозной ошибки сохраняются окружение, время/часовой пояс, безопасные параметры,
HTTP status, `requestId/jobId/runId`, terminal phase, counts, lock и последний
успешный запуск. Не сохраняются raw payload клиента, env, connection string или
полный `docker inspect`.

Минимальный production monitoring ещё должен охватить availability, DNS/TLS, disk,
MariaDB, Java health, MSSQL connectivity, failed cron/jobs, stale lock, snapshot
freshness, external integration failures и backup age.

## Безопасность

- Наличие `/admin` или `/sync` в URL не является защитой; auth/authz и сетевой
  периметр должны быть доказаны до расширения доступа.
- Secrets не хранятся в Git, docs, skills, examples, image layers или logs.
- Финансовая, документная, media, фискальная и логистическая запись использует
  preview/apply, idempotency и отдельное подтверждение.
- Legacy Windows/MSSQL не обновляются или не перезапускаются как побочный шаг
  application-диагностики.

## Как поддерживать документ

Основной принцип: один факт — одно место. При изменении:

| Изменение | Основной документ |
|---|---|
| Backend component, ownership или data flow | этот `BACKEND_GUIDE.md` или [SYSTEM_OVERVIEW.md](SYSTEM_OVERVIEW.md) |
| Endpoint, payload, status | точный Java/PHP API contract |
| Operator button, sync, report, error | [OPERATIONS_RUNBOOK.md](OPERATIONS_RUNBOOK.md) |
| Java image/env/health/deploy | [JAVA_DOCKER_RUNTIME.md](JAVA_DOCKER_RUNTIME.md) |
| Platform bootstrap, migration, backup/recovery | [BOOTSTRAP_AND_RECOVERY.md](BOOTSTRAP_AND_RECOVERY.md) |
| Plugin config/lifecycle | README owning plugin |
| Folio schema/business invariant | Java business/catalog doc и Folio skill reference |

Полные правила, Definition of Done и автоматическая проверка влияния находятся в
[DOCUMENTATION_POLICY.md](DOCUMENTATION_POLICY.md). Неподтверждённые topology,
version matrix, configuration template, staging, monitoring, RPO/RTO и restore
evidence остаются в [KNOWN_GAPS.md](KNOWN_GAPS.md), а не маскируются как готовая
инструкция.

WordPress и Java имеют отдельные versioned documentation-impact checks. Каждый
проверяет только свой репозиторий; связь Java change -> WordPress backend/runtime
runbook пока обеспечивается skills и review, а не одним общим CI.

### Менеджерский контекст клиента

Проверено по локальному коду 2026-09-07. `pc-order-import-export/inc/ManagerWorkspace.php`
владеет страницей `pcoe-customers` и AJAX `pcoe_manager`; инструкция —
[Работа менеджера с клиентскими документами](OPERATIONS_RUNBOOK.md#работа-менеджера-с-клиентскими-документами).
Авторизация проверяет менеджера (`manage_woocommerce` + nonce), принадлежность
заказа проверяется по выбранному `customer_id`. Цены читаются в коротком контексте
клиента с обязательным восстановлением текущего пользователя и `WC()->customer`;
авторизация и запись не выполняются внутри этого контекста. Аллокатор `paint-core`
принимает необязательный явный preference; отсутствие аргумента сохраняет прежнее
поведение клиентской корзины. ФОЛИО payload и создание/связь дочерних заказов
переиспользуют `pc-folio-order-link`; Java остаётся владельцем окончательного
складского распределения и учётных записей. Hook `pc_folio_child_order_item_prepared`
фиксирует складской план менеджерского дочернего заказа до смены статуса.

Manager audit meta: `_pcoe_manager_created_by`, `_pcoe_manager_updated_by`,
`_pcoe_source_order_id`; durable command: `_pcoe_manager_command`. Preview и результаты
обычного повтора нового черновика хранятся в ограниченных по времени transients.
Новая таблица и миграция не нужны. Фильтр `pc_folio_documents_request_context`
устанавливается только после проверки manager endpoint; публичный клиентский
endpoint по умолчанию сохраняет контекст вошедшего клиента.

### Аудит заполнения документов ФОЛИО

Самостоятельный read-only Java `/admin/folio/document-audit` и WordPress
`lavka-reports/inc/class-document-audit.php` + `document-audit.js`.
Категория/проверки/версия принадлежат Java; WordPress отображает и экспортирует
реестр, контролирует права, nonce и пагинацию. Profit classifier не меняется.
Подробности, закрытый доступ и запуск:
[контракт потребителя](api/FOLIO_DOCUMENT_AUDIT_FRONTEND.md),
[runbook](OPERATIONS_RUNBOOK.md#аудит-документов-фолио).

### Сохранённая прибыль

Java владеет V15 `folio_profit_report_month/revision` в application MariaDB,
идемпотентным расчётом и итогами диапазона. WordPress0.5.0 читает историю через
`class-profit-history.php`; `profit-history.js` открывает неизменённый DTO
в существующем viewer. В ФОЛИО нет новых таблиц/записей.
[Контракт и запуск](api/FOLIO_PROFIT_SAVED_REPORTS_FRONTEND.md).


### Изменение purchase preview от 2026-09-11

Подготовлены выбор упаковки в сценарии/на SKU, сохранение режима в экспорте,
допуск отрицательного свободного остатка и обязательная schema 6. Java-исправление
source mapping находится в отдельной ветке `codex/purchase-preview-stock`.
Проверки этого изменения: 50 Java unit-тестов в семи наборах, Maven package,
шесть PHP suites, desktop/mobile UI fixture, UK/RU catalogs и documentation gates
обоих репозиториев. Production и настоящая интеграционная UI-приёмка не выполнялись.
Требования к выпуску и ограничения — в
[операторском регламенте](OPERATIONS_RUNBOOK.md#обновление-preview-свободный-остаток-и-упаковка).


### Дополнительные прайсы поставщиков

Импорт XLSX принадлежит WordPress `lavka-price-sync`: `supplier-price-model.php`
разбирает данные, `supplier-prices.php` хранит версии в двух prefixed InnoDB
таблицах `lps_supplier_prices` / `lps_supplier_price_heads`,
`supplier-prices-admin.php` предоставляет защищённый admin-post workflow.
Источник сопоставлений — read-only активный `folio_product_metric_current`
(поставщик, source_database, sku, primary_barcode, generation_id). Записи цен,
товаров и складских метрик не меняются. Purchase preview закрепляет версии
и добавляет `supplierPrices` в строки и экспорт.
[Эксплуатация, ограничения, приёмка и откат](OPERATIONS_RUNBOOK.md#импорт-прайса-поставщика).

### Каталоги медиа поставщиков

`lavka-product-media-upload` владеет `SupplierFeed` / `SupplierCatalog` и страницей
`upload.php?page=lavka-supplier-catalogs`. XML и опциональное чтение Drive создают
изолированные снимки `{prefix}lpmu_supplier_items`; поставщик не становится
источником истины для цен, остатков или медиа ФОЛИО. `lpmu_supplier_daily` обновляет
только снимок. Менеджер выбирает изображения и передаёт их через сформированный
XLSX и обычные multipart files в существующий dry-run/apply загрузчика.

Ключ Drive хранится серверным constant `LPMU_GOOGLE_DRIVE_API_KEY` вне Git;
персональные feed URL — в закрытой option плагина. Создание staging schema,
capabilities, ограничения HTTP/XML, восстановление, конфигурация и rollback:
[README владельца](../wp-content/plugins/lavka-product-media-upload/README.md#supplier-catalogues-040).
Действия менеджера и ограничения доступности источников:
[медиа-инструкция](MEDIA_MANAGER_GUIDE_UK.md#каталоги-постачальників-xml-і-папки-google-drive).

### Согласие клиента с подготовленным заказом (2026-09-25)

`pc-order-import-export/inc/CustomerApproval.php` владеет запросом и записью
клиентского согласия. Входы: менеджерский Woo-заказ или ACCOUNT ФОЛИО; существующий
прямо связанный Woo-заказ используется как цель. Снимок включает связанные
документы, читаемые существующим customer-documents GET с проверкой владельца.
Согласие и пожелания доставки/оплаты хранятся в приватном CPT отдельно от платежей,
статусов Woo и финансовых документов. Внешних write-вызовов нет. Клиентское подтверждение
не является разрешением кода на отгрузку или фискализацию. Менеджерское руководство,
хранение, конкуренция, ограничения и выпуск —
[Operations runbook](OPERATIONS_RUNBOOK.md#подтверждение-подготовленного-менеджером-заказа).


### Переписка клиента и менеджера (2026-09-27)

`pc-order-import-export/inc/ConversationStore.php` владеет приватными CPT
`pcoe-chat` / `pcoe-chat-message`, проверками владельца, назначением менеджера,
состояниями очереди и атомарной записью сообщения. `Conversations.php` даёт
клиентский кабинет и менеджерскую вкладку; `pc-account-tweaks.php` сохраняет
query-маршрут чата вместо редиректа в заказы. Роли клиентов совпадают с общей
оптовой allow-list и customer; менеджер имеет `manage_woocommerce`.

Этап 1 работает на production по подтверждению владельца 2026-09-27.
Java, ФОЛИО и SMTP в этой записи не участвуют; текст сообщения
не подтверждает заказ, оплату или отгрузку. Хранение, состояния, проверки,
включение и откат —
[Operations runbook](OPERATIONS_RUNBOOK.md#чат-клиента-и-очередь-обращений--этап-1-2026-09-27).


### Telegram как канал переписки (2026-09-27)

`TelegramSettings` владеет шифрованием токена и явной регистрацией webhook;
`TelegramStore` — таблицей `{prefix}pcoe_telegram`, привязками и транзакциями;
`TelegramBridge` — проверенным входящим REST, outbox и WP-Cron транспортом.
`TelegramManagers` — персональным каналом менеджера, карточками общей очереди,
захватом и ответами только по назначенным обращениям. Привязки имеют отдельный
audience; повышение роли не превращает клиентскую привязку в менеджерскую.
Сами сообщения и состояния остаются в `ConversationStore`. Hook создания
сообщения сохраняет только задание в той же транзакции; сетевой запрос выполняется
после durable claim. Hook назначения сохраняет контекст новому получателю.
Клиентский и одиночный менеджерский обмен подтверждены владельцем на production
2026-09-27. `CustomerManagers` добавляет основного и дополнительного менеджера в
карточку клиента (`_pcoe_chat_team` в user meta); новые обращения копируют пару в
`_chat_assignee`/`_chat_secondary`. По явному выбору можно заменить пару во всех
открытых обращениях (до 200) одной транзакцией с audit/outbox; закрытые сохраняются.
Оба получают клиентские сообщения и публичные ответы коллеги, оба отвечают от
своего имени. `customer-team` lock сериализует создание/смену defaults; thread lock
сохраняет проверки текущей пары на ответ/доставку. Пара проверена локально с подменой
API и ожидает WordPress deploy; изменений Java/DDL не требуется.
[Настройка, данные, ограничения и восстановление](OPERATIONS_RUNBOOK.md#telegram-в-клиентской-переписке--этап-2-2026-09-27).

## Рассылки менеджера и выбор прихода (2026-10-05)

`pc-order-import-export/inc/Broadcast*.php` владеет приватной подготовкой XLSX,
группировкой по ценам, очередью email и журналом адресатов. UI и nonce/capability
проверяются в WordPress; отправка отдельным явным действием после предпросмотра.
Java `FolioReceiptCatalogueController`/`FolioReceiptCatalogueDao` предоставляет
только read-only склад → дата → документ → SKU через
`/admin/folio/receipt-catalogue`. Закупочные цены не возвращаются; customer price
рассчитывает существующий Woo PriceList в контексте клиента. Точный контракт —
Java `docs/api/FOLIO_RECEIPT_CATALOGUE_API.md`. Развёртывание обеих сторон,
ограничения и восстановление — [операционный регламент](OPERATIONS_RUNBOOK.md#email-рассылки-менеджера-2026-10-05).

### Persistent supplier-order drafts

`lavka-price-sync/inc/purchase-drafts.php` owns the WordPress-only
`{prefix}lps_purchase_drafts` table (schema option `lps_purchase_drafts_schema`).
Completed calculation states and results are stored without autoloaded options or
expiry. Since 2026-10-17, snapshots of at least 1 MiB use a versioned gzip/base64
JSON envelope with length and SHA-256 validation to avoid oversized SQL packets;
legacy plain JSON remains readable. Decoding is bounded to 256 MiB and fails
closed on corruption. Partial previews retain the transient lifecycle. Owner-scoped
reads and atomic revision-checked updates prevent cross-user access and lost
updates. AJAX uses the existing purchase capability and nonce gates. No browser
storage contains business snapshots. Operational lifecycle and backup requirements:
[Saved purchase drafts](OPERATIONS_RUNBOOK.md#сохранённые-черновики-закупки-2026-10-15).

Purchase groups also freeze `respectMaximumStock` (default `true`). PHP applies
this per-group scenario policy to a copy of Java warehouse policies; disabling
it removes MAX caps from procurement and period replenishment planning without
changing Folio cards. Only MAX-specific validation failures may be ignored;
MIN and unrelated readiness checks remain mandatory. See the MAX section of
the operations runbook for rollout and the Kreul regression example.

### Карточки товаров: отдельное меню «Лавка ФОЛИО»

`lavka-price-sync` владеет менеджерским чтением и потоковой XLSX-выгрузкой 54 полей;
Java `FolioProductCardDao/Controller` владеет SELECT по исходным Access-запросам и
их сравнением. Это прямое чтение Paint_Ua, без проекций, импорта и записи в ФОЛИО.
Контракт, ограничения и проверка: [карточки товаров](api/FOLIO_PRODUCT_CARDS.md).


<a id="lavka-catalog-brand"></a>

### Модель данных Lavka · бренд каталога

| Вопрос | Договорённость для служб сайта |
|---|---|
| Где хранится бренд товара? | В штатной таксономии WooCommerce `product_brand`. Для вариации используется назначение родительского товара. |
| Кто записывает значение? | В стандартной карточке WooCommerce можно назначить бренды. Для синхронизируемых товаров полная синхронизация ФОЛИО назначает термины через `WC_Product::set_brand_ids()` по значению `lavka_supplier`. При следующей такой записи ручное назначение может измениться. [Контракт синхронизации](api/FOLIO_FULL_SYNC_SUPPLIER_RELEASE.md) |
| Что означает это значение? | Название, по которому магазин группирует товары. В каталоге Лавки оно может соответствовать поставщику ФОЛИО. Юридического изготовителя для маркировки или сертификации проверяют отдельно. |
| Как читать значение? | Для отбора и подписок используют идентификаторы назначенных терминов. Для вывода используют имена этих терминов. Перевод подписи характеристики в интерфейсе не определяет источник данных. |
| Кто управляет видимостью? | Настройка витрины `psu_catalog_suppliers` управляет списком открытых брендов на витрине, в партнёрском кабинете и в выгрузках. Во всех контекстах запроса открытый бренд должен иметь положительный публичный счётчик WooCommerce `product_count_product_brand`. Правила выдачи партнёрского файла описаны в [контракте каталога для CRM](api/CRM_CATALOG_FEED.md). |

При добавлении общего поля фиксируйте объект WooCommerce, источник записи, читателей и
смысл пустого значения. Перед изменением настройки синхронизации проверяйте действие
на уже заполненных карточках и на файле клиента. [Бренды в WooCommerce](https://woocommerce.com/document/managing-product-taxonomies/product-brands/)

### Partner catalogue delivery

`PCOE\PartnerCatalog` serves private XLSX/CSV and revocable retail-only Prom YML.
It reuses WordPress visibility, scoped pricing and stock; packaging reads the existing
Java endpoint. No separate feed database or Java change. Limits and the customer
workflow are in [the wholesale guide](WHOLESALE_CUSTOMER_GUIDE_UK.md); internal
ownership and access invariants are in the Lavka skill's orders reference.

Закупочный CRM-feed (2026-11-17): `CrmCatalog*` в PCOE — отдельный персональный
YML, multiple brands, выбранные торговые location, приватные option chunks,
фоновая подготовка XML из уже синхронизированных данных Woo с per-owner lock.
Не запускает Java/ФОЛИО или дополнительную синхронизацию. Retail Prom не меняется.
[Контракт, разрешения, жизненный цикл, тесты и rollout](api/CRM_CATALOG_FEED.md).
