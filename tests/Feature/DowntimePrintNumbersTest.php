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
        $strings = $zip->getFromName('xl/sharedStrings.xml');
        $zip->close();
        unlink($path);

        // 1.5 часа * 2 человека = 3.00 — серверное число в ячейке «Итого часов»
        $this->assertStringContainsString('3.00', $sheet);
        // формул по ячейкам времени больше нет
        $this->assertStringNotContainsString('<f>', $sheet);
        // времена записаны Excel-сериалами с форматом времени (09:00 = 0.375, 10:30 = 0.4375)
        $this->assertStringContainsString('0.375', $sheet);
        $this->assertStringContainsString('0.4375', $sheet);
    }
}
