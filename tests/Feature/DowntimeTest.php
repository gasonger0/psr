<?php

namespace Tests\Feature;

use App\Http\Controllers\LinesController;
use App\Http\Controllers\LogsController;
use App\Models\Companies;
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
    private Companies $company;
    private string $filePath = '';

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
        Companies::where('company_id', $this->company->company_id)->delete();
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
            'people_count' => 0,
            'workers' => '',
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
