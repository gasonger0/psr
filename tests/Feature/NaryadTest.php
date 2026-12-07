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
