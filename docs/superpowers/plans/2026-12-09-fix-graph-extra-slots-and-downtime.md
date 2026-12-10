# План фикса: лишние слоты в «Редактировать график» и расчёты файла простоев

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Убрать лишние слоты из «Редактировать график» и починить время/расчёты в файле простоев (после переноса начала линии 8:00→9:00 простой записался как 8:00–16:18, формулы дают ошибки).

**Architecture:** Два корня. (1) Простой: ветка «Перенос начала работы линии» в `LinesController::update` пишет `ended_at = Util::getCurrentTime()` (время клика) вместо нового начала линии; это и есть «8:00–16:18». (2) Файл простоев делает Excel-арифметику по текстовым ячейкам времени (`H:i:s`) — так нельзя; отчёт плана изготовления (`getPlans`) таких формул не строит и считает всё на сервере — переносим этот паттерн в простои. (3) «Лишние слоты» в графике — битые строки, созданные до фикса (инвертированные времена/дубли), график показывает их честно; чиним данные на проде + ставим валидацию против новых битых слотов.

**Tech Stack:** PHP 8.2, Laravel 11, MySQL 8, SimpleXLSXGen 1.4.12, PHPUnit.

**Spec:** замечания тестировщиков от 2026-12-09:
1. В «Редактировать график» попали другие слоты.
2. Перенесли начало работы линии на 1 час (8:00→9:00), а простой зафиксировался как 8:00–16:18, плюс ошибки в формулах.
3. Проверить на живых данных: корректность данных слотов с бэкенда; не попадают ли лишние слоты в график; перенести сборку формул из файла-отчёта плана изготовления в файл простоев.

Важно: локальная БД (`ps` в docker) содержит данные только до 2026-10-30 — проверки «на живых данных» за 08.12 выполняются на проде по SQL из Task 1. **UPD 2026-12-10:** в docker загружен свежий дамп прода (`psr (8).sql`), гипотезы подтверждены на реальных данных (см. Task 1 — результаты вписаны); найден дополнительный корень — продуктовые планы получают время реального «сегодня» (Task 0).

## Global Constraints

- Без новых зависимостей.
- Бэкенд-тесты: PHPUnit, стиль [tests/Feature/DowntimeTest.php](../../../tests/Feature/DowntimeTest.php) — прямые вызовы контроллеров через `Request::create(...)` + `$request->attributes->set('date'|'isDay', ...)`, без `RefreshDatabase`, тестовая БД `testing` (запуск: `DB_HOST=127.0.0.1 php artisan test`), каждая строка удаляется в `tearDown()`.
- Коммиты внутри задач не делаются: один общий коммит в конце (по договорённости).
- Паттерн чисел: все расчётные ячейки xlsx пишутся серверными числами через `number_format($v, 2, '.', '')`; время (`H:i`) остаётся строкой только для показа, арифметика Excel по нему запрещена (паттерн `getPlans`).
- Фронтенд не меняется в этом плане.

---

### Task 0: Продуктовые планы — время из сессии, а не реальное «сегодня»

**Files:**
- Modify: [resources/js/vueapp/store/productsPlans.ts:178-186](../../../resources/js/vueapp/store/productsPlans.ts) — функция `add()`

**Interfaces:**
- Consumes: `getTimeString()` из [resources/js/vueapp/functions.ts](../../../resources/js/vueapp/functions.ts) (дата сессии + текущие часы).
- Produces: новые планы получают `ended_at` в дате сессии; цепочка `products_plan` → `LinesController::updateLinesTime` → `lines_extra` больше не тянет в окно линии вчерашнюю дату.

**Суть (подтверждено на дампе прода):** в дампе планы смены 08.12 имеют времена 07.12, планы 09.12 — времена 08.12. `add()` писал `ended_at: dayjs.default()` — реальное «сегодня» (07.12), хотя сессия планировалась на 08.12. `updateLinesTime` копирует эти времена в `lines_extra` окна линии смены → окна линий на день раньше → слоты с `started_at = время клика` и `ended_at = чужое окно` (инвертированные, «14:12»/«10:53») — их и видно в «Редактировать график».

- [ ] **Step 1: Поправить `add()`**

```ts
    function add(slot_id: number, started_at: dayjs.Dayjs, amount: number) {
        plans.value.push({
            slot_id: slot_id,
            started_at: started_at,
            ended_at: getTimeString(),
            amount: amount,
            delay: 0
        });
        return plans.value.at(-1);
    }
```

(импортировать `getTimeString` в начале файла: `import { getTimeString } from '../functions';`)

- [ ] **Step 2: Сборка**

Run: `npm run build`
Expected: сборка без ошибок.

- [ ] **Step 3: Ручная проверка** (браузер): на доске продукции поставить план на будущую смену → в `products_plan` (или в модалке) у нового плана `ended_at` с датой сессии, а не сегодняшней; окно линии в шапке не уехало на вчера.

---

### Task 1: Диагностика прода (SQL, код не меняется)

**Files:**
- Не изменяются.

**Interfaces:**
- Produces: решение — чистить ли данные (Task 5) и какие именно строки.

- [ ] **Step 1: Проверить наличие битых слотов за 2026-12-08 на проде**

```sql
-- а) инвертированные слоты (начало >= конца) — создавались старым кодом («14:12»)
SELECT slot_id, worker_id, line_id, started_at, ended_at, date, isDay
FROM slots
WHERE date = '2026-12-08' AND started_at >= ended_at;

-- б) точные дубли (тот же рабочий+линия+времена, повторные постановки)
SELECT worker_id, line_id, started_at, ended_at, COUNT(*) c
FROM slots
WHERE date = '2026-12-08'
GROUP BY worker_id, line_id, started_at, ended_at
HAVING c > 1;

-- в) слоты вне окна линии (line.lines_extra за эту смену)
SELECT s.slot_id, s.worker_id, s.line_id, s.started_at, s.ended_at,
       le.started_at AS line_start, le.ended_at AS line_end
FROM slots s
LEFT JOIN lines_extra le
  ON le.line_id = s.line_id AND le.date = s.date AND le.isDay = s.isDay
WHERE s.date = '2026-12-08'
  AND (le.line_id IS NULL
       OR s.started_at < le.started_at
       OR s.ended_at > le.ended_at);
```

- [ ] **Step 2: Найти строку простоя «8:00–16:18» и её источник**

```sql
SELECT l.log_id, l.line_id, l.action, l.started_at, l.ended_at,
       le.started_at AS line_start, le.ended_at AS line_end
FROM logs l
JOIN lines_extra le
  ON le.line_id = l.line_id AND le.date = l.date AND le.isDay = l.isDay
WHERE l.date = '2026-12-08'
  AND l.started_at = '2026-12-08 08:00:00';
```

Expected: найдётся строка с `action` вида «Перенос начала работы линии по причине: …» и `ended_at` ≈ времени клика оператора (например 16:18). Это подтверждает корень: ветка `cancel_reason` в `LinesController::update`.

- [ ] **Step 3: Проверить, что бэкенд слотов возвращает ровно смену**

Код корректный: `GET /api/workers_slots/get` = `Slots::withSession($request)` (фильтр `date`+`isDay`). Сверка с продом:

```sql
-- что должен вернуть бэкенд для дневной смены 08.12 (cookie date=2026-12-08, isDay=1)
SELECT slot_id, worker_id, line_id, started_at, ended_at, no_show
FROM slots WHERE date = '2026-12-08' AND isDay = 1 ORDER BY line_id, worker_id;
```

Если в этом списке есть строки из пунктов (а)/(б)/(в) — «лишние слоты в графике» объяснены: график-модалка показывает все слоты смены без фильтра, и это правильно; лишние — битые данные.

**Результаты на дампе прода `psr (8).sql` (загружен в docker 2026-12-10):**
- (а) инвертированные слоты 08.12: **22 строки** (started_at 12:50–14:34, ended_at 10:53/08:56/09:14 — «клик vs окно линии»).
- (б) дубли: нет.
- (в) вне окна линии: почти все дневные слоты 08.12 — окна `lines_extra` 08.12 содержат времена **07.12** (например линия 13: окно 07.12 08:30:35–10:53:29).
- Причина (в): `products_plan` на 08.12 имеет времена 07.12 (Task 0), `LinesController::updateLinesTime` копирует их в окна линий.
- Лог «8:00–16:18» найден: `log_id=29`, line 14: `started_at='2026-12-08 08:00:00'` (старое начало из заражённого окна), `ended_at='2026-12-09 16:18:27'` (время клика оператора), `date='2026-12-09'` — перенос «8:00→9:00» 09.12 (Task 2 чинит код; строку правим SQL в Task 5).
- NULL-окна за 08.12: нет (этот баг на проде не проявился).

---

### Task 2: Простой «Перенос начала» — конец = новое начало линии

**Files:**
- Modify: [app/Http/Controllers/LinesController.php:103-112](../../../app/Http/Controllers/LinesController.php) — ветка `cancel_reason` в `update()`
- Create: [tests/Feature/LinesCancelReasonTest.php](../../../tests/Feature/LinesCancelReasonTest.php)

**Interfaces:**
- Consumes: ничего.
- Produces: лог переноса пишется окном `[старое начало, новое начало]`; `LogsController::create` (существующий) сам посчитает `people_count` по этому окну.

**Суть:** сейчас `'ended_at' => Util::getCurrentTime($request)` (время клика, 16:18). Должно быть новое начало линии из запроса (9:00).

- [ ] **Step 1: Написать падающий тест**

```php
<?php

namespace Tests\Feature;

use App\Http\Controllers\LinesController;
use App\Models\Companies;
use App\Models\Lines;
use App\Models\LinesExtra;
use App\Models\Logs;
use App\Models\Workers;
use Illuminate\Http\Request;
use Tests\TestCase;

class LinesCancelReasonTest extends TestCase
{
    private const DATE = '2026-12-08';

    private Lines $line;
    private Companies $company;
    private Workers $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Companies::create(['title' => 'ТестКомпания', 'stay_cost' => 100]);
        $this->worker = Workers::create(['title' => 'Тестов Сотрудник', 'company_id' => $this->company->company_id]);
        $this->line = Lines::create(['title' => 'Линия А', 'type_id' => 2]);
        LinesExtra::create([
            'line_id' => $this->line->line_id,
            'date' => self::DATE,
            'isDay' => 1,
            'started_at' => self::DATE.' 08:00:00',
            'ended_at' => self::DATE.' 20:00:00',
        ]);
    }

    protected function tearDown(): void
    {
        Logs::where('line_id', $this->line->line_id)->delete();
        LinesExtra::where('line_id', $this->line->line_id)->delete();
        Workers::where('worker_id', $this->worker->worker_id)->delete();
        Companies::where('company_id', $this->company->company_id)->delete();
        Lines::where('line_id', $this->line->line_id)->delete();
        parent::tearDown();
    }

    public function test_cancel_reason_logs_window_from_old_to_new_start(): void
    {
        $request = Request::create('/lines/update', 'PUT', [
            'line_extra_id' => LinesExtra::where('line_id', $this->line->line_id)->first()->line_extra_id,
            'line_id' => $this->line->line_id,
            'title' => 'Линия А',
            'started_at' => self::DATE.' 09:00:00', // перенесли начало 8:00 -> 9:00
            'ended_at' => self::DATE.' 20:00:00',
            'cancel_reason' => 1,
            'cancel_reason_string' => 'Тестовая причина',
        ]);
        $request->attributes->set('date', self::DATE);
        $request->attributes->set('isDay', true);

        (new LinesController)->update($request);

        $log = Logs::where('line_id', $this->line->line_id)->first();
        $this->assertSame(self::DATE.' 08:00:00', $log->started_at);
        $this->assertSame(self::DATE.' 09:00:00', $log->ended_at);
    }
}
```

- [ ] **Step 2: Запустить тест, убедиться что падает**

Run: `DB_HOST=127.0.0.1 php artisan test --filter LinesCancelReasonTest`
Expected: FAIL — `ended_at` = текущее время, не 09:00.

- [ ] **Step 3: Поправить ветку** — [LinesController.php:103-112](../../../app/Http/Controllers/LinesController.php):

```php
        $log = null;
        if ($request->post('cancel_reason')) {
            // TODO Ищем старый лог с такой причиной
            $log = LogsController::create([
                'line_id' => $line->line_id,
                'action' => 'Перенос начала работы линии по причине: '.$request->post('cancel_reason_string'),
                'started_at' => $old['started_at'],
                // простой длится от старого начала линии до нового начала
                'ended_at' => $request->post('started_at'),
            ] + Util::getSessionAsArray($request));
        }
```

- [ ] **Step 4: Запустить тест, убедиться что проходит**

Run: `DB_HOST=127.0.0.1 php artisan test --filter LinesCancelReasonTest`
Expected: PASS

---

### Task 3: Файл простоев — серверные числа вместо формул по времени (паттерн getPlans)

**Files:**
- Modify: [app/Http/Controllers/LogsController.php](../../../app/Http/Controllers/LogsController.php) — `print()`
- Create: [tests/Feature/DowntimePrintNumbersTest.php](../../../tests/Feature/DowntimePrintNumbersTest.php)

**Interfaces:**
- Consumes: нет.
- Produces: `print()` больше не пишет Excel-формул по ячейкам времени; колонки «Итого часов простоев», «Стоимость» и «ИТОГО ПО ЛИНИЯМ» — числовые строки, посчитанные на сервере.

**Суть:** ячейки времени записываются строками `H:i:s`; Excel-арифметика по ним даёт `#ЗНАЧ!`. Отчёт плана изготовления (`TableController::getPlans`) не ссылается формулами на ячейки времени — все производные значения считает в PHP. Делаем так же.

- [ ] **Step 1: Написать падающий тест**

```php
<?php

namespace Tests\Feature;

use App\Http\Controllers\LogsController;
use App\Models\Companies;
use App\Models\Lines;
use App\Models\Logs;
use App\Models\Workers;
use Illuminate\Http\Request;
use Tests\TestCase;

class DowntimePrintNumbersTest extends TestCase
{
    private const DATE = '2026-12-08';

    private Lines $line;
    private Companies $company;
    private Workers $worker;
    private string $filePath = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Companies::create(['title' => 'ТестКомпания', 'stay_cost' => 100]);
        $this->worker = Workers::create(['title' => 'Тестов Сотрудник', 'company_id' => $this->company->company_id]);
        $this->line = Lines::create(['title' => 'Линия А', 'type_id' => 2]);
        Logs::create([
            'line_id' => $this->line->line_id,
            'action' => 'Остановка работы линии по причине: Тест',
            'date' => self::DATE,
            'isDay' => 1,
            'started_at' => self::DATE.' 09:00:00',
            'ended_at' => self::DATE.' 10:30:00',
            'people_count' => 2,
            'workers' => (string) $this->worker->worker_id,
        ]);
    }

    protected function tearDown(): void
    {
        Logs::where('line_id', $this->line->line_id)->delete();
        Workers::where('worker_id', $this->worker->worker_id)->delete();
        Companies::where('company_id', $this->company->company_id)->delete();
        Lines::where('line_id', $this->line->line_id)->delete();
        if ($this->filePath && file_exists($this->filePath)) {
            unlink($this->filePath);
        }
        parent::tearDown();
    }

    public function test_print_has_no_formulas_over_time_cells(): void
    {
        $request = Request::create('/logs/load', 'GET');
        $request->attributes->set('date', self::DATE);
        $request->attributes->set('isDay', true);

        $response = (new LogsController)->print($request);
        $content = $response->getFile()->getContent();
        $this->filePath = $response->getFile()->getPathname();

        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $content);
        $zip = new \ZipArchive();
        $zip->open($path);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($path);

        // 1.5 часа * 2 человека = 3.00 — серверное число в ячейке «Итого часов»
        $this->assertStringContainsString('3.00', $sheet);
        // формул по ячейкам времени больше нет
        $this->assertStringNotContainsString('<f>', $sheet);
        // времена остались строками для показа
        $this->assertStringContainsString('09:00:00', $sheet);
    }
}
```

- [ ] **Step 2: Запустить тест, убедиться что падает**

Run: `DB_HOST=127.0.0.1 php artisan test --filter DowntimePrintNumbersTest`
Expected: FAIL — в sheet1 есть `<f>` и нет «3.00».

- [ ] **Step 3: Переписать тело `each` в `print()`** — [LogsController.php](../../../app/Http/Controllers/LogsController.php), текущий блок `->each(function ($el) use (&$columns, &$companies, $request, &$lines) { … });` заменить целиком:

```php
            ->each(function ($el) use (&$columns, &$companies, $request, &$lines) {
                $logDuration = Carbon::parse($el->started_at)
                    ->diffInMinutes(Carbon::parse($el->ended_at)) / 60;
                $rowHours = $logDuration * (int) $el->people_count;
                $rowCost = 0.0;

                if (!isset($lines[ $el->line_id ])) {
                    $lines[$el->line_id] = [
                        'title' => $el->line->title,
                        'hours' => 0.0,
                        'cost' => 0.0,
                        'people' => 0
                    ];
                }
                $lines[ $el->line_id]['people'] += (int) $el->people_count;

                if ($el->workers != '' && $el->workers != null) {
                    Slots::where('line_id', $el->line_id)
                        ->withSession($request)
                        ->whereIn('worker_id', explode(',', $el->workers))
                        ->each(function ($slot) use (&$companies, $el, $logDuration, &$rowCost) {
                            $worker = Workers::find($slot->worker_id);
                            $company = Companies::where('company_id', $worker->company_id)->first();
                            if (!$company) {
                                return;
                            }

                            if (!isset($companies[$company->company_id])) {
                                $companies[$company->company_id] = [
                                    'title' => $company->title,
                                    'hours' => 0,
                                    'people' => 0
                                ];
                            }
                            /*
                            Проверка простоя и слота на соприкосновение:
                            1) Если простой кончился раньше слота - скипаем
                            2) Если простой начался во время слота и кончился во время слота, простой фиксируем
                            3) Если простой начался во время слота и кончился позже, то простой фиксируем от его начала до конца слота!
                            4) Если прсотой начался раньше слота, но кончился во время слота, фиксируем
                            */
                            $workerDuration = $logDuration;
                            if ($slot->started_at >= $el->ended_at) {
                                return;
                            // } else if ($slot->started_at <= $el->started_at && $slot->ended_at >= $el->ended_at) {
                            //     // $workerDuration = $workerDuration;
                            } else if ($slot->started_at >= $el->started_at && $slot->ended_at >= $el->ended_at) {
                                $workerDuration = abs(Carbon::parse($slot->started_at)->diffInMinutes(Carbon::parse($el->ended_at))) / 60;
                            } else if ($slot->started_at <= $el->started_at && $slot->ended_at < $el->ended_at) {
                                $workerDuration = abs(Carbon::parse($slot->ended_at)->diffInMinutes(Carbon::parse($el->started_at))) / 60;
                            }

                            $companies[$company->company_id]['hours'] += $workerDuration;
                            $companies[$company->company_id]['people'] += 1;

                            // Простой на линии = сумма простоев
                            $rowCost += ($company->stay_cost ?? 1) * $workerDuration;
                        });
                }

                $lines[ $el->line_id]['hours'] += $rowHours;
                $lines[ $el->line_id]['cost'] += $rowCost;

                $columns[] = [
                    $el->line->title,
                    Carbon::parse($el->started_at)->format('H:i:s'),
                    Carbon::parse($el->ended_at)->format('H:i:s'),
                    $el->people_count,
                    number_format($rowHours, 2, '.', ''),
                    number_format($rowCost, 2, '.', ''),
                    explode(": ", $el->action)[1]
                ];
            });
```

(в шапке `$lines[ $el->line_id ]` убраны массивы-ссылки `hours`/`cost` — теперь это накопительные числа)

- [ ] **Step 4: Итоги «ИТОГО ПО ЛИНИЯМ» серверными числами** — заменить текущий блок:

```php
        array_push($columns, [], ["ИТОГО ПО ЛИНИЯМ", "ЧАС", "СТОИМОСТЬ", "ЧЕЛОВЕК"]);
        foreach ($lines as $line) {
            $columns[] = [
                $line['title'],
                number_format($line['hours'], 2, '.', ''),
                number_format($line['cost'], 2, '.', ''),
                $line['people']
            ];
        }
```

- [ ] **Step 5: Запустить тест, убедиться что проходит**

Run: `DB_HOST=127.0.0.1 php artisan test --filter DowntimePrintNumbersTest`
Expected: PASS

- [ ] **Step 6: Убедиться, что старые тесты простоев не сломались**

Run: `DB_HOST=127.0.0.1 php artisan test --filter "DowntimeTest|DowntimePrintNumbersTest"`
Expected: `DowntimeTest::print_uses_english_formula_syntax` теперь УСТАРЕЛ (проверял `<f>`) — удалить этот тест-метод из [tests/Feature/DowntimeTest.php](../../../tests/Feature/DowntimeTest.php) (заменён `DowntimePrintNumbersTest`), остальные тесты PASS.

---

### Task 4: Защита создания слотов от инвертированных времён

**Files:**
- Modify: [app/Http/Controllers/SlotsController.php:25-34](../../../app/Http/Controllers/SlotsController.php) — `create()`
- Test: [tests/Feature/SlotsControllerTest.php](../../../tests/Feature/SlotsControllerTest.php) — добавить метод в существующий класс

**Interfaces:**
- Consumes: нет.
- Produces: `create()` отклоняет слот с `started_at >= ended_at` (400), такие строки больше не появятся в БД.

- [ ] **Step 1: Написать падающий тест** — в `tests/Feature/SlotsControllerTest.php`:

```php
    public function test_create_rejects_inverted_times(): void
    {
        $response = (new SlotsController)->create($this->futureRequest(
            '/workers_slots/create', 'POST',
            [
                'worker_id' => $this->worker->worker_id,
                'line_id' => $this->lineA->line_id,
                'started_at' => self::DATE.' 14:12:00',
                'ended_at' => self::DATE.' 10:53:00',
            ]
        ));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertNull(
            Slots::where('worker_id', $this->worker->worker_id)
                ->where('line_id', $this->lineA->line_id)
                ->first()
        );
    }
```

- [ ] **Step 2: Запустить тест, убедиться что падает**

Run: `DB_HOST=127.0.0.1 php artisan test --filter SlotsControllerTest`
Expected: FAIL — слот с инверсией создаётся.

- [ ] **Step 3: Валидация в `create()`** — [SlotsController.php:25-34](../../../app/Http/Controllers/SlotsController.php):

```php
    public function create(Request $request)
    {
        if (Carbon::parse($request->post('started_at')) >= Carbon::parse($request->post('ended_at'))) {
            return Util::errorMsg('Время начала слота должно быть раньше времени окончания', 400);
        }
        Util::appendSessionToData($request);
        $result = Slots::create($request->only((new Slots())->getFillable()));
        if ($result) {
            return Util::successMsg($result->toArray());
        } else {
            return Util::errorMsg('Произошла ошибка');
        }
    }
```

- [ ] **Step 4: Запустить тест, убедиться что проходит**

Run: `DB_HOST=127.0.0.1 php artisan test --filter SlotsControllerTest`
Expected: PASS, 4 tests

---

### Task 5: Чистка данных на проде (после резервной копии)

**Files:**
- Не изменяются (только SQL на проде).

**Interfaces:**
- Consumes: результаты Task 1.

- [ ] **Step 1: Сделать резервную копию**

```sql
CREATE TABLE slots_backup_20261208 AS SELECT * FROM slots WHERE date = '2026-12-08';
CREATE TABLE lines_extra_backup_20261208 AS SELECT * FROM lines_extra WHERE date = '2026-12-08';
CREATE TABLE products_plan_backup_20261208 AS SELECT * FROM products_plan WHERE date = '2026-12-08';
```

- [ ] **Step 2: Перештамповать даты планов на дату их смены** (планы 08.12/09.12 несут времена предыдущего дня; ночь `isDay=0` заканчивается следующим днём — для неё `ended_at` +1 день)

```sql
UPDATE products_plan
SET started_at = TIMESTAMP(date, TIME(started_at)),
    ended_at = CASE
        WHEN isDay = 0 THEN TIMESTAMP(DATE_ADD(date, INTERVAL 1 DAY), TIME(ended_at))
        ELSE TIMESTAMP(date, TIME(ended_at))
    END
WHERE date IN ('2026-12-08', '2026-12-09')
  AND DATE(started_at) <> date;
```

- [ ] **Step 3: Перештамповать окна линий так же**

```sql
UPDATE lines_extra
SET started_at = TIMESTAMP(date, TIME(started_at)),
    ended_at = CASE
        WHEN isDay = 0 THEN TIMESTAMP(DATE_ADD(date, INTERVAL 1 DAY), TIME(ended_at))
        ELSE TIMESTAMP(date, TIME(ended_at))
    END
WHERE date IN ('2026-12-08', '2026-12-09')
  AND DATE(started_at) <> date;
```

- [ ] **Step 4: Поправить лог переноса «8:00–16:18»** (log 29: корректное окно простоя = старое начало 09.12 08:00 → новое начало 09.12 09:00; старое начало само было заражено 08.12-датой)

```sql
UPDATE logs
SET started_at = '2026-12-09 08:00:00',
    ended_at   = '2026-12-09 09:00:00'
WHERE log_id = 29;
```

- [ ] **Step 5: Удалить инвертированные слоты**

```sql
DELETE FROM slots WHERE date = '2026-12-08' AND started_at >= ended_at;
```

- [ ] **Step 6: Удалить точные дубли (оставить минимальный slot_id)**

```sql
DELETE s1 FROM slots s1
JOIN slots s2
  ON s2.worker_id = s1.worker_id AND s2.line_id = s1.line_id
 AND s2.started_at = s1.started_at AND s2.ended_at = s1.ended_at
 AND s2.date = s1.date AND s2.isDay = s1.isDay
 AND s2.slot_id < s1.slot_id
WHERE s1.date = '2026-12-08';
```

- [ ] **Step 7: Повторить проверки Task 1** — должно вернуться 0 строк по пунктам (а) и (б). Слоты вне окна линии (пункт (в)) после Step 2–3 должны в основном сойтись с окнами; оставшиеся выбросы оставить на усмотрение заказчика (могут быть легитимными).

- [ ] **Step 8: Проверить файл простоев заново** — «Итого часов простоев» = числу, «Стоимость» = числу, «ИТОГО ПО ЛИНИЯМ» без ошибок, время простоя для переноса = окну линии (09.12 08:00–09:00).

---

## Риски и заметки для исполнителя

- Task 0, Task 2, Task 3 независимы, могут выполняться параллельно; Task 4 независим; Task 5 — только после Task 1 и только на проде с бэкапом.
- Гипотеза «лишние слоты = битые данные» **подтверждена на дампе прода** (22 инвертированных слота + окна линий с датой предыдущего дня); корень дат — Task 0.
- `DowntimeTest::test_print_uses_english_formula_syntax` удаляется в Task 3 Step 6 — он проверял старый подход с формулами.
- В дампе прода также найдены старые инвертированные слоты за октябрь (например `14:23:09 → 14:21:46`) — если тестеры увидят их в графике, применить те же DELETE для их дат.
- После деплоя снова проверить, что на проде работает именно новая сборка (`npm run build` закоммичен в public/build) и применена миграция `2026_12_09_000000_add_no_show_to_slots` (не относится к этому плану, но идёт в том же релизе).
