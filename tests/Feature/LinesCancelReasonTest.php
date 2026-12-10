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
