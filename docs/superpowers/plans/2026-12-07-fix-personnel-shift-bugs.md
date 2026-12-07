# План фикса багов планирования смены персонала (смена 08.12.2026)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Починить 9 багов, найденных при составлении дневной смены на 2026-12-08 (планировалась 2026-12-07 с 12:50 до 15:00).

**Architecture:** Общая корневая причина большинства багов — код определяет «сейчас» как `дата смены + реальное текущее время` и фильтрует по нему слоты, что ломается при планировании будущей смены. План приводит показ доски к «слоты текущей смены» (без привязки к часам), чинит штамповку времени на бэке для будущих смен, приводит часовой пояс приложения к Europe/Moscow и исправляет xlsx-генерацию (русские имена функций, ссылки на заголовки, пустой выбор линий).

**Tech Stack:** PHP 8.2, Laravel 11, MySQL 8, Vue 3 (Composition API + Pinia + ant-design-vue), SimpleXLSXGen 1.4.12, PHPUnit (фронтенд-тест-раннера нет).

**Spec:** список багов от заказчика:
1. При составлении задания люди в столбце обесцвечены и перетащить их нельзя.
2. Нет возможности удалить человека с линии без указания причины.
3. Есть линии, на которых не получилось поставить персонал (Флоупак 7, ОГН, сборка ящиков).
4. По клику на «Скрыть пустые линии» скрываются все линии, даже если на них есть персонал.
5. В окне «Редактировать график» стоят не те люди, что тестер выставил на доске, а время у них тоже отличается.
6. На флоупак 7 не смогли поставить людей вовсе, а в «Редактировать график» уже есть люди с 14:12, хотя линия работает с 8:30 до 10:53.
7. По клику на «Распечатать график» файл пустой.
8. Отчёт также содержит некорректных людей.
9. В отчёте по простоям неправильно проставилось время простоя (разница 1 час), «Итого часов простоев» и «Стоимость» не посчитались (ошибки #ИМЯ! и #ЗНАЧ!), количество людей на линии вовсе стоит 0, а в «Итого по линиям» нет количества людей на линии.

**Решения, согласованные с заказчиком (2026-12-07):**
- Баг 2: клик по иконке = «убрать со смены» сразу (досрочное окончание), подтверждение остаётся только для «Работник не вышел» (полное удаление слота).
- Баги 1/5/6: доска показывает всех, кто поставлен на линию в смене, в обоих режимах (как «Редактировать график»); режим «Коррекция» влияет только на время начала нового слота (сейчас vs рабочее время линии).
- Баг 9: время простоя берётся из окна линии (для будущих смен — начало/конец окна линии по плану, для текущей смены — фактическое текущее время).
- Баг 8: в отчёт «Наряд» попадают только работники, отмеченные галочкой.

## Global Constraints

- Без новых зависимостей (ни composer, ни npm).
- Бэкенд-тесты: PHPUnit в стиле [tests/Feature/ProductsPlanControllerTest.php](../../../tests/Feature/ProductsPlanControllerTest.php) — прямые вызовы методов контроллеров через `Request::create(...)` + `$request->attributes->set('date'|'isDay', ...)`, без `RefreshDatabase` (миграции содержат повторный `Schema::create('companies')` и упадут на свежей БД), тестовая БД `testing` (mysql), каждый тест удаляет созданные строки в `tearDown()`.
- Фронтенд: тест-раннера нет; проверка = `npm run build` (vite-сборка) + ручной чек-лист из задачи. Сохранять стиль проекта: Composition API, Pinia-сторы, русские комментарии.
- Время в БД хранится наивной строкой `Y-m-d H:i:s` московского настенного времени; после Task 1 `APP_TIMEZONE=Europe/Moscow`, все новые `Carbon::parse()` согласованы.
- API-контракты (пути, имена полей payload) не меняются.
- Структура БД не меняется (только UPDATE данных `lines_extra` за 2026-12-08 в Task 5).
- Коммиты внутри задач не делаются: после выполнения всех задач — один общий коммит (по договорённости с заказчиком).

---

### Task 1: Часовой пояс приложения и `Util::isSessionToday`

**Files:**
- Modify: `.env:5` — `APP_TIMEZONE=UTC` → `APP_TIMEZONE=Europe/Moscow`
- Modify: [app/Util.php](../../../app/Util.php) — новый статический метод
- Create: [tests/Feature/UtilSessionTest.php](../../../tests/Feature/UtilSessionTest.php)

**Interfaces:**
- Produces: `Util::isSessionToday(Request $request): bool` — `true`, если дата сессии (атрибут `date`) совпадает с сегодняшним днём по Europe/Moscow, или атрибут отсутствует. Используется в Tasks 4, 10.

- [ ] **Step 1: Написать падающий тест**

```php
<?php

namespace Tests\Feature;

use App\Util;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Tests\TestCase;

class UtilSessionTest extends TestCase
{
    public function test_is_session_today_returns_true_for_today(): void
    {
        $request = Request::create('/');
        $request->attributes->set('date', Carbon::now('Europe/Moscow')->format('Y-m-d'));
        $request->attributes->set('isDay', 1);

        $this->assertTrue(Util::isSessionToday($request));
    }

    public function test_is_session_today_returns_false_for_future_date(): void
    {
        $request = Request::create('/');
        $request->attributes->set('date', Carbon::now('Europe/Moscow')->addDay()->format('Y-m-d'));
        $request->attributes->set('isDay', 1);

        $this->assertFalse(Util::isSessionToday($request));
    }
}
```

- [ ] **Step 2: Запустить тест, убедиться что падает**

Run: `php artisan test --filter UtilSessionTest`
Expected: FAIL — `Call to undefined method App\Util::isSessionToday()`

- [ ] **Step 3: Реализовать метод** — в [app/Util.php](../../../app/Util.php) после `getSessionAsArray`:

```php
    /**
     * Сессия относится к сегодняшней смене (дата сессии == сегодня по Москве)?
     * Для будущих/прошлых смен «сейчас» не существует — код должен
     * использовать плановое время линий вместо текущего времени.
     */
    public static function isSessionToday(Request $request): bool
    {
        $date = self::getSessionAsArray($request)['date'] ?? null;
        if (!$date) {
            return true; // нет сессии — ведём себя как при текущей смене
        }

        return Carbon::parse($date)->isSameDay(Carbon::now('Europe/Moscow'));
    }
```

- [ ] **Step 4: Запустить тест, убедиться что проходит**

Run: `php artisan test --filter UtilSessionTest`
Expected: PASS, 2 tests

- [ ] **Step 5: Поменять часовой пояс** — в `.env` строка 5:

```
APP_TIMEZONE=Europe/Moscow
```

Run: `php artisan config:clear` (если включён кэш конфига). Приложение хранит наивные московские строки, поэтому данные в БД не меняются — меняется только парсинг, он становится согласованным с `Carbon::now('Europe/Moscow')` в `Util::getCurrentTime` и `SlotsController::down`.

(коммит — общий, в конце всех задач)

---

### Task 2: Единый показ доски и синхронизация «Редактировать график» (баги 1, 5)

**Files:**
- Modify: [resources/js/vueapp/store/workers.ts:60](../../../resources/js/vueapp/store/workers.ts)
- Modify: [resources/js/vueapp/store/workerSlots.ts:194-200](../../../resources/js/vueapp/store/workerSlots.ts)
- Modify: [resources/js/App.vue:68-82](../../../resources/js/App.vue)
- Modify: [resources/js/vueapp/components/boards/workers/board.vue:98-111](../../../resources/js/vueapp/components/boards/workers/board.vue)
- Modify: [resources/js/vueapp/components/modals/graph.vue:152-161](../../../resources/js/vueapp/components/modals/graph.vue)

**Interfaces:**
- Consumes: нет (независимая задача).
- Produces: доска показывает работников по слотам смены в обоих режимах; `workerSlotsStore.getCurrent()` теперь возвращает все слоты смены (потребители: `board.vue` `monitor()` и `dragend`).

**Суть:** сегодня «Планирование» показывает всех по слотам, а «Коррекция» — только пересекающихся с «сейчас» (`getTimeString()` = дата смены + реальное время). Для будущей смены фильтр «сейчас» не имеет смысла: люди сбрасываются в «Не задействованы» (выглядят «обесцвеченными» через класс `.done-line`/`.break` на колонках), а график-модалка показывает всех — отсюда расхождение.

- [ ] **Step 1: Починить `on_break`** — [workers.ts:60](../../../resources/js/vueapp/store/workers.ts): присваивается функция вместо булевого значения:

```ts
worker.on_break = calcBreak(worker).value;
```

- [ ] **Step 2: `getCurrent()` возвращает все слоты смены** — [workerSlots.ts:194-200](../../../resources/js/vueapp/store/workerSlots.ts):

```ts
    function getCurrent(): WorkerSlot[] {
        // В сторе лежат только слоты текущей смены (withSession на бэке),
        // поэтому для будущих смен «текущие» = все слоты смены
        return slots.value;
    }
```

- [ ] **Step 3: `processData` без фильтра «сейчас»** — [App.vue:68-82](../../../resources/js/App.vue):

```ts
const processData = async () => {
    return new Promise((resolve, reject) => {
        useWorkerSlotsStore().slots.forEach(slot => {
            let worker = useWorkersStore().getByID(slot.worker_id);
            worker!.current_line_id = slot.line_id;
            worker!.current_slot_id = slot.slot_id;
            slot.popover = ref(false);
        });
        resolve(true);
    });
};
```

- [ ] **Step 4: `monitor()` без фильтра «сейчас»** — [board.vue:98-111](../../../resources/js/vueapp/components/boards/workers/board.vue):

```ts
const monitor = async () => {
    workersStore.workers.forEach(worker => {
        let curSlot = workerSlotsStore.slots.find(i => i.worker_id == worker.worker_id);
        if (!curSlot) {
            worker.current_line_id = null;
            worker.current_slot_id = null;
        } else if (curSlot.slot_id != worker.current_slot_id) {
            worker.current_slot_id = curSlot.slot_id;
            worker.current_line_id = curSlot.line_id;
        }
        worker.on_break = workersStore.calcBreak(worker).value;
    });
};
```

- [ ] **Step 5: График-модалка перезагружает слоты при открытии** — [graph.vue:152-161](../../../resources/js/vueapp/components/modals/graph.vue):

```ts
watch(() => modal.visibility['graph'], async (visible) => {
    if (visible && !lines.lines.some(l => l.edit)) {
        await lines._load();
        await useWorkerSlotsStore()._load();
    }
    processCells();
});
```

- [ ] **Step 6: Сборка**

Run: `npm run build`
Expected: сборка без ошибок.

- [ ] **Step 7: Ручной чек-лист** (браузер):
1. Выбрать дату 2026-12-08, смену «День», сохранить (перезагрузка).
2. В «Планирование» поставить 2-3 человек на разные линии → карточки остаются на линиях 30+ секунд (раньше сбрасывались каждые 3 с).
3. Переключить «Коррекция» → те же люди на тех же линиях.
4. Открыть «Редактировать график» → люди и времена совпадают с доской.
5. Обновить страницу (F5) → расстановка на доске сохранилась (люди не ушли в «Не задействованы»).
6. Человек без слотов в колонке «Не задействованы» перетаскивается на линию в обоих режимах.

(коммит — общий, в конце всех задач)

---

### Task 3: Время слотов на будущую смену — фронтенд (баг 6)

**Files:**
- Modify: [resources/js/vueapp/functions.ts](../../../resources/js/vueapp/functions.ts) — новый экспорт
- Modify: [resources/js/vueapp/store/workerSlots.ts:39-53, 70-88](../../../resources/js/vueapp/store/workerSlots.ts)

**Interfaces:**
- Produces: `isSessionToday(): boolean` (frontend) — сравнивает `sessionStorage.date` с сегодняшним днём.
- Consumes: ничего нового; бэкенд-часть бага 6 — в Task 4.

**Суть:** в «Коррекции» `_create` ставил `started_at = getTimeString()` = «дата смены + текущее время» (14:12), получая слот вне окна линии (8:30–10:53). Для будущей смены начало слота должно быть началом окна линии.

- [ ] **Step 1: Добавить `isSessionToday`** — [functions.ts](../../../resources/js/vueapp/functions.ts) после `getTimeString`:

```ts
export function isSessionToday(): boolean {
    const date = sessionStorage.getItem('date');
    if (!date) {
        return true;
    }
    return dayjs.default(date, 'YYYY-MM-DD').isSame(dayjs.default(), 'day');
}
```

- [ ] **Step 2: `_create` — начало слота от окна линии для будущей смены** — [workerSlots.ts:44-48](../../../resources/js/vueapp/store/workerSlots.ts):

```ts
        let time = getTimeString();
        if (plan || !isSessionToday()) {
            time = line.work_time.started_at;
        }
```

(импортировать `isSessionToday` из `../functions` в начале файла).

- [ ] **Step 3: `_delete` — на будущей смене бэк удаляет слот (Task 4), фронт тоже удаляет его локально** — [workerSlots.ts:74-82](../../../resources/js/vueapp/store/workerSlots.ts):

```ts
        }, (response: AxiosResponse) => {
            if (del || !isSessionToday()) {
                const index = slots.value.findIndex((el) => el.slot_id == rec.current_slot_id);
                if (index >= 0) {
                    slots.value.splice(index, 1);
                }
            } else {
                let index = slots.value.findIndex(el => el.slot_id == rec.current_slot_id);
                slots.value[index].ended_at = getTimeString();
            }
```

- [ ] **Step 4: Сборка**

Run: `npm run build`
Expected: сборка без ошибок.

- [ ] **Step 5: Ручной чек-лист** (браузер):
1. Дата 2026-12-08, «День».
2. Режим «Коррекция», перетащить человека на линию → в «Редактировать график» у него `started_at` = начало окна линии (например 08:30), а не текущее время.
3. Убрать человека с линии → в график-модалке слота больше нет.

(коммит — общий, в конце всех задач)

---

### Task 4: SlotsController — будущая смена на бэке + защита от отсутствующих слотов (баг 6)

**Files:**
- Modify: [app/Http/Controllers/SlotsController.php](../../../app/Http/Controllers/SlotsController.php) — `change()`, `replace()`, `delete()`, `update()`
- Create: [tests/Feature/SlotsControllerTest.php](../../../tests/Feature/SlotsControllerTest.php)

**Interfaces:**
- Consumes: `Util::isSessionToday(Request)` из Task 1.
- Produces: на будущей смене `change`/`replace` переносят слот с сохранением плановых `started_at`/`ended_at`, `delete` с любым флагом удаляет слот; отсутствующие слоты возвращают 404 вместо 500.

- [ ] **Step 1: Написать падающий тест**

```php
<?php

namespace Tests\Feature;

use App\Http\Controllers\SlotsController;
use App\Models\Lines;
use App\Models\Slots;
use App\Models\Workers;
use Illuminate\Http\Request;
use Tests\TestCase;

class SlotsControllerTest extends TestCase
{
    private const DATE = '2026-12-08';

    private Workers $worker;
    private Workers $worker2;
    private Lines $lineA;
    private Lines $lineB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->worker = Workers::create(['title' => 'Тестов Сотрудник']);
        $this->worker2 = Workers::create(['title' => 'Тестов Сотрудник 2']);
        $this->lineA = Lines::create(['title' => 'Линия А', 'type_id' => 2]);
        $this->lineB = Lines::create(['title' => 'Линия Б', 'type_id' => 2]);
    }

    protected function tearDown(): void
    {
        Slots::whereIn('line_id', [$this->lineA->line_id, $this->lineB->line_id])->delete();
        Workers::whereIn('worker_id', [$this->worker->worker_id, $this->worker2->worker_id])->delete();
        Lines::whereIn('line_id', [$this->lineA->line_id, $this->lineB->line_id])->delete();
        parent::tearDown();
    }

    private function futureRequest(string $uri, string $method, array $data): Request
    {
        $request = Request::create($uri, $method, $data);
        $request->attributes->set('date', self::DATE);
        $request->attributes->set('isDay', true);
        return $request;
    }

    public function test_change_on_future_session_keeps_planned_times(): void
    {
        $slot = Slots::create([
            'worker_id' => $this->worker->worker_id,
            'line_id' => $this->lineA->line_id,
            'started_at' => self::DATE.' 08:30:00',
            'ended_at' => self::DATE.' 10:53:00',
            'date' => self::DATE,
            'isDay' => 1,
        ]);

        $response = (new SlotsController)->change($this->futureRequest(
            '/workers_slots/change', 'PUT',
            ['old_slot_id' => $slot->slot_id, 'new_line_id' => $this->lineB->line_id]
        ));

        $this->assertNull(Slots::find($slot->slot_id));
        $newSlot = Slots::where('worker_id', $this->worker->worker_id)->first();
        $this->assertSame(self::DATE.' 08:30:00', $newSlot->started_at);
        $this->assertSame(self::DATE.' 10:53:00', $newSlot->ended_at);
        $this->assertSame($this->lineB->line_id, $newSlot->line_id);
    }

    public function test_replace_on_future_session_keeps_planned_times(): void
    {
        $slot = Slots::create([
            'worker_id' => $this->worker->worker_id,
            'line_id' => $this->lineA->line_id,
            'started_at' => self::DATE.' 08:30:00',
            'ended_at' => self::DATE.' 10:53:00',
            'date' => self::DATE,
            'isDay' => 1,
        ]);

        (new SlotsController)->replace($this->futureRequest(
            '/workers_slots/replace', 'PUT',
            ['slot_id' => $slot->slot_id, 'new_worker_id' => $this->worker2->worker_id]
        ));

        $this->assertNull(Slots::find($slot->slot_id));
        $newSlot = Slots::where('worker_id', $this->worker2->worker_id)->first();
        $this->assertSame(self::DATE.' 08:30:00', $newSlot->started_at);
        $this->assertSame(self::DATE.' 10:53:00', $newSlot->ended_at);
    }

    public function test_delete_on_future_session_removes_slot_regardless_of_flag(): void
    {
        $slot = Slots::create([
            'worker_id' => $this->worker->worker_id,
            'line_id' => $this->lineA->line_id,
            'started_at' => self::DATE.' 08:30:00',
            'ended_at' => self::DATE.' 10:53:00',
            'date' => self::DATE,
            'isDay' => 1,
        ]);

        (new SlotsController)->delete($this->futureRequest(
            '/workers_slots/delete', 'DELETE',
            ['slot_id' => $slot->slot_id, 'delete' => false] // «досрочное окончание»
        ));

        $this->assertNull(Slots::find($slot->slot_id));
    }
}
```

- [ ] **Step 2: Запустить тест, убедиться что падает**

Run: `php artisan test --filter SlotsControllerTest`
Expected: FAIL — на будущей смене новый слот получает `started_at` = текущее время, а не 08:30.

- [ ] **Step 3: `change()` — ветка будущей смены** — [SlotsController.php:62-89](../../../app/Http/Controllers/SlotsController.php):

```php
    public function change(Request $request)
    {
        $oldSlot = Slots::find($request->post('old_slot_id'));

        if (!$oldSlot) {
            return Util::errorMsg('Такого слота не существует', 404);
        }

        if (!Util::isSessionToday($request)) {
            // Планирование будущей смены: переносим слот с сохранением планового времени
            $oldSlot->delete();
            $request->merge([
                'worker_id' => $oldSlot->worker_id,
                'line_id' => $request->post('new_line_id'),
                'started_at' => $oldSlot->started_at,
                'ended_at' => $oldSlot->ended_at,
            ]);
            return $this->create($request);
        }

        $cookie = Util::getSessionAsArray($request);
        $newEnd = Util::getCurrentTime($request);
        // ... далее без изменений до конца метода
```

(в существующем коде убрать прежнее объявление `$cookie` и `$newEnd` над веткой, оставить тело «текущей смены» как есть).

- [ ] **Step 4: `replace()` — ветка будущей смены** — [SlotsController.php:131-150](../../../app/Http/Controllers/SlotsController.php):

```php
    public function replace(Request $request)
    {
        $oldSlot = Slots::find($request->post('slot_id'));
        if (!$oldSlot) {
            return Util::errorMsg('Такого слота не существует', 404);
        }

        if (!Util::isSessionToday($request)) {
            // Планирование будущей смены: заменяем работника, плановое время сохраняется
            $oldSlot->delete();
            $request->merge([
                'worker_id' => $request->post('new_worker_id'),
                'line_id' => $oldSlot->line_id,
                'started_at' => $oldSlot->started_at,
                'ended_at' => $oldSlot->ended_at,
            ]);
            $request->request->remove('new_worker_id');
            $request->request->remove('slot_id');
            return $this->create($request);
        }

        $oldEnd = Carbon::parse($oldSlot->ended_at);
        // ... далее без изменений до конца метода
```

- [ ] **Step 5: `delete()` — будущая смена + 404** — [SlotsController.php:47-59](../../../app/Http/Controllers/SlotsController.php):

```php
    public function delete(Request $request)
    {
        $slot = Slots::find($request->post('slot_id'));
        if (!$slot) {
            return Util::errorMsg('Такого слота не существует', 404);
        }
        if ($request->post('delete') || !Util::isSessionToday($request)) {
            // не вышел на работу; при планировании будущей смены просто удаляем слот
            $slot->delete();
        } else {
            // Досрочное окончание
            $slot->update([
                'ended_at' => Util::getCurrentTime($request)
            ]);
        }
        return Util::successMsg();
    }
```

- [ ] **Step 6: `update()` — защита от null** — [SlotsController.php:36-45](../../../app/Http/Controllers/SlotsController.php): перед `Slots::find(...)->update(...)`:

```php
        $slot = Slots::find($request->post('slot_id'));
        if (!$slot) {
            return Util::errorMsg('Такого слота не существует', 404);
        }
        $result = $slot->update($request->only((new Slots())->getFillable()));
```

- [ ] **Step 7: Запустить тесты, убедиться что проходят**

Run: `php artisan test --filter SlotsControllerTest`
Expected: PASS, 3 tests

(коммит — общий, в конце всех задач)

---

### Task 5: Линии без окна работы (баг 3)

**Files:**
- Modify: [app/Util.php:192-217](../../../app/Util.php) — `createDate()`: ветка `default`
- Modify: [resources/js/vueapp/store/lines.ts:192-203](../../../resources/js/vueapp/store/lines.ts) — fallback в `serialize()`
- Create: [tests/Feature/LinesWindowTest.php](../../../tests/Feature/LinesWindowTest.php)

**Interfaces:**
- Consumes: нет.
- Produces: `Util::createDate()` всегда заполняет `started_at`/`ended_at` (для типов без своего расписания — окно упаковки 08:00–20:00 день / 20:00–08:00 ночь); фронтенд переживает `null`-времена от старых строк `lines_extra`.

**Суть:** у линий с `type_id` вне 1/2/3 (и у старых строк `lines_extra`) `started_at`/`ended_at` = NULL → фронт получает `Invalid Date` → `_create` шлёт строку «Invalid Date» → 500, поставить людей нельзя.

- [ ] **Step 1: Написать падающий тест**

```php
<?php

namespace Tests\Feature;

use App\Models\Lines;
use App\Util;
use Illuminate\Http\Request;
use Tests\TestCase;

class LinesWindowTest extends TestCase
{
    private Lines $line;

    protected function setUp(): void
    {
        parent::setUp();
        $this->line = Lines::create(['title' => 'Линия без типа', 'type_id' => 4]);
    }

    protected function tearDown(): void
    {
        Lines::where('line_id', $this->line->line_id)->delete();
        parent::tearDown();
    }

    public function test_create_date_fills_default_window_for_unknown_type(): void
    {
        $request = Request::create('/');
        $request->attributes->set('date', '2026-12-08');
        $request->attributes->set('isDay', true);

        $result = Util::createDate([], $request, $this->line);

        $this->assertSame('2026-12-08 08:00:00', $result['started_at']);
        $this->assertSame('2026-12-08 20:00:00', $result['ended_at']);
    }
}
```

- [ ] **Step 2: Запустить тест, убедиться что падает**

Run: `php artisan test --filter LinesWindowTest`
Expected: FAIL — `started_at` отсутствует в результате.

- [ ] **Step 3: Ветка `default` в `createDate()`** — [app/Util.php:202-208](../../../app/Util.php) (заменить блок `case 2: case 3:`):

```php
            case 2:
            case 3: // сборка ящиков: работает по графику упаковки
            default: // тип без своего расписания — тоже окно упаковки
                $data['started_at'] ??= $date->setTime(8, 0, 0)->addHours($isDay ? 0 : 12)->format('Y-m-d H:i:s');
                $data['ended_at'] ??= $date->setTime(20, 0, 0)->addHours($isDay ? 0 : 12)->format('Y-m-d H:i:s');
                break;
```

(`??=` сохраняет значения, пришедшие из `lines_defaults`; `createDate` вызывается и из `LinesExtra::getOrInsert` с пустым `$default` — теперь окно заполнится всегда.)

- [ ] **Step 4: Запустить тест, убедиться что проходит**

Run: `php artisan test --filter LinesWindowTest`
Expected: PASS

- [ ] **Step 5: Fallback на фронте** — [lines.ts:192-203](../../../resources/js/vueapp/store/lines.ts) (существующие строки `lines_extra` с NULL до фикса данных):

```ts
        const isNight = sessionStorage.getItem('isDay') == '0';
        line.work_time = ref({
            // Временный фикс, TODO!!! — если окно не заполнено, берём окно упаковки
            started_at: (line.started_at
                ? dayjs.default(line.started_at)
                : dayjs.default(line.date).set('hour', isNight ? 20 : 8).set('minute', 0).set('second', 0))
                .set('date', line.date.get('date'))
                .set('month', line.date.get('month'))
                .set('year', line.date.get('year')),
            ended_at: (line.ended_at
                ? dayjs.default(line.ended_at)
                : dayjs.default(line.date).set('hour', isNight ? 8 : 20).set('minute', 0).set('second', 0).add(1, 'day'))
                .set('date', line.date.get('date'))
                .set('month', line.date.get('month'))
                .set('year', line.date.get('year'))
                .add(isNight ? 1 : 0, 'day')
        });
```

- [ ] **Step 6: Фикс данных за 2026-12-08** (существующие NULL-строки; выполнить на проде/тестовой БД):

```sql
UPDATE lines_extra
SET started_at = COALESCE(started_at,
        CASE WHEN isDay = 1 THEN CONCAT(date, ' 08:00:00')
             ELSE CONCAT(date, ' 20:00:00') END),
    ended_at = COALESCE(ended_at,
        CASE WHEN isDay = 1 THEN CONCAT(date, ' 20:00:00')
             ELSE CONCAT(DATE_ADD(date, INTERVAL 1 DAY), ' 08:00:00') END)
WHERE date = '2026-12-08' AND (started_at IS NULL OR ended_at IS NULL);
```

Проверить, что Флоупак 7 / ОГН / сборка ящиков имеют непустое окно: `SELECT line_id, started_at, ended_at FROM lines_extra WHERE date = '2026-12-08';`

- [ ] **Step 7: Сборка**

Run: `npm run build`
Expected: сборка без ошибок.

- [ ] **Step 8: Ручной чек-лист** (браузер):
1. Дата 2026-12-08, «День»; открыть «Реестры» → «Компания» — все линии видимы.
2. Перетащить человека на Флоупак 7, ОГН, сборку ящиков → карточка остаётся, в «Редактировать график» слот с временем окна линии.

(коммит — общий, в конце всех задач)

---

### Task 6: Удаление с линии без причины (баг 2)

**Files:**
- Modify: [resources/js/vueapp/components/boards/workers/card.vue:80-98](../../../resources/js/vueapp/components/boards/workers/card.vue)

**Interfaces:**
- Consumes: `slotsStore._delete(rec, false)` (Task 3 уже обновил локальное поведение).
- Produces: клик по основной иконке = досрочное окончание без диалога; «не вышел» — отдельная иконка с подтверждением.

**Суть:** раньше удаление жило только внутри Popconfirm с двумя «причинами», а `@cancel` срабатывал и на клик мимо/ESC (случайное жёсткое удаление).

- [ ] **Step 1: Заменить блок инструментов** — [card.vue:80-89](../../../resources/js/vueapp/components/boards/workers/card.vue). Импорт: `import { StopOutlined, UserSwitchOutlined, UserDeleteOutlined } from '@ant-design/icons-vue';` (добавить `StopOutlined`).

```html
            <div class="tools" v-show="props.cardData.current_line_id">
                <Tooltip title="Убрать со смены">
                    <UserDeleteOutlined class="worker-icon red" @click="deleteWorker(false)" />
                </Tooltip>
                <Tooltip title="Не вышел на смену (удалить слот)">
                    <Popconfirm
                        title="Работник не вышел на смену?"
                        ok-text="Да"
                        cancel-text="Отмена"
                        @confirm="deleteWorker(true)">
                        <StopOutlined class="worker-icon red" />
                    </Popconfirm>
                </Tooltip>
                <Popover v-model:open="props.cardData.popover" trigger="click" placement="right">
                    <!-- содержимое попапа «Заменить» без изменений -->
                </Popover>
            </div>
```

- [ ] **Step 2: Сборка**

Run: `npm run build`
Expected: сборка без ошибок.

- [ ] **Step 3: Ручной чек-лист** (браузер, текущая смена):
1. Клик по красной иконке «Убрать со смены» → человек убран сразу, без диалога; в график-модалке `ended_at` ≈ текущее время.
2. Клик по «Не вышел» → Popconfirm; «Отмена» (и клик мимо) ничего не удаляет; «Да» удаляет слот.
3. В режиме «Планирование» блок с иконкой «Удалить» работает как раньше (без подтверждения).

(коммит — общий, в конце всех задач)

---

### Task 7: «Скрыть пустые линии» прячет линии с персоналом (баг 4)

**Files:**
- Modify: [resources/js/vueapp/components/boards/workers/board.vue:243](../../../resources/js/vueapp/components/boards/workers/board.vue)

**Interfaces:**
- Consumes: `hasWorkers(line)` — уже объявлена в board.vue:52-54.

**Суть:** `v-show` смотрит на `line.has_plans` (планы продукции), а не на наличие персонала.

- [ ] **Step 1: Заменить условие**

```html
     v-show="!hideEmpty || (hideEmpty && hasWorkers(line))"
```

(вместо `v-show="!hideEmpty || (hideEmpty && line.has_plans)"`)

- [ ] **Step 2: Сборка**

Run: `npm run build`
Expected: сборка без ошибок.

- [ ] **Step 3: Ручной чек-лист** (браузер):
1. Дата 2026-12-08; поставить людей на 2 линии, остальные оставить пустыми.
2. «Скрыть пустые линии» → остаются только 2 линии с людьми; «Показать пустые линии» → все вернулись.

(коммит — общий, в конце всех задач)

---

### Task 8: «Распечатать график» — пустой файл (баг 7)

**Files:**
- Modify: [app/Http/Controllers/SlotsController.php:162-293](../../../app/Http/Controllers/SlotsController.php) — `print()`
- Create: [tests/Feature/PrintGraphTest.php](../../../tests/Feature/PrintGraphTest.php)

**Interfaces:**
- Consumes: нет.
- Produces: `print()` возвращает `response()->download(...)` (вместо `$file->downloadAs($name)` с `exit` — так метод становится тестируемым, браузеру поведение безразлично).

**Суть:** `Slots::withSession($request)->get('line_id')` возвращает коллекцию **моделей**, `whereIn` подставляет их как JSON-строки → 0 линий → xlsx из одного заголовка.

- [ ] **Step 1: Написать падающий тест**

```php
<?php

namespace Tests\Feature;

use App\Http\Controllers\SlotsController;
use App\Models\Companies;
use App\Models\Lines;
use App\Models\Slots;
use App\Models\Workers;
use Illuminate\Http\Request;
use Tests\TestCase;

class PrintGraphTest extends TestCase
{
    private const DATE = '2026-12-08';

    private Workers $worker;
    private Lines $line;
    private Companies $company;
    private string $filePath = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Companies::create(['title' => 'ТестКомпания', 'stay_cost' => 100]);
        $this->worker = Workers::create(['title' => 'Тестов Сотрудник', 'company_id' => $this->company->company_id]);
        $this->line = Lines::create(['title' => 'Линия А', 'type_id' => 2]);
        Slots::create([
            'worker_id' => $this->worker->worker_id,
            'line_id' => $this->line->line_id,
            'started_at' => self::DATE.' 08:30:00',
            'ended_at' => self::DATE.' 10:53:00',
            'date' => self::DATE,
            'isDay' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        Slots::where('line_id', $this->line->line_id)->delete();
        Workers::where('worker_id', $this->worker->worker_id)->delete();
        Companies::where('company_id', $this->company->company_id)->delete();
        Lines::where('line_id', $this->line->line_id)->delete();
        if ($this->filePath && file_exists($this->filePath)) {
            unlink($this->filePath);
        }
        parent::tearDown();
    }

    public function test_print_graph_contains_worker_row(): void
    {
        $request = Request::create('/workers_slots/print', 'GET');
        $request->attributes->set('date', self::DATE);
        $request->attributes->set('isDay', true);

        $response = (new SlotsController)->print($request);
        $content = $response->getFile()->getContent();
        $this->filePath = $response->getFile()->getPathname();

        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $content);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $strings = $zip->getFromName('xl/sharedStrings.xml');
        $zip->close();
        unlink($path);

        $this->assertStringContainsString('Линия А', $strings);
        $this->assertStringContainsString('Тестов', $strings);
    }
}
```

- [ ] **Step 2: Запустить тест, убедиться что падает**

Run: `php artisan test --filter PrintGraphTest`
Expected: FAIL — в sharedStrings нет «Линия А» (линий 0).

- [ ] **Step 3: `pluck` вместо `get`** — [SlotsController.php:173-174](../../../app/Http/Controllers/SlotsController.php):

```php
            ->whereIn(
                'line_id',
                Slots::withSession($request)->pluck('line_id')
            )->get();
```

- [ ] **Step 4: Защита заголовков линий** — [SlotsController.php:196-208](../../../app/Http/Controllers/SlotsController.php) (заменить тело `$lines->each(...)` для шапки):

```php
        $lines->each(function ($line) use (&$columns, $border, $center1, $center2) {
            $extra = $line->linesExtra->first();
            $start = $extra?->started_at ? Carbon::parse($extra->started_at)->format('H:i:s') : '';
            $end = $extra?->ended_at ? Carbon::parse($extra->ended_at)->format('H:i:s') : '';
            array_push($columns[0], "<style height=\"30\"><wraptext>$center1 $line->title $center2</wraptext></style>", "<style></style>");
            array_push($columns[1], "$center1 начало $center2", "$center1 конец $center2");
            array_push($columns[2], "<style $border>$start</style>", "<style $border>$end</style>");
        });
```

(исправляет и опечатку `</style` → `</style>` из оригинала)

- [ ] **Step 5: Защита обеда и компании** — [SlotsController.php:211-221](../../../app/Http/Controllers/SlotsController.php):

```php
        Workers::all()->each(function ($worker) use ($lines, &$columns, $request, $border) {
            $lunch = WorkersBreaks::withSession($request)
                ->where('worker_id', $worker->worker_id)
                ->first();
            $company = Companies::find($worker->company_id);
            $workerRows = [
                [
                    $company?->title ?? '',
                    explode(" ", $worker->title)[0],
                    $lunch?->started_at ? Carbon::parse($lunch->started_at)->format('H:i:s') : '',
                    $lunch?->ended_at ? Carbon::parse($lunch->ended_at)->format('H:i:s') : ''
                ]
            ];
```

- [ ] **Step 6: Отдача файла вместо `downloadAs`** — [SlotsController.php:289-292](../../../app/Http/Controllers/SlotsController.php):

```php
        $date = Carbon::parse($request->attributes->get('date'))->format('Y_m_d');
        $isDay = $request->attributes->get('isDay') ? 'День' : 'Ночь';
        $name = "График_$date-$isDay.xlsx";
        $file->saveAs(storage_path('app/'.$name));
        return response()->download(storage_path('app/'.$name))->deleteFileAfterSend(true);
```

- [ ] **Step 7: Запустить тест, убедиться что проходит**

Run: `php artisan test --filter PrintGraphTest`
Expected: PASS

- [ ] **Step 8: Ручной чек-лист** (браузер):
1. Дата 2026-12-08, люди на линиях → «Распечатать график» → скачивается «График_2026_12_08-День.xlsx» со списком рабочих, обедами и колонками линий.

(коммит — общий, в конце всех задач)

---

### Task 9: Наряд — только отмеченные работники и корректный КТУ (баг 8)

**Files:**
- Modify: [app/Http/Controllers/TableController.php:815-935](../../../app/Http/Controllers/TableController.php) — `getFile()`
- Create: [tests/Feature/NaryadTest.php](../../../tests/Feature/NaryadTest.php)

**Interfaces:**
- Consumes: payload `POST /api/get_xlsx` = массив `{worker_id, ktu}` отмеченных работников (фронт без изменений).
- Produces: в наряде только работники из payload; КТУ берётся по `worker_id` из мапы (без сбоев на отсутствующих); `totalPeople` без +1; формулы «ИТОГО ПО ЗАДАНИЮ» ссылаются на ячейки строк ИТОГО.

**Суть:** `array_search(...)` возвращает `false` для неотмеченных → `$data[false]` = `$data[0]` → чужой КТУ (или 500 при пустом списке).

- [ ] **Step 1: Написать падающий тест**

```php
<?php

namespace Tests\Feature;

use App\Http\Controllers\TableController;
use App\Models\Companies;
use App\Models\Lines;
use App\Models\Slots;
use App\Models\Workers;
use Illuminate\Http\Request;
use Tests\TestCase;

class NaryadTest extends TestCase
{
    private const DATE = '2026-12-08';

    private Workers $checked;
    private Workers $unchecked;
    private Lines $line;
    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Companies::create(['title' => 'ТестКомпания', 'stay_cost' => 100]);
        $this->checked = Workers::create(['title' => 'Отмеченный Работник', 'company_id' => $this->company->company_id]);
        $this->unchecked = Workers::create(['title' => 'Неотмеченный Работник', 'company_id' => $this->company->company_id]);
        $this->line = Lines::create(['title' => 'Линия А', 'type_id' => 2]);
        foreach ([$this->checked, $this->unchecked] as $worker) {
            Slots::create([
                'worker_id' => $worker->worker_id,
                'line_id' => $this->line->line_id,
                'started_at' => self::DATE.' 08:30:00',
                'ended_at' => self::DATE.' 10:53:00',
                'date' => self::DATE,
                'isDay' => 1,
            ]);
        }
    }

    protected function tearDown(): void
    {
        Slots::where('line_id', $this->line->line_id)->delete();
        Workers::whereIn('worker_id', [$this->checked->worker_id, $this->unchecked->worker_id])->delete();
        Companies::where('company_id', $this->company->company_id)->delete();
        Lines::where('line_id', $this->line->line_id)->delete();
        parent::tearDown();
    }

    public function test_naryad_contains_only_checked_workers(): void
    {
        $request = Request::create('/get_xlsx', 'POST', [
            ['worker_id' => $this->checked->worker_id, 'ktu' => 2],
        ]);
        $request->attributes->set('date', self::DATE);
        $request->attributes->set('isDay', true);

        $name = (new TableController)->getFile($request);
        $content = file_get_contents($name);
        unlink($name);

        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $content);
        $zip = new \ZipArchive();
        $zip->open($path);
        $strings = $zip->getFromName('xl/sharedStrings.xml');
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($path);

        $this->assertStringContainsString('Отмеченный Работник', $strings);
        $this->assertStringNotContainsString('Неотмеченный Работник', $strings);
        $this->assertStringContainsString('2', $sheet); // КТУ отмеченного попал в файл
    }
}
```

- [ ] **Step 2: Запустить тест, убедиться что падает**

Run: `php artisan test --filter NaryadTest`
Expected: FAIL — «Неотмеченный Работник» присутствует в файле.

- [ ] **Step 3: Мапа КТУ и фильтр работников** — [TableController.php:877-895](../../../app/Http/Controllers/TableController.php). Перед циклом по линиям:

```php
        // Только отмеченные в окне отчёта работники попадают в наряд
        $ktuMap = [];
        foreach ($data as $item) {
            $ktuMap[$item['worker_id']] = $item['ktu'] ?? 1;
        }
```

Внутри `foreach ($grouped as $worker_id => $workerSlots)` — после `$worker = Workers::find($worker_id); if (!$worker) { continue; }` добавить:

```php
                    if (!isset($ktuMap[$worker_id])) {
                        continue;
                    }
```

и заменить строку `$ktu = $data[array_search($worker_id, array_column($data, 'worker_id'))]['ktu'];` на:

```php
                    $ktu = $ktuMap[$worker_id];
```

- [ ] **Step 4: `totalPeople` без +1** — [TableController.php:929-931](../../../app/Http/Controllers/TableController.php):

```php
                if (isset($times[$line['line_id']])) {
                    $times[$line['line_id']]['totalPeople'] = $count1 - $count;
                }
```

- [ ] **Step 5: Формулы «ИТОГО ПО ЗАДАНИЮ»** — [TableController.php:932-935](../../../app/Http/Controllers/TableController.php):

```php
                foreach (['B', 'C', 'D', 'E', 'F', 'G'] as $k => $i) {
                    $sum[$k + 1][] = $i.count($columns);
                    // "ИТОГО ПО ЗАДАНИЮ" дублирует суммы строк ИТОГО по линиям;
                    // если бизнесу нужна другая семантика — уточнить отдельно
                    $sumByLines[$k + 1][] = $i.count($columns);
                }
```

(убирает баг приоритета операторов `$i.$count - 1` → раньше в формулу попадали числа вида `"B5" - 1` = -1)

- [ ] **Step 6: Запустить тест, убедиться что проходит**

Run: `php artisan test --filter NaryadTest`
Expected: PASS

- [ ] **Step 7: Ручной чек-лист** (браузер):
1. Дата 2026-12-08, люди на линиях → «Отчёт» → снять галочку с части людей, проставить КТУ → «Сформировать отчёт».
2. В «Отчёт_08.12.2026_день.xlsx» только отмеченные, КТУ у каждого свой; «ИТОГО ПО ЗАДАНИЮ» без отрицательных значений.

(коммит — общий, в конце всех задач)

---

### Task 10: Отчёт по простоям — время, люди, формулы, итоги (баг 9)

**Files:**
- Modify: [app/Http/Controllers/LinesController.php:192-218](../../../app/Http/Controllers/LinesController.php) — `down()`
- Modify: [app/Http/Controllers/LogsController.php](../../../app/Http/Controllers/LogsController.php) — `create()`, `update()`, `print()`
- Create: [tests/Feature/DowntimeTest.php](../../../tests/Feature/DowntimeTest.php)

**Interfaces:**
- Consumes: `Util::isSessionToday(Request)` из Task 1; окна линий из `lines_extra` (Task 5 гарантирует их заполнение).
- Produces: на будущей смене время простоя = окно линии (`started_at`/`ended_at` из `lines_extra`); `people_count`/`workers` считаются по пересечению простоя со слотами и пересчитываются при завершении; формулы отчёта — корректные (английский синтаксис, ссылки на данные); в «ИТОГО ПО ЛИНИЯМ» добавлено количество людей.

- [ ] **Step 1: Написать падающие тесты**

```php
<?php

namespace Tests\Feature;

use App\Http\Controllers\LinesController;
use App\Http\Controllers\LogsController;
use App\Models\Lines;
use App\Models\LinesExtra;
use App\Models\Logs;
use App\Models\Slots;
use App\Models\Workers;
use Illuminate\Http\Request;
use Tests\TestCase;

class DowntimeTest extends TestCase
{
    private const DATE = '2026-12-08';

    private Workers $worker;
    private Lines $line;
    private string $filePath = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->worker = Workers::create(['title' => 'Тестов Сотрудник']);
        $this->line = Lines::create(['title' => 'Линия А', 'type_id' => 2]);
        LinesExtra::create([
            'line_id' => $this->line->line_id,
            'date' => self::DATE,
            'isDay' => 1,
            'started_at' => self::DATE.' 08:30:00',
            'ended_at' => self::DATE.' 10:53:00',
        ]);
    }

    protected function tearDown(): void
    {
        Logs::where('line_id', $this->line->line_id)->delete();
        Slots::where('line_id', $this->line->line_id)->delete();
        LinesExtra::where('line_id', $this->line->line_id)->delete();
        Workers::where('worker_id', $this->worker->worker_id)->delete();
        Lines::where('line_id', $this->line->line_id)->delete();
        if ($this->filePath && file_exists($this->filePath)) {
            unlink($this->filePath);
        }
        parent::tearDown();
    }

    private function futureRequest(string $uri, array $data = []): Request
    {
        $request = Request::create($uri, 'PUT', $data);
        $request->attributes->set('date', self::DATE);
        $request->attributes->set('isDay', true);
        return $request;
    }

    public function test_create_counts_overlapping_slots(): void
    {
        Slots::create([
            'worker_id' => $this->worker->worker_id,
            'line_id' => $this->line->line_id,
            'started_at' => self::DATE.' 08:00:00',
            'ended_at' => self::DATE.' 11:00:00',
            'date' => self::DATE,
            'isDay' => 1,
        ]);

        // Простой 10:00-12:00 пересекается со слотом 08:00-11:00
        $log = LogsController::create([
            'line_id' => $this->line->line_id,
            'action' => 'Остановка работы линии по причине: Тест',
            'date' => self::DATE,
            'isDay' => 1,
            'started_at' => self::DATE.' 10:00:00',
            'ended_at' => self::DATE.' 12:00:00',
        ]);

        $this->assertSame(1, (int) $log['people_count']);
        $this->assertSame((string) $this->worker->worker_id, $log['workers']);
    }

    public function test_update_recomputes_people_count(): void
    {
        Logs::create([
            'line_id' => $this->line->line_id,
            'action' => 'Остановка работы линии по причине: Тест',
            'date' => self::DATE,
            'isDay' => 1,
            'started_at' => self::DATE.' 10:00:00',
            'ended_at' => null,
        ]);

        Slots::create([
            'worker_id' => $this->worker->worker_id,
            'line_id' => $this->line->line_id,
            'started_at' => self::DATE.' 08:00:00',
            'ended_at' => self::DATE.' 11:00:00',
            'date' => self::DATE,
            'isDay' => 1,
        ]);

        LogsController::update([
            'line_id' => $this->line->line_id,
            'date' => self::DATE,
            'isDay' => 1,
            'ended_at' => self::DATE.' 11:30:00',
        ]);

        $log = Logs::where('line_id', $this->line->line_id)->first();
        $this->assertSame(1, (int) $log->people_count);
        $this->assertSame((string) $this->worker->worker_id, $log->workers);
    }

    public function test_down_on_future_session_stamps_line_window(): void
    {
        (new LinesController)->down($this->futureRequest(
            '/lines/down',
            ['line_id' => $this->line->line_id, 'reason' => 'Тест']
        ));

        $log = Logs::where('line_id', $this->line->line_id)->first();
        $this->assertSame(self::DATE.' 08:30:00', $log->started_at);

        (new LinesController)->down($this->futureRequest(
            '/lines/down',
            ['line_id' => $this->line->line_id, 'reason' => 'Тест']
        ));

        $log->refresh();
        $this->assertSame(self::DATE.' 10:53:00', $log->ended_at);
    }

    public function test_print_uses_english_formula_syntax(): void
    {
        Logs::create([
            'line_id' => $this->line->line_id,
            'action' => 'Остановка работы линии по причине: Тест',
            'date' => self::DATE,
            'isDay' => 1,
            'started_at' => self::DATE.' 09:00:00',
            'ended_at' => self::DATE.' 10:30:00',
            'people_count' => 1,
            'workers' => (string) $this->worker->worker_id,
        ]);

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

        $this->assertStringContainsString('(C2-B2)*24*D2', $sheet);
        $this->assertStringNotContainsString('МИНУТЫ', $sheet);
        $this->assertStringNotContainsString('B1*E', $sheet);
    }
}
```

- [ ] **Step 2: Запустить тесты, убедиться что падают**

Run: `php artisan test --filter DowntimeTest`
Expected: FAIL (минимум: `people_count` не пересчитывается, формула содержит `МИНУТЫ`).

- [ ] **Step 3: `LinesController::down()` — время из окна линии для будущей смены** — [LinesController.php:192-218](../../../app/Http/Controllers/LinesController.php):

```php
    public static function down(Request $request)
    {
        $line = LinesExtra::where('line_id', $request->post('line_id'))
            ->withSession($request)
            ->first();
        if (!$line) {
            return Util::errorMsg('Нет строки линии на эту смену', 404);
        }
        $downFrom = $line->down_from;
        $downTime = Util::isSessionToday($request)
            ? Util::getCurrentTime($request)
            : Carbon::parse(($downFrom != null ? $line->ended_at : $line->started_at)
                ?? now('Europe/Moscow')->format('Y-m-d H:i:s'));

        if ($downFrom != null) {
            // ... далее без изменений (diff, down_time, SlotsController::down)
```

- [ ] **Step 4: `LogsController::create()` — пересечение + общий помощник** — [LogsController.php:18-36](../../../app/Http/Controllers/LogsController.php):

```php
    /**
     * Работники на линии, пересекающиеся с простоем (по смене)
     */
    private static function lineWorkers(array $data): array
    {
        $workers = Slots::withSession($data)
            ->where('line_id', $data['line_id'])
            ->where('started_at', '<=', $data['ended_at'] ?? $data['started_at'])
            ->where('ended_at', '>=', $data['started_at'])
            ->get()
            ->map(fn ($i) => $i->worker_id)
            ->toArray();

        return [
            'people_count' => count($workers),
            'workers' => implode(',', $workers),
        ];
    }

    public static function create(array $data)
    {
        $log = Logs::create($data + self::lineWorkers($data) + [
            'started_at' => $data['started_at'],
            'ended_at' => $data['ended_at'] ?? null
        ]);
        return $log->toArray();
    }
```

- [ ] **Step 5: `LogsController::update()` — пересчёт людей** — [LogsController.php:38-45](../../../app/Http/Controllers/LogsController.php):

```php
    public static function update(array $data)
    {
        $log = Logs::withSession($data)->where('line_id', $data['line_id'])->where('ended_at', null)->first();
        if ($log) {
            $log->update($data + self::lineWorkers($data));
        }
        return 'Простой завершён';
    }
```

- [ ] **Step 6: `LogsController::print()` — формулы и итоги** — [LogsController.php:79-153](../../../app/Http/Controllers/LogsController.php):

  1. Строка наряда (строки 82-90): формулу часов заменить на `"<f>=(C$count-B$count)*24*D$count</f>"`, стоимость — серверный расчёт. В начале `each`-цикла добавить `$rowCost = 0;`, после подсчёта `$durationByLine` для каждого работника — `$rowCost += ($company->stay_cost ?? 1) * $durationByLine;`, а в строке `$columns[]` седьмой элемент (Стоимость) — `number_format($rowCost, 2, '.', '')` вместо `"<f>=B1*E$count</f>"`.
  2. Длительности: `Carbon::parse($el->started_at)->diffInHours(Carbon::parse($el->ended_at))` и `abs(...->diffInHours(...))` в трёх ветках пересечения заменить на `...->diffInMinutes(...) / 60` (без усечения часов — убирает расхождение «на 1 час»).
  3. Итоги по линиям (строки 146-153) — добавить людей:

```php
        array_push($columns, [], ["ИТОГО ПО ЛИНИЯМ", "ЧАС", "СТОИМОСТЬ", "ЧЕЛОВЕК"]);
        foreach ($lines as $line) {
            $columns[] = [
                $line['title'],
                "<f>=".implode("+", $line['hours'])."</f>",
                "<f>=".implode("+", $line['cost'])."</f>",
                $line['people'] ?? 0,
            ];
        }
```

и в цикле по логам накапливать: `$lines[$el->line_id]['people'] = ($lines[$el->line_id]['people'] ?? 0) + (int) $el->people_count;`

  4. Отдача файла (строки 173-176) — как в Task 8:

```php
        $session = Util::getSessionAsArray($request);
        $xlsx = SimpleXLSXGen::fromArray($columns);
        $name = "Простои_$session[date]_" . ($session['isDay'] ? 'День' : 'Ночь') . ".xlsx";
        $xlsx->saveAs(storage_path('app/'.$name));
        return response()->download(storage_path('app/'.$name))->deleteFileAfterSend(true);
```

- [ ] **Step 7: Запустить тесты, убедиться что проходят**

Run: `php artisan test --filter DowntimeTest`
Expected: PASS, 4 tests

- [ ] **Step 8: Ручной чек-лист** (браузер):
1. Дата 2026-12-08 → «Журнал» → «Сформировать отчёт» (или `/api/logs/load`): времена простоя = окна линий; формулы часов и стоимости считаются без #ИМЯ!/#ЗНАЧ!; люди на линии > 0; «ИТОГО ПО ЛИНИЯМ» содержит колонку «ЧЕЛОВЕК».
2. Текущая смена (сегодня): остановить линию → время простоя = фактическое время остановки.

(коммит — общий, в конце всех задач)

---

## Финальный шаг: общий коммит

После выполнения всех задач (все тесты `php artisan test` зелёные, сборка `npm run build` чистая, ручные чек-листы пройдены):

```bash
git add .env app/Util.php app/Http/Controllers/SlotsController.php app/Http/Controllers/TableController.php \
    app/Http/Controllers/LinesController.php app/Http/Controllers/LogsController.php resources/js tests/Feature
git commit -m "fix personnel shift planning bugs (board display, future-session times, xlsx reports)"
```

Коммит делает человек после приёмки; субагентам внутри задач коммитить запрещено.

## Риски и заметки для исполнителя

- `Util::getCurrentTime()` не трогаем: он остаётся корректным для «сегодняшней» смены, все ветки будущих смен добавляются рядом с ним через `Util::isSessionToday`.
- `getTimeString()` на фронте не трогаем (используется для обеда/подсветки «done-line»): баги чинятся точками его вызова, а не самим хелпером.
- Смена `APP_TIMEZONE` меняет парсинг всех дат в приложении (было UTC, станет Moscow). Данные хранятся наивными строками московского времени — изменение делает их чтение согласованным; если где-то в другом модуле сознательно закладывался UTC-сдвиг, проверять там (в персонале такого не найдено).
- `2026_08_31_000001_set_crate_lines_type3` должна быть применена на проде (иначе «сборка ящиков» считается упаковкой) — проверить `php artisan migrate:status` при деплое.
- Строка «ИТОГО ПО ЗАДАНИЮ» в наряде после Task 9 дублирует «ИТОГО ПО РАСПИСАННЫМ ЛЮДЯМ» (обе = суммы строк ИТОГО по линиям) — если бизнесу нужна иная семантика, уточнить отдельно.
- Фронтенд-задачи (2, 3, 5, 6, 7) независимы от бэкенд-задач и могут выполняться параллельно с ними; бэкенд-порядок: 1 → 4 → 10 обязателен, 8 и 9 независимы.
