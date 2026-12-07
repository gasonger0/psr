# AGENTS.md — psr

Система планирования производства и смен сотрудников на кондитерской фабрике. Laravel 11 (PHP 8.2) + Vue 3 (Composition API, Pinia, ant-design-vue, Vite) + MySQL 8.0. Ветка `main`, production, активный рефакторинг. Владелец: gasonger0.

Ниже описана работа системы с персоналом: доска персонала, отчёт по персоналу, управление персоналом в реестре «Компания».

## Ключевая механика: смена (сессия)

Вся работа с персоналом привязана к **смене** = пара `date` (YYYY-MM-DD) + `isDay` (bool, день/ночь):

- Хранится в cookies `date` и `isDay`; обновляется `POST /api/update_session` ([routes/api.php](routes/api.php)).
- Middleware `App\Http\Middleware\ParseSession` кладёт их в request attributes.
- Трейт [app/withSession.php](app/withSession.php) (`scopeWithSession`) фильтрует выборки моделей по `date` + `isDay`.
- Все роуты [routes/api.php](routes/api.php) обёрнуты в `web` + `ParseSession`; CRUD-роуты дополнительно в `ForceJsonResponse`.
- Хелперы сессии: `Util::getSessionAsArray`, `Util::appendSessionToData`, `Util::getCurrentTime` ([app/Util.php](app/Util.php)).

Любая новая сущность смены должна получить колонки `date` + `isDay` и использовать `withSession`.

---

## 1. Доска персонала

Главный экран работы со сменой: колонки-линии, на которых размещены карточки работников. Включается свитчем «Продукция/Работники» в тулбаре.

### Фронтенд

- [resources/js/vueapp/components/boards/workers/board.vue](resources/js/vueapp/components/boards/workers/board.vue) — доска:
  - колонки линий ([components/common/lineForm.vue](resources/js/vueapp/components/common/lineForm.vue)), карточки работников ([components/boards/workers/card.vue](resources/js/vueapp/components/boards/workers/card.vue));
  - drag&drop карточки между линиями: если у работника уже есть текущий слот — `workerSlotsStore._change` (перевод), иначе `_create` (постановка);
  - список «Не задействованы» (линия `-1`) и форма добавления нового сотрудника (ФИО + компания);
  - режимы переключателем «Планирование/Коррекция» (`editMode`): в планировании слот создаётся на рабочее время линии (`line.work_time`), в коррекции — с текущего момента; в не-edit режиме каждые 3 с обновляется текущее состояние работников (`monitor()`);
  - кнопка «Распечатать график» → `GET /api/workers_slots/print`.
- [components/boards/workers/card.vue](resources/js/vueapp/components/boards/workers/card.vue) — карточка: ФИО, компания, время обеда, иконка «на обеде», попап «Заменить» (`_replace`), убрать со смены (`_delete`: досрочно или не вышел).
- Stores (Pinia):
  - [store/workers.ts](resources/js/vueapp/store/workers.ts) — `workers`, `_load/_create/_update/_delete`, `getByLine` (текущая линия через `current_line_id`), обед через `calcBreak`;
  - [store/workerSlots.ts](resources/js/vueapp/store/workerSlots.ts) — `slots` текущей смены, `_create/_change/_replace/_delete/_remove`, `getCurrent` (слоты по текущему времени), `unserialize` корректирует переход через полночь в ночной смене.

### Бэкенд

`GET /api/workers/get` ([WorkersController](app/Http/Controllers/WorkersController.php)) — все работники + `break` за смену: `WorkersBreaks::getOrInsert` **создаёт обед на лету** (по умолчанию день: 12:00–13:00, ночь: 00:00–01:00).

`/api/workers_slots/*` ([SlotsController](app/Http/Controllers/SlotsController.php)):
- `get` — слоты смены (`withSession`);
- `create/update/delete` — CRUD; `delete` с `delete=true` — «не вышел» (удаление слота), `delete=false` — досрочное окончание (`ended_at = now`);
- `change` — перевод на другую линию: старый слот режется по текущему времени, создаётся новый на остаток;
- `replace` — замена работника на слоте, аналогично через разрез времени;
- `down` (static) — начисляет `down_time` слотам линии при простое (вызывается из логики линий);
- `print` — xlsx «График_<дата>-<смена>.xlsx» (SimpleXLSXGen).

### БД

`workers`, `slots`, `workers_breaks` — структура в разделе «Структура БД».

---

## 2. Отчёт по персоналу

### Фронтенд

- Кнопка «Отчёт» в тулбаре ([components/common/toolbar.vue](resources/js/vueapp/components/common/toolbar.vue)) → [components/modals/result.vue](resources/js/vueapp/components/modals/result.vue): список работников, задействованных в смене (пересечение `workerSlotsStore.slots`), с чекбоксом участия и полем КТУ.
- `workersStore._result()` → `POST /api/get_xlsx` с массивом `{worker_id, ktu}`; ответ — ссылка на сформированный файл.

### Бэкенд

`TableController::getFile` ([app/Http/Controllers/TableController.php](app/Http/Controllers/TableController.php)) — xlsx «Наряд за <дата>_день/ночь»:
- по линиям → по работникам строки: отработано часов по плану (`Util::getLinesPersonalTime`), по факту (слоты), простои (`slots.down_time`), итого (формула), КТУ из payload, итого с КТУ;
- суммы ИТОГО по линиям, блок «Компании» (чел-часы и стоимость простоя через `companies.stay_cost`);
- формулы вставляются как xlsx-формулы (`<f>=...</f>`) — руками строки в файл не писать, см. комментарий в [ProductsDictionaryController.php](app/Http/Controllers/ProductsDictionaryController.php).

Отдельно: «Распечатать график» на доске → `GET /api/workers_slots/print` → `SlotsController::print` — «СПИСОК РАБОЧИХ»: компания, обед, по каждой линии начало/конец слотов.

### БД

Читает `slots`, `workers`, `workers_breaks`, `companies`; простоями управляет журнал `logs` (см. ниже).

---

## 3. Реестр «Компания» — управление персоналом

### Фронтенд

- Тулбар → «Реестры» → «Компания» (модалка `workers`) → [components/modals/company.vue](resources/js/vueapp/components/modals/company.vue). Вкладки:
  1. **Работники** — таблица ФИО + Компания ([store/workers.ts](resources/js/vueapp/store/workers.ts));
  2. **Ответственные** — ФИО + Должность ([store/responsibles.ts](resources/js/vueapp/store/responsibles.ts));
  3. **Компании** — Наименование + Стоимость простоя ([store/companies.ts](resources/js/vueapp/store/companies.ts)).
- Колонки таблиц и справочник должностей (`positions`) — в [store/dicts.ts](resources/js/vueapp/store/dicts.ts).
- Паттерн inline-редактирования: `Input` по фокусу вызывает `edit(record)` (кеш оригинала в `original`), иконки Сохранить/Отмена/Удалить в колонке `actions`; новая строка добавляется локально (`isEditing: true`), при закрытии модалки несохранённые строки выкидываются (`exit()`).

### Бэкенд

- `/api/workers/*` — CRUD ([WorkersController](app/Http/Controllers/WorkersController.php)): дубликат по `title` запрещён (`Util::checkDublicate`); `create` дополнительно создаёт обед (`workers_breaks`) на текущую смену; `update` обновляет и обед из `payload.break`.
- `/api/responsibles/*` — CRUD ([ResponsibleController](app/Http/Controllers/ResponsibleController.php)).
- `/api/companies/*` — CRUD ([CompaniesController](app/Http/Controllers/CompaniesController.php)): дубликат по `title` запрещён.

### БД

`workers`, `responsible`, `companies` — структура ниже.

---

## Структура БД (персонал)

| Таблица | Колонки | Примечания |
| --- | --- | --- |
| `workers` | `worker_id` PK, `title`, `company_id` | Без timestamps (`$timestamps = false` у всех таблиц ниже). Изначально была колонка `company` (char) — переименована в `company_id` |
| `slots` | `slot_id` PK, `worker_id` FK→workers (cascade), `line_id` FK→lines (cascade), `started_at`, `ended_at` (datetime), `date`, `isDay`, `down_time` (time, минуты простоя) | Слот работника на линии в смене |
| `workers_breaks` | `break_id` PK, `worker_id` FK→workers (cascade), `date`, `isDay`, `started_at`, `ended_at` | Обед работника на смену; создаётся автоматически при первом запросе (`getOrInsert`) |
| `companies` | `company_id` PK, `title`, `stay_cost` (int, стоимость часа простоя) | `stay_cost` добавлен миграцией 2026_02_25 |
| `responsible` | `responsible_id` PK, `title`, `position` | Колонка `name` переименована в `title`; create-миграции нет (таблица из дампа) |
| `logs` | `log_id` PK, `action`, `extra`, `type`, `workers` (csv worker_id), `people_count`, `line_id`, `date`, `isDay`, `started_at`, `ended_at` | Журнал простоев. `Logs::create` сам считает `workers`/`people_count` по слотам линии на время простоя; печать — `GET /api/logs/load` |

FK на `slots.worker_id`/`line_id` добавлены миграцией `2026_03_03_160154_add_relations.php`.

## Подводные камни

- **Eloquent relations неверны — не полагаться на них**: `Workers::slots()` (FK `slot_id`), `Slots::worker()` (`hasOne` вместо `belongsTo`), `Companies::workers()` (ссылается на несуществующую колонку `company`). Связи в коде строятся явными `where` (см. `LogsController`, `SlotsController::print`).
- `Schema::create('companies')` встречается в **двух** миграциях (`2025_07_03_200608…` и `2025_07_24_182708…`) — на свежей БД полный прогон миграций может упасть; актуальная структура — вторая + `stay_cost`.
- Дубликаты: работники и компании — по `title`; слоты допускают пересечения по времени (валидации на бэке нет).
- Время на бэке хранится строкой `Y-m-d H:i:s`, сериализация/десериализация dayjs — в сторах (`format` из `dicts.ts`); ночная смена: корректировка перехода через полночь в `workerSlots.unserialize`.
- Ночная смена: `slots.unserialize` на фронте добавляет/вычитает день у `ended_at` при переходе через полночь — не дублировать эту логику на бэке без необходимости.
