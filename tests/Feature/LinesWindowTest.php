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
