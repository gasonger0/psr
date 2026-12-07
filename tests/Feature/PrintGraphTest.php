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
