<?php

namespace App\Http\Controllers;

use App\Models\Companies;
use App\Models\Slots;
use App\Util;
use Illuminate\Http\Request;
use App\Models\Logs;
use Carbon\Carbon;
use Shuchkin\SimpleXLSXGen;
use App\Models\Lines;
use App\Models\Workers;
use function PHPUnit\Framework\returnArgument;

class LogsController extends Controller
{
    /**
     * Работники на линии, пересекающиеся с простоем (по смене)
     */
    private static function lineWorkers(array $data): array
    {
        $workers = Slots::withSession($data)
            ->where('line_id', $data['line_id'])
            ->where('no_show', '!=', 1)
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

    public static function update(array $data)
    {
        $log = Logs::withSession($data)->where('line_id', $data['line_id'])->where('ended_at', null)->first();
        if ($log) {
            // пересчитываем людей по полному окну простоя
            $log->update($data + self::lineWorkers($data + ['started_at' => $log->started_at]));
        }
        return 'Простой завершён';
    }

    public function get(Request $request)
    {
        return Util::successMsg(Logs::withSession($request)->get()->toArray());
    }

    public function print(Request $request)
    {
        /* 1) просто выводим журнал
         2) Обходим записи по порядку и обрабатываем как:
            - Получаем список компаний через Compaines::get()
            - Парсим время простоя, считаем его длительность
            - Берём список сотрудников простоя и по компаниям перемножаем на длительности
         */

        // $columns = [[
        //     'Стоимость простоя',
        //     '220'
        // ], []];
        $columns =
            [[
                'Линия',
                'Начат',
                'Окончен',
                'Кол-во человек на линии',
                'Итого часов простоев',
                'Стоимость',
                'Причина'
        ]];
        $companies = [];
        $lines = [];
        Logs::withSession($request)
            ->with('line')
            ->orderBy('started_at', 'ASC')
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

        array_push($columns, [], ["ИТОГО ПО ЛИНИЯМ", "ЧАС", "СТОИМОСТЬ", "ЧЕЛОВЕК"]);
        foreach ($lines as $line) {
            $columns[] = [
                $line['title'],
                number_format($line['hours'], 2, '.', ''),
                number_format($line['cost'], 2, '.', ''),
                $line['people']
            ];
        }

        array_push($columns, [], ['КОМПАНИИ', 'ЧЕЛ-ЧАС']);
        foreach ($companies as $company) {
            $columns[] = [
                $company['title'],
                $company['hours']
            ];
        }

        array_push($columns, [],[],
        ["Начальник смены"], 
        [],
        ["Мастер"], 
        [],
        ["Начальник производства"], 
        [],
        ["Главный инженер"]
        );

        $session = Util::getSessionAsArray($request);
        $xlsx = SimpleXLSXGen::fromArray($columns);
        $name = "Простои_$session[date]_" . ($session['isDay'] ? 'День' : 'Ночь') . ".xlsx";
        $xlsx->saveAs(storage_path('app/'.$name));
        return response()->download(storage_path('app/'.$name))->deleteFileAfterSend(true);
    }
}
