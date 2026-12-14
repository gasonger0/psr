<?php

namespace App\Http\Controllers;

use App\Models\Lines;
use App\Models\LinesDefault;
use App\Models\LinesExtra;
use App\Models\ProductsPlan;
use App\Util;
use Carbon\Carbon;
use Illuminate\Http\Request;

class LinesController extends Controller
{
    public const LINE_NOT_FOUND = 'Такой линии не существует.';

    public const LINE_ALREADY_EXISTS = 'Такая линия уже существует';

    /* CRUD */
    public function get(Request $request)
    {
        $result = [];
        $session = Util::getSessionAsArray($request);

        // Оптимизация: загружаем все линии с нужными отношениями одним запросом
        Lines::with([
            'plans' => function ($query) use ($session) {
                $query->where('date', $session['date'])
                    ->where('isDay', $session['isDay']);
            },
            'linesExtra',
            'linesDefault',
        ])->chunk(200, function ($lines) use (&$result, $request) {
            foreach ($lines as $line) {
                $extra = LinesExtra::withSession($request)->getOrInsert($line, $request);

                $has_plans = $line->plans->isNotEmpty();

                $result[] = array_merge(
                    $line->makeHidden('plans', 'linesExtra')->toArray(), // Скрываем plans из результата
                    $extra->toArray(),
                    // Шаблон смены (правила линий): единый источник для реестра «Производства» и борда
                    ['defaults' => $line->linesDefault ? $line->linesDefault->toArray() : null],
                    ['has_plans' => $has_plans]
                );
            }
        });

        return Util::successMsg($result);
    }

    public function create(Request $request)
    {
        $exists = Util::checkDublicate(new Lines, ['title'], $request->post());
        if ($exists) {
            return Util::errorMsg(self::LINE_ALREADY_EXISTS);
        }
        // Создаём базу
        $id = Lines::insertGetId($request->only((new Lines)->getFillable()));

        if (! $id) {
            return Util::errorMsg($id, 400);
        }
        // Заполняем динию на смену
        $request->merge(['line_id' => $id]);
        $extra_id = LinesExtra::insertGetId($request->only((new LinesExtra)->getFillable()));
        if ($extra_id) {
            return Util::successMsg([
                'line_id' => $id,
                'line_extra_id' => $extra_id,
            ], 201);
        } else {
            return Util::errorMsg($extra_id, 400);
        }
    }

    public function update(Request $request)
    {
        $line = LinesExtra::find($request->post('line_extra_id'));
        if (! $line) {
            return Util::errorMsg(self::LINE_NOT_FOUND, 404);
        }

        $old = $line->toArray();

        // Окно линии принадлежит текущей смене: дату навязываем из сессии (время берём из запроса),
        // иначе устаревший стор на фронте «протянет» даты прошлой смены в lines_extra
        $sessionDate = Util::getSessionAsArray($request)['date']
            ? Carbon::parse(Util::getSessionAsArray($request)['date'])->startOfDay()
            : null;
        if ($sessionDate) {
            foreach (['started_at', 'ended_at'] as $f) {
                if ($value = $request->post($f)) {
                    $request->merge([$f => Carbon::parse($value)
                        ->year($sessionDate->year)->month($sessionDate->month)->day($sessionDate->day)
                        ->format('Y-m-d H:i:s')]);
                }
            }
        }

        // date/isDay не трогаем: строка lines_extra принадлежит своей смене
        $line->update(
            collect($request->only((new LinesExtra)->getFillable()))->except(['date', 'isDay'])->toArray()
        );
        Lines::find($line->line_id)->update($request->only((new Lines)->getFillable()));

        // Сохранение подготовительного/заключительного времени как значений по умолчанию
        if ($request->post('prep_as_def')) {
            Util::setDefault($line->line_id, 'prep_time', $request->post('prep_time'));
        }
        if ($request->post('after_as_def')) {
            Util::setDefault($line->line_id, 'after_time', $request->post('after_time'));
        }
        // Производительность редактируется в шапке линии и в реестре — единый источник lines_defaults
        if ($request->input('defaults.perfomance') !== null) {
            Util::setDefault($line->line_id, 'perfomance', $request->input('defaults.perfomance'));
        }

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
        SlotsController::afterLineUpdate($request, $old);

        return Util::successMsg($log ? $log : []);
    }

    /**
     * Данные реестра линий: правила (lines) + шаблон смены (lines_defaults)
     */
    public function registry(Request $request)
    {
        $lines = Lines::with('linesDefault')->orderBy('line_id')->get()->map(function (Lines $line) {
            $default = $line->linesDefault;

            return array_merge($line->makeHidden('linesDefault')->toArray(), [
                'perfomance' => $default->perfomance ?? null,
                'prep_time' => $default->prep_time ?? null,
                'after_time' => $default->after_time ?? null,
                'workers_count' => $default->workers_count ?? null,
            ]);
        });

        return Util::successMsg($lines->toArray());
    }

    /**
     * Массовое обновление линий: правила → lines, шаблон смены → lines_defaults.
     * Поля, отсутствующие в fields, не трогаются.
     */
    public function bulkUpdate(Request $request)
    {
        $lineIds = $request->post('line_ids', []);
        $fields = $request->post('fields', []);
        if (! is_array($lineIds) || empty($lineIds) || ! is_array($fields) || empty($fields)) {
            return Util::errorMsg('Нет данных для обновления');
        }

        $existing = array_map('intval', Lines::whereIn('line_id', $lineIds)->pluck('line_id')->toArray());
        if (array_diff(array_map('intval', $lineIds), $existing)) {
            return Util::errorMsg('Линия не найдена');
        }

        $lineFields = array_intersect_key($fields, array_flip(['title', 'color', 'type_id', 'return_type', 'use_dating', 'calc_boil', 'pack_categories', 'can_repeat']));
        if (array_key_exists('pack_categories', $lineFields)) {
            $lineFields['pack_categories'] = $lineFields['pack_categories'] === null
                ? null
                : json_encode($lineFields['pack_categories']);
        }
        $defaultFields = array_intersect_key($fields, array_flip(['perfomance', 'workers_count', 'prep_time', 'after_time']));

        foreach ($lineIds as $lineId) {
            if ($lineFields) {
                Lines::where('line_id', $lineId)->update($lineFields);
            }
            if ($defaultFields) {
                LinesDefault::updateOrCreate(['line_id' => $lineId], $defaultFields);
            }
        }

        return Util::successMsg('Линии обновлены');
    }

    public function delete(Request $request)
    {
        $line = Lines::find($request->post('line_id'));
        if (! $line) {
            return Util::errorMsg(self::LINE_NOT_FOUND, 404);
        }
        if (ProductsPlan::whereHas('slot', fn ($q) => $q->where('line_id', $line->line_id))->exists()) {
            return Util::errorMsg('Линия используется в планах');
        }
        $delete = $line->delete();
        if ($delete) {
            return Util::successMsg('Линия удалена', 200);
        } else {
            return Util::errorMsg($delete, 400);
        }
    }

    /* ACTIONS */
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
            $diff = Carbon::parse($downFrom)->diffInMinutes($downTime);
            $line->down_time += $diff;
            $line->down_from = null;
            $line->save();
            SlotsController::down($request, $downFrom);
        } else {
            $line->down_from = $downTime->format('Y-m-d H:i:s');
            $line->save();
        }

        $logData = [
            'line_id' => $line->line_id,
            'action' => 'Остановка работы линии по причине: '.$request->post('reason'),
        ] + Util::getSessionAsArray($request) +
        ($downFrom ? ['ended_at' => $downTime->format('Y-m-d H:i:s')] :
            ['started_at' => $downTime->format('Y-m-d H:i:s')]);

        $log = $downFrom ? LogsController::update($logData) : LogsController::create($logData);

        return Util::successMsg($log, 200);
    }

    public static function updateLinesTime(array $plansOrder)
    {
        foreach ($plansOrder as $line_id => $plans) {
            $firstPlan = reset($plans);
            if (! $firstPlan) {
                continue;
            }
            $start = Carbon::parse($firstPlan['started_at']);
            $end = Carbon::parse(end($plans)['ended_at']);

            LinesExtra::where('line_id', $line_id)
                ->where('isDay', $firstPlan['isDay'])
                ->where('date', $firstPlan['date'])
                ->get()->each(function ($line) use ($start, $end) {
                    $line->update([
                        'started_at' => $start->addMinutes(-$line->prep_time),
                        'ended_at' => $end->addMinutes($line->after_time),
                    ]);
                });
        }
    }
}
