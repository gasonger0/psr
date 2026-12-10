<?php

namespace Tests\Feature;

use App\Http\Controllers\SlotsController;
use App\Models\Companies;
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
    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Companies::create(['title' => 'ТестКомпания', 'stay_cost' => 100]);
        $this->worker = Workers::create(['title' => 'Тестов Сотрудник', 'company_id' => $this->company->company_id]);
        $this->worker2 = Workers::create(['title' => 'Тестов Сотрудник 2', 'company_id' => $this->company->company_id]);
        $this->lineA = Lines::create(['title' => 'Линия А', 'type_id' => 2]);
        $this->lineB = Lines::create(['title' => 'Линия Б', 'type_id' => 2]);
    }

    protected function tearDown(): void
    {
        Slots::whereIn('line_id', [$this->lineA->line_id, $this->lineB->line_id])->delete();
        Workers::whereIn('worker_id', [$this->worker->worker_id, $this->worker2->worker_id])->delete();
        Companies::where('company_id', $this->company->company_id)->delete();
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

        (new SlotsController)->change($this->futureRequest(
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

    public function test_create_rejects_inverted_times(): void
    {
        $response = (new SlotsController)->create($this->futureRequest(
            '/workers_slots/create', 'POST',
            [
                'worker_id' => $this->worker->worker_id,
                'line_id' => $this->lineA->line_id,
                'started_at' => self::DATE.' 14:12:00',
                'ended_at' => self::DATE.' 10:53:00',
            ]
        ));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertNull(
            Slots::where('worker_id', $this->worker->worker_id)
                ->where('line_id', $this->lineA->line_id)
                ->first()
        );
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
