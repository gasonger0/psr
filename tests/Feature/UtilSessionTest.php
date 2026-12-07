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
