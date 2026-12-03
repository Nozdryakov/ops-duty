<?php

namespace Tests\Feature;

use App\Enums\TransferStatus;
use App\Exceptions\DutyException;
use App\Jobs\SendTelegramMessage;
use App\Models\Duty;
use App\Models\DutyTransfer;
use App\Models\Employee;
use App\Services\DutyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DutyTransferTest extends TestCase
{
    use RefreshDatabase;

    private DutyService $service;

    private Employee $from;

    private Employee $to;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->service = app(DutyService::class);

        $admin = Employee::factory()->admin()->create();
        $this->from = Employee::factory()->create();
        $this->to = Employee::factory()->create();
        $this->service->assign($admin, $this->from, ['2026-12-02']); // сегодня
    }

    public function test_request_keeps_responsibility_and_notifies_recipient_with_buttons(): void
    {
        $transfer = $this->service->requestTransfer($this->from, '2026-12-02', $this->to);

        $this->assertSame(TransferStatus::Pending, $transfer->status);
        $this->assertSame($this->from->id, Duty::where('date', '2026-12-02')->first()->employee_id);
        Queue::assertPushed(SendTelegramMessage::class, fn ($job) => $job->chatId === $this->to->telegram_id
            && json_encode($job->replyMarkup) === json_encode(['inline_keyboard' => [[
                ['text' => '✅ Принять', 'callback_data' => "tf:a:{$transfer->id}"],
                ['text' => '❌ Отклонить', 'callback_data' => "tf:d:{$transfer->id}"],
            ]]]));
    }

    public function test_accept_moves_duty_and_notifies_initiator(): void
    {
        $transfer = $this->service->requestTransfer($this->from, '2026-12-02', $this->to);

        $result = $this->service->acceptTransfer($this->to, $transfer->id);

        $this->assertSame(TransferStatus::Accepted, $result->status);
        $this->assertNotNull($result->responded_at);
        $this->assertSame($this->to->id, Duty::where('date', '2026-12-02')->first()->employee_id);
        $this->assertSame(1, Duty::where('date', '2026-12-02')->count());
        Queue::assertPushed(SendTelegramMessage::class, fn ($job) => $job->chatId === $this->from->telegram_id && str_contains($job->text, 'принял'));
    }

    public function test_request_cannot_be_accepted_twice(): void
    {
        $transfer = $this->service->requestTransfer($this->from, '2026-12-02', $this->to);
        $this->service->acceptTransfer($this->to, $transfer->id);

        $this->expectExceptionMessage('уже принят');
        $this->service->acceptTransfer($this->to, $transfer->id);
    }

    public function test_only_recipient_can_accept(): void
    {
        $stranger = Employee::factory()->create();
        $transfer = $this->service->requestTransfer($this->from, '2026-12-02', $this->to);

        foreach ([$stranger, $this->from] as $actor) {
            try {
                $this->service->acceptTransfer($actor, $transfer->id);
                $this->fail('Ожидалось исключение');
            } catch (DutyException) {
            }
        }

        $this->assertSame($this->from->id, Duty::where('date', '2026-12-02')->first()->employee_id);
        $this->assertSame(TransferStatus::Pending, $transfer->fresh()->status);
    }

    public function test_cannot_transfer_to_self(): void
    {
        $this->expectExceptionMessage('самому себе');
        $this->service->requestTransfer($this->from, '2026-12-02', $this->from);
    }

    public function test_cannot_transfer_someone_elses_duty(): void
    {
        $this->expectException(DutyException::class);
        $this->service->requestTransfer($this->to, '2026-12-02', $this->from);
    }

    public function test_only_one_pending_request_per_duty(): void
    {
        $third = Employee::factory()->create();
        $this->service->requestTransfer($this->from, '2026-12-02', $this->to);

        $this->expectExceptionMessage('уже есть запрос');
        $this->service->requestTransfer($this->from, '2026-12-02', $third);
    }

    public function test_decline_keeps_duty_and_notifies_initiator(): void
    {
        $transfer = $this->service->requestTransfer($this->from, '2026-12-02', $this->to);

        $this->service->declineTransfer($this->to, $transfer->id);

        $this->assertSame(TransferStatus::Declined, $transfer->fresh()->status);
        $this->assertSame($this->from->id, Duty::where('date', '2026-12-02')->first()->employee_id);
        Queue::assertPushed(SendTelegramMessage::class, fn ($job) => $job->chatId === $this->from->telegram_id && str_contains($job->text, 'отклонил'));

        $this->expectException(DutyException::class);
        $this->service->acceptTransfer($this->to, $transfer->id);
    }

    public function test_withdrawn_request_cannot_be_accepted_and_new_one_allowed(): void
    {
        $transfer = $this->service->requestTransfer($this->from, '2026-12-02', $this->to);
        $this->service->withdrawTransfer($this->from, $transfer->id);

        $this->assertSame(TransferStatus::Cancelled, $transfer->fresh()->status);
        $this->service->requestTransfer($this->from, '2026-12-02', $this->to);
        $this->assertSame(2, DutyTransfer::count());

        $this->expectException(DutyException::class);
        $this->service->acceptTransfer($this->to, $transfer->id);
    }

    public function test_expired_request_cannot_be_accepted(): void
    {
        $transfer = $this->service->requestTransfer($this->from, '2026-12-02', $this->to);
        $this->travel(1)->days();

        try {
            $this->service->acceptTransfer($this->to, $transfer->id);
            $this->fail('Ожидалось исключение');
        } catch (DutyException) {
        }

        $this->assertSame(TransferStatus::Cancelled, $transfer->fresh()->status);
        $this->assertSame($this->from->id, Duty::where('date', '2026-12-02')->first()->employee_id);
    }

    public function test_history_of_transfers_is_preserved(): void
    {
        $t1 = $this->service->requestTransfer($this->from, '2026-12-02', $this->to);
        $this->service->acceptTransfer($this->to, $t1->id);
        $t2 = $this->service->requestTransfer($this->to, '2026-12-02', $this->from);
        $this->service->declineTransfer($this->from, $t2->id);

        $history = DutyTransfer::orderBy('id')->get();
        $this->assertCount(2, $history);
        $this->assertSame([TransferStatus::Accepted, TransferStatus::Declined], $history->pluck('status')->all());
        $this->assertSame([$this->from->id, $this->to->id], $history->pluck('from_employee_id')->all());
    }
}
