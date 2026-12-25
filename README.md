# RailMaster — API расчёта тарифов КТЖ (КЗХ-2004)

REST API на Laravel 13 (PHP 8.3), реконструирующее тарифный движок программы LTR32
«Полюс-2026» (`VtkTb.Dll`) для расчёта провозной платы по территории Казахстана
(КЗХ-2004, Прейскурант 10-01, издание 2004 г.). Разворачивается через Docker Compose:
nginx + php-fpm + PostgreSQL и одноразовые инструменты `composer`, `node`, `artisan`.

> **Это реконструкция, а не гарантированный дубликат оригинала.** Формулы, таблицы и
> справочники восстановлены по дизассемблеру `VtkTb.Dll`/`Ltr32m.Exe` и откалиброваны
> по «оракулу» — расчётам GUI «Полюс-2026» (328 строк). В проверенном диапазоне результаты
> совпадают с оригиналом до тенге; вне проверенного диапазона возможны расхождения
> (см. [Ограничения](#ограничения) и `docs/06_TARIFF_ENGINE.md`). Не используйте API как
> юридически значимый источник ставок без сверки с действующим прейскурантом.

## Содержание

- [Что это](#что-это)
- [Архитектура](#архитектура)
- [Быстрый старт с нуля](#быстрый-старт-с-нуля)
- [Эндпоинты](#эндпоинты)
- [Данные и справочники](#данные-и-справочники)
- [Запуск тестов](#запуск-тестов)
- [Ограничения](#ограничения)
- [О реконструкции](#о-реконструкции)

## Что это

- 8 эндпоинтов `/api/tariff/*`: станции КТЖ с тарифными поясами, справочники групп груза и типов
  вагона, поиск и проверка кодов
  по атласу станций (9111 записей), тарифное расстояние по матрице поясов, маршрут по сети
  КЗХ с разбиением на электро- и тепловозную тягу, расчёт провозной платы
  (МЖС + ЛТ + ГК + ПВ, НДС 16 %, ставка за вагон и за тонну, детальная разбивка).
- Спецификация OpenAPI 3.1 — `docs/openapi.yaml` (канон), её копия `src/public/openapi.yaml`
  отдаётся как `GET /openapi.yaml` (nginx) и `GET /api/openapi` (Laravel).
- Разбор движка, формулы и валидация — `docs/06_TARIFF_ENGINE.md`.

## Архитектура

### Контейнеры

| Сервис compose | Контейнер | Образ / сборка | Назначение | Порты |
|---|---|---|---|---|
| `nginx` | `nginx63` | `nginx:stable-alpine` | Фронт: статика из `src/public`, `/openapi.yaml`, FastCGI в php-fpm | 8063 → 80 |
| `php` | `php63` | `dockerfiles/php/php.Dockerfile` (`php:8.3-fpm`, расширения `pdo_pgsql`, `zip`) | Laravel 13 (php-fpm) | 9000 (внутри сети) |
| `postgres` | `postgres63` | `postgres:16-alpine` | БД `railmaster_db`, том `pgsql_data` | 5432 |
| `pgadmin` | `pgadmin63` | `dpage/pgadmin4` | Веб-интерфейс БД (необязателен) | 1500 → 80 |
| `artisan` | — | `dockerfiles/php` | One-shot, профиль `tools`: `php artisan ...` | — |
| `composer` | — | `dockerfiles/composer` | One-shot, профиль `tools`: `composer --ignore-platform-reqs` | — |
| `node` | — | `node:20-alpine` | One-shot, профиль `tools`: `npm`/`node` | — |

- Сеть: `networkRMR`. Порядок запуска: `php` ждёт healthy `postgres`; `nginx` — healthy `php` и `postgres`.
- Healthcheck `php`: `php -r "exit(@fsockopen('127.0.0.1', 9000) ? 0 : 1);"` — проверяет, что
  php-fpm слушает порт 9000 (см. `docker compose ps`, статус `(healthy)`).
- `composer`, `node`, `artisan` объявлены в профиле `tools`: обычный `docker compose up` их не
  поднимает; запуск — через `docker compose run --rm <сервис> ...`.
- `docker compose up -d postgres php nginx` поднимает только БД, PHP и nginx; pgAdmin — отдельно
  (`docker compose up -d pgadmin`).

Поток запроса: клиент → `nginx63:8063` → `php63:9000` (`public/index.php`) → Laravel → PostgreSQL
или JSON-справочники.

### Данные

| Хранилище | Что хранит | Кто использует |
|---|---|---|
| таблица `kzh_stations` | 30 станций КТЖ: `code` (5 цифр), `zone` (1..23), `excluded` | `GET /api/tariff/stations` |
| таблица `stations` | полный атлас: `esr` (char(6), ЕСР), `code5`, `name`, `type`, `city` — 9111 записей | `.../stations/search`, `.../stations/{esr}/check` |
| `src/database/seeders/data/distance_kzh.json` | 23 тарифных пояса и матрица расстояний (`VtkTb.Dll NET_KZHDIST`), 30 станций, 5 исключённых кодов | `DistanceCalculator`, `KzhStationSeeder` |
| `src/database/seeders/data/kzh_network.json` | сеть КЗХ: 494 узла (ЕСР), 500 рёбер (км, км электротяги, признак допущения) | `KzhNetwork` (`/route`, `/calculate`) |
| `src/database/seeders/data/tariff_kzh_model.json` | калибровочная модель ставок КЗХ-2004 | `KzhTariffCalculator` |
| `users`, `cache`, `jobs` | стандартные таблицы Laravel; API их не использует | Laravel |

JSON-справочники читаются с диска на каждый запрос (с кэшем в памяти процесса), поэтому правка
`tariff_kzh_model.json` / `kzh_network.json` / `distance_kzh.json` не требует пересева БД.

### OpenAPI

- `docs/openapi.yaml` — канонический файл: OpenAPI 3.1.0, 9 путей (8 эндпоинтов тарифов +
  `/api/openapi`), 30 схем, примеры сняты с работающего стенда.
- `src/public/openapi.yaml` — идентичная копия для nginx: `GET http://localhost:8063/openapi.yaml`
  (`Content-Type: application/yaml`).
- `GET http://localhost:8063/api/openapi` — тот же документ через Laravel
  (`application/yaml; charset=utf-8`).

## Быстрый старт с нуля

Требования: Docker Engine с плагином Compose v2 (`docker compose version`; проверено на v2.40.0),
bash. Все команды выполняются из корня репозитория.

1. Создать env-файлы из шаблонов:
   ```bash
   cp env/postgres.env.example env/postgres.env
   cp env/pgadmin.env.example env/pgadmin.env
   cp src/.env.example src/.env
   ```
2. В `env/postgres.env` задать свой `POSTGRES_PASSWORD` (имя БД `railmaster_db` и пользователь
   `railmaster_pguser` — как в шаблоне). В `src/.env` прописать подключение к контейнеру БД
   (в `src/.env.example` по умолчанию `DB_CONNECTION=sqlite`, а `DB_*` закомментированы):
   ```dotenv
   APP_URL=http://localhost:8063
   DB_CONNECTION=pgsql
   DB_HOST=postgres63
   DB_PORT=5432
   DB_DATABASE=railmaster_db
   DB_USERNAME=railmaster_pguser
   DB_PASSWORD=<пароль из env/postgres.env>
   ```
3. Поднять сервисы (образ `php` собирается из `dockerfiles/php/php.Dockerfile`):
   ```bash
   docker compose up -d postgres php nginx
   ```
4. Сгенерировать `APP_KEY`, если в `src/.env` он пуст:
   ```bash
   docker compose run --rm artisan key:generate
   ```
   (только показать ключ, не записывая в `.env`: `docker compose run --rm artisan key:generate --show`).
5. Применить миграции и заполнить справочники станций:
   ```bash
   docker compose run --rm artisan migrate --seed
   docker compose run --rm artisan db:seed --class=KzhStationSeeder
   docker compose run --rm artisan db:seed --class=StationSeeder
   docker compose run --rm artisan config:clear
   ```
   `migrate --seed` создаёт таблицы и запускает `DatabaseSeeder`: `KzhStationSeeder` — 30 станций
   КТЖ с поясами (`Seeded 30 KZH stations.`), `StationSeeder` — атлас 9111 станций
   (`Seeded 9111 named stations.`), затем создаёт тестового пользователя. Сидеры идемпотентны
   (upsert станций, `firstOrCreate` пользователя), повторный запуск безопасен. При необходимости
   сидеры можно запускать по отдельности:
   `docker compose run --rm artisan db:seed --class=KzhStationSeeder`,
   `docker compose run --rm artisan db:seed --class=StationSeeder`.
6. Проверить:
   ```bash
   curl -s http://localhost:8063/up                                # HTTP 200
   curl -s http://localhost:8063/api/tariff/stations              # {"ok":true,"stations":[...]}
   curl -s http://localhost:8063/api/tariff/cargos                # {"ok":true,"cargoes":[...]}
   curl -s http://localhost:8063/api/tariff/wagons                # {"ok":true,"wagons":[...]}
   curl -s -o /dev/null -w '%{http_code}\n' http://localhost:8063/openapi.yaml   # 200
   ```

pgAdmin (необязательно): `docker compose up -d pgadmin` → http://localhost:1500, логин/пароль из
`env/pgadmin.env`. Шаблонный email `admin@railmaster.local` принимается: домен `.local` разрешён
переменной `PGADMIN_CONFIG_ALLOW_SPECIAL_EMAIL_DOMAINS` в `docker-compose.yaml`.

Одноразовые инструменты (профиль `tools`; проверено на этой машине):

```bash
docker compose run --rm composer --version                  # Composer 2.9.7 (PHP 8.5.6)
docker compose run --rm composer install --dry-run --no-scripts   # Nothing to install, update or remove
docker compose run --rm node --version                      # v20.20.2
docker compose run --rm node npm run build                  # ✓ built in 1.15s
docker compose run --rm artisan --version                   # Laravel Framework 13.11.2
```

Остановка: `docker compose down` (том `pgsql_data` сохраняется; `docker compose down -v` удалит БД).

## Эндпоинты

База: `http://localhost:8063`. Ответы — JSON в UTF-8 (Laravel экранирует кириллицу как `\uXXXX`;
в примерах ниже она показана в читаемом виде — это тот же JSON). Для POST передавайте
`Content-Type: application/json`; заголовок `Accept: application/json` нужен, чтобы ошибки
валидации (HTTP 422) возвращались JSON, а не 302-редиректом Laravel.

| Метод | Путь | Назначение |
|---|---|---|
| GET | `/api/tariff/stations` | 30 станций КТЖ с тарифными поясами |
| GET | `/api/tariff/cargos` | справочник калиброванных групп груза ЕТСНГ (код + название) |
| GET | `/api/tariff/wagons` | справочник типов вагона с тарифной схемой |
| GET | `/api/tariff/stations/search?q=` | поиск по атласу (9111 станций) по префиксу ЕСР или названия, до 20 |
| GET | `/api/tariff/stations/{esr}/check` | проверка контрольного разряда ЕСР и наличия в атласе |
| POST | `/api/tariff/distance` | тарифное расстояние по матрице поясов (`NET_KZHDIST`) |
| POST | `/api/tariff/route` | маршрут по сети КЗХ: км, электро-/тепловозная часть |
| POST | `/api/tariff/calculate` | провозная плата МЖС+ЛТ+ГК+ПВ с разбивкой |
| GET | `/api/openapi` | спецификация OpenAPI 3.1 (YAML) |
| GET | `/openapi.yaml` | та же спецификация статикой через nginx |
| GET | `/up` | healthcheck Laravel |

### 1. Станции КТЖ

```bash
curl -s http://localhost:8063/api/tariff/stations
```

Фрагмент ответа (всего 30 станций):

```json
{"ok":true,"stations":[{"code":66200,"esr":662002,"zone":1},{"code":66290,"esr":662905,"zone":15},{"code":66340,"esr":663404,"zone":17}]}
```

`code` — 5-значный внутренний код, `esr` — 6-значный ЕСР с контрольным разрядом, `zone` — тарифный пояс 1..23.

### 2. Поиск станций по атласу

```bash
curl -s -G --data-urlencode 'q=Алма' http://localhost:8063/api/tariff/stations/search
```

```json
{"ok":true,"stations":[{"esr":"700007","name":"Алматы I","city":"Алматы","type":"г"},{"esr":"700100","name":"Алматы II","city":"Алматы","type":"г"}]}
```

Если в `q` преобладают цифры — поиск по префиксу 6-значного кода ЕСР (`q=700` → `700007`, `700100`,
`700204`, …); иначе — по префиксу названия (регистронезависимо, с экранированием `%` и `_`). Строки
короче 2 символов дают пустой список.

### 3. Проверка кода ЕСР

```bash
curl -s http://localhost:8063/api/tariff/stations/700007/check
```

```json
{"ok":true,"esr":"700007","check_digit_valid":true,"in_atlas":true,"name":"Алматы I","city":"Алматы"}
```

Для невалидного кода (например, `/700009/check`) — HTTP 200 с
`{"ok":true,"esr":"700009","check_digit_valid":false,"in_atlas":false,"name":null,"city":null}`.

### 4. Тарифное расстояние

```bash
curl -s -X POST http://localhost:8063/api/tariff/distance \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"from":66200,"to":69380}'
```

```json
{"ok":true,"distance":1200,"zone_from":1,"zone_to":23}
```

Коды — 5-значные внутренние или 6-значные ЕСР. `mode` необязателен: 1 (по умолчанию) — обычный
расчёт, 2 — пограничный (пояса 18 и 19 не находятся, для станции 69370 при расстоянии ≥ 6 км
вычитается 6 км, для пар поясов (8,10) и (10,20) 1385 км заменяются на 1382 км); прочие значения
обрабатываются как режим 1. Станция не найдена или исключена (спец-коды, в т.ч. 68871) → HTTP 422
`{"ok":false,"error":"station_not_found"}`.

### 5. Маршрут по сети КЗХ

```bash
curl -s -X POST http://localhost:8063/api/tariff/route \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"from":700007,"to":703700}'
```

```json
{"ok":true,"km":27,"km_e":27,"km_t":0,"traction_assumed":false,"path":["700007","703908","703804","703700"],"path_names":["Алматы I","Бурундай","Аксенгер (рзд)","Чемолган"]}
```

`km_e` — км под электрической тягой, `km_t = km − km_e` — тепловозная часть, `traction_assumed` — вид тяги
хотя бы на одном ребре выведен по допущению. Станции нет
в сети → HTTP 422 `{"ok":false,"error":"station_not_in_network","missing":["999999"]}`. Сеть КЗХ —
494 узла и 500 рёбер, большинства станций атласа в ней нет.

### 6. Расчёт провозной платы

Расстояние задаётся вручную (`distance`) либо берётся из маршрута по сети (`from`/`to`). Обязательное
поле — `mass`. Необязательные: `cargo_etsng`, `wagon`, `km_zone_b`, `date` (по умолчанию — сегодня
в Казахстане). Если `km_zone_b` не задан, а маршрут взят из сети, зона B оценивается по
неэлектрифицированной части маршрута (`km_t`) — это аппроксимация (см. «Зона B»), и она попадает
в `warnings`.

```bash
curl -s -X POST http://localhost:8063/api/tariff/calculate \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"distance":1100,"cargo_etsng":"16101","wagon":"крытый","mass":68,"date":"2026-01-01"}'
```

Ответ (1100 км, уголь, крытый вагон, 68 т, период с 01.01.2026):

```json
{
  "ok": true,
  "distance": 1100,
  "distance_source": "manual",
  "route": null,
  "mass": 68,
  "status": "ok",
  "rate": 409529,
  "approximate": false,
  "warnings": [],
  "breakdown": {
    "distance_km": 1100,
    "km_zone_a": 1100,
    "km_zone_b": 0,
    "cargo": "Уголь каменный",
    "cargo_etsng": "16101",
    "wagon": "крытый",
    "scheme": 1,
    "mass_t": 68,
    "belt_n": 259,
    "multiplier_m": 142.22,
    "rate_date": "2026-01-01",
    "rate_period": {"from": "2026-01-01", "to": "2026-09-20"},
    "base_rates": {"zone_a": {"mzhs": 937.48, "lt": 863.35, "gk": 1003}, "zone_b": {"mzhs": 884.41, "lt": 920.26}},
    "components": {"mzhs": 133328, "lt": 102575, "gk": 3455, "pv": 170171},
    "per_wagon_no_vat": 409529,
    "per_wagon_with_vat": 475053.64,
    "per_tonne_no_vat": 6022.49,
    "per_tonne_with_vat": 6986.08,
    "currency": "KZT",
    "note": "Реконструкция TARIFFKZH2004_GK: МЖС+ЛТ+ГК+ПВ, ступенчатый множитель. Зона B задаётся kmZoneB (по умолчанию весь путь — зона A)."
  }
}
```

`rate = 409529` — эталон оракула «Полюса» для Алматы I → Караганда-Сортировочная (1100 км, уголь,
68 т, зона A): МЖС 133328 + ЛТ 102575 + ГК 3455 + ПВ 170171 = 409529 ₸/вагон без НДС; с НДС 16 % —
475053.64; за тонну — 6022.49.

Тот же груз с маршрутом по сети — Алматы I → Чемолган:

```bash
curl -s -X POST http://localhost:8063/api/tariff/calculate \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"from":700007,"to":703700,"cargo_etsng":"16101","mass":68,"date":"2026-01-01"}'
```

В ответе: `distance: 27`, `distance_source: "network"`, `route` с `km: 27, km_e: 27, km_t: 0`,
`status: "ok"`, `rate: 88545`, `approximate: false`, `warnings: ["Тип вагона не указан: расчёт как для
крытого вагона."]` (полный JSON — в `docs/openapi.yaml`).

Поле `status` в ответе HTTP 200:

| status | Что значит |
|---|---|
| `ok` | ставка рассчитана, `rate` — целое число тенге за вагон без НДС |
| `cargo_unmapped` | код ЕТСНГ не сопоставлен с калиброванной группой; `rate: null`, `breakdown.known_groups` — 13 известных групп |
| `wagon_not_calibrated` | схема вагона/груза не откалибрована; `rate: null`, `breakdown.known_wagons` — поддерживаемые типы |
| `date_not_covered` | для даты нет периода ставок (тариф известен с 2026-01-01); `rate: null` |

`approximate: true` — использована интерполяция/экстраполяция или данные вне проверенного диапазона,
подробности в `warnings`.

Ошибки HTTP 422 (пример — станции нет в сети, `distance` не передан):

```bash
curl -s -X POST http://localhost:8063/api/tariff/calculate \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"from":700007,"to":999999,"mass":68}'
```

```json
{"ok":false,"error":"distance_required","missing":["999999"],"hint":"Станции нет в сети узлов КЗХ — укажите расстояние (км) и км в зоне B вручную."}
```

Ошибки валидации — стандартный формат Laravel: `{"message": "...", "errors": {"mass": ["..."]}}`.

## Данные и справочники

Все файлы лежат в `src/database/seeders/data` и являются выгрузками из установки LTR32 «Полюс-2026»
и результатами калибровки.

| Файл | Что это | Кто использует |
|---|---|---|
| `tariff_kzh_model.json` | Калибровочная модель КЗХ-2004: 13 групп грузов ЕТСНГ с базовыми ставками зон A/B (тенге), пояса N(d) на 1–3300 км, поправка на массу (30–80 т), схемы вагонов 1/2/19/20/27, периоды ставок, НДС 16 %, база ПВ 3705, список ограничений | `KzhTariffCalculator` |
| `kzh_network.json` | Сеть узлов КЗХ из выгрузок «Маршрут перевозки»: 494 узла (ЕСР → название), 500 рёбер `[A, B, км, км электротяги, допущение]` | `KzhNetwork` (`/route`, `/calculate`) |
| `distance_kzh.json` | Таблица поясов из `VtkTb.Dll NET_KZHDIST`: 23 пояса, 30 станций (`code → zone`), матрица расстояний 23×22/2, 5 исключённых кодов | `KzhDistanceData` (`/distance`), `KzhStationSeeder` |
| `stations_named.csv` | Полный атлас станций из `LtrA.Dat` (64-байтные записи): `esr,name,type,city`; после дедупликации 9111 станций | `StationSeeder` → таблица `stations` |
| `stations_esr.csv` | Соответствие `code5 → esr6` (8351 строка) | справочный, в рантайме не читается |
| `kzhmzs_meta.json`, `kzhmzs_rates_raw.csv` | Метаданные и сырая выгрузка таблицы `KzhMzs.Dat`: 50 355 троек int32 (три класса по блоку и позиции) | справочные (калибровка), в рантайме не читаются |
| `kzh_mzhs_oracle.csv` | Эталонные точки оракула GUI: `full_km, el_km, mult_mzhs, base_mzhs, split, route, note` | справочный (сверка), в рантайме не читается |
| `tariff_kzh_coeffs.json` | Целочисленные константы (FILD/FIMUL), снятые из памяти `Ltr32m`, и масштабы | вспомогательный, в рантайме не читается |
| `refs/out_etsng.csv` | Справочник ЕТСНГ: коды и наименования грузов (~43 461 строка) | справочный; расчёт сопоставляет груз по группам, встроенным в `tariff_kzh_model.json` |
| `refs/out_tnved.csv` | Справочник ТН ВЭД (~15 698 строк) | справочный, в API не используется |
| `refs/variants.json` | Варианты/тарифные схемы (код → наименование, например ВР10, РЕФМ) | справочный, в API не используется |

- Периоды ставок в `tariff_kzh_model.json`: 2026-01-01…2026-09-20 — базовые (сверен с оракулом);
  2026-09-21…2026-11-30 — МЖС × 1.235 (с «Полюсом» не сверялся, ответы помечаются `approximate`);
  с 2026-12-01 — МЖС × 1.235 и ЛТ × 1.235 (сверен по двум расчётам «Полюса»); ГК и ПВ не индексируются,
  груз 226 (сжиженный газ) не индексируется.
- Пересев таблиц станций идемпотентен: `docker compose run --rm artisan migrate --seed` (или отдельные
  `db:seed --class=KzhStationSeeder` — upsert 30 станций, `db:seed --class=StationSeeder` — upsert 9111 станций).

## Запуск тестов

```bash
docker exec -w /var/www/laravel php63 php artisan test
```

Результат запуска на этой машине: `Tests: 68 passed (2721 assertions)`, ~1 с. Наборы в `tests/Feature/`:
`DistanceTest.php` (матрица поясов и `/api/tariff/distance`), `DistanceModeTest.php` (режимы 1/2),
`NetworkTest.php` (сеть КЗХ, маршруты, `/route`, `/calculate` по сети), `TariffTest.php` (периоды ставок,
эталон 409 529 ₸, зона B, массы, схемы 2/19/20/27, коды ЕТСНГ, цистерны), `StationSearchTest.php` (поиск
по атласу), `DatabaseSeederTest.php`, `ReferenceBooksTest.php`, `OracleCsvTest.php`, `TariffWiringTest.php`,
`ExampleTest.php`. Тесты идут на SQLite в памяти (`phpunit.xml`: `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`),
без PostgreSQL, и читают справочники из `database/seeders/data`.

## Ограничения

### Сверка с оригиналом

- Эталон — 328 строк оракула GUI «Полюс-2026» (серии 2–10). По таблицам `KzhMzs.Dat` сверено 243/248
  строк; отклонений > 0,5 ₸ после интеграции таблиц и поясов нет (142 строки серий 2/5/8);
  цистерны — 72 уникальные строки / 275 проверок компонентов, 0 расхождений (схемы 21–26 — только
  два расстояния 1100/2252 км при 68 т). Подробности — `docs/06_TARIFF_ENGINE.md` §11–13.
- Остаточные расхождения: пояс 0 (≤ 50 км) — эмпирическое правило (6 строк оракула); 27 км при 40/60 т —
  около 1,8 % (один пояс N); период 21.09–30.11.2026 не сверялся с «Полюсом»; при пересчёте декабрьских
  баз через ×1.235 возможны ±2 ₸ из-за округления базовых ставок.
- Точные границы поясов — гипотеза сетки (20/30/40/50/100 км). Маршрут в нескольких км от предела может
  попасть в соседний пояс без флага `approximate` (широкие интервалы: 27–57, 71–100, 109–137, 367–391,
  639–662 км).

### Вне проверенного диапазона

- Расстояния: пояса измерены на 21–3100 км. 2–20 км и 3101–3200 км не измерены — N интерполируется по
  центрам поясов, `approximate = true`; свыше 3300 км — экстраполяция по ближайшей паре, `approximate = true`.
- Масса: поправка к поясу проверена на 30–80 т (выше 68 т — на 543–2252 км; ниже 68 т — на 27–2252 км,
  на коротких расстояниях — только уголь; 1100 км / 50 т — −0,41 %, 2252 км / 40 т — +0,23 %).
  Вне 30–80 т — предупреждение в `warnings` и `approximate = true`. Минимальная весовая норма КТЖ не
  установлена; выше 68 т на расстояниях вне 543–2252 км поправка не проверялась. В диапазоне 60–68 т
  линия подобрана по 8 строкам схемы 1; 466–468 км при 60–65 т — около 0,7 %.
- Даты: ставки известны только с 01.01.2026; для более ранних дат — `status=date_not_covered`.

### Схемы вагонов

- Откалиброваны: схема 1 (крытый, платформа, полувагон общего парка), схема 2 (собственные крытый,
  платформа, полувагон; без ПВ), схемы 19 и 27 (цистерна общего парка — схема зависит от группы груза),
  схема 20 (собственная цистерна; без ПВ). Эквивалентность «крытый = платформа = полувагон» измерена на
  одном маршруте (1100 км, 68 т, уголь).
- Не откалиброваны схемы 21–26 (цистерны для сжиженных газов, спиртов, скоропортящихся/зерновых; для них
  сняты только 1100 и 2252 км при 68 т) → `status=wagon_not_calibrated`. Прочие типы вагонов
  (рефрижератор и т. п.) и грузы без калиброванной группы → `wagon_not_calibrated` / `cargo_unmapped`.
  Разрядные грузы не определяются. Собственные цистерны без специализации считаются по схеме 20
  (для групп со специализированной схемой добавляется предупреждение).
- Схемы 2/19/20/27 — табличные (T, k, c по поясам): между измеренными поясами погрешность T достигает
  ~4 % на расстояниях до 160 км и ~2 % с 260 км; такие расчёты помечаются `approximate`.
- Схема 2 ниже 68 т измерена только на 543–2252 км; ниже 27 км при массе ниже 68 т формула применяется
  без проверки.

### Зона B

- По зонам делятся только МЖС и ЛТ; ГК и ПВ считаются от полного расстояния. Базы для угля:
  зона A — МЖС 937.48, ЛТ 863.35; зона B — МЖС 884.41, ЛТ 920.26 (до 20.09.2026).
- Зона A — две магистрали: Алматы → Сарыагаш и Алматы → Кокшетау. Зона B — запад за Арысью (825 км),
  восток и все ветви.
- Км зоны B определяет вызывающий: поле `km_zone_b`. Если оно не задано, а маршрут взят из сети КЗХ,
  зона B **оценивается по неэлектрифицированной части маршрута** (`km_t`) — это аппроксимация, а не
  точная карта зон: на эталонных маршрутах Полюса (Алматы → Караганда, Алматы → Актобе) она совпадает
  с оригиналом до тенге, иначе может отличаться. В `warnings` попадает предупреждение, что разбивка
  оценена. Точное значение задаётся полем `km_zone_b`; при ручном расстоянии без него принимается 0
  (весь путь в зоне A).
- Вид тяги на рёбрах сети выведен из итогов маршрутов «Полюса»; если на каком-то ребре он принят по
  допущению, `traction_assumed = true` и в `warnings` добавляется предупреждение.
- Если станций нет в сети КЗХ (494 узла), расстояние и км зоны B нужно передать вручную;
  иначе — HTTP 422 `distance_required`.

### Не моделируется

- Вычеты ст. 13 на пограничных стыках, концессия ДТЖ (−151 км, Шар–Новоустькаменогорск), расстояния
  свыше 5000 км, варианты парка 2/3, секции X/Y/Z/W `KzhMzs.Dat`, тарифы ВТК (МТТ/ЕТТ/СНГ/Литва/Грузия,
  `VtkR.Cnf`).
- Глинозём — только код 151060; коды 22602/22606/22610 считаются по ставкам нефтепродуктов, остальные
  коды группы 226 — сжиженный газ (не индексируется).

## О реконструкции

Проект воспроизводит расчётную часть движка `VtkTb.Dll` (экспорты `TARIFFKZH2004_GK/MZS/LT/PV` и
`NET_KZHDIST`) и табличные данные `KzhMzs.Dat` / `Ltr.Cnf`, извлекая их из установки LTR32
«Полюс-2026». Формулы и коэффициенты получены обратной разработкой (дизассемблирование `Ltr32m.Exe`
и `VtkTb.Dll`, снятие значений из памяти) и подтверждены сравнением с расчётами GUI на 328 контрольных
строках. Это не исходный код и не официальные таблицы перевозчика: совпадение гарантировано только в
пределах проверенных диапазонов, описанных выше, а сами ставки — Прейскурант 10-01 издания 2004 г. в
редакции «Полюса» на 2026 г. — требуют сверки с действующими документами КТЖ. Подробное описание
движка, таблиц и открытых вопросов — в `docs/06_TARIFF_ENGINE.md`.
