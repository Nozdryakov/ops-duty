<?php

namespace Tests\Feature;

use App\Enums\TransferStatus;
use App\Exceptions\DutyException;
use App\Jobs\SendTelegramMessage;
use App\Models\Duty;
use App\Models\Employee;
use App\Services\DutyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DutyAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private DutyService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->service = app(DutyService::class);
    }

    public function test_admin_assigns_employee_to_several_dates_and_employee_is_notified(): void
    {
        $admin = Employee::factory()->admin()->create();
        $employee = Employee::factory()->create();

        $result = $this->service->assign($admin, $employee, ['2026-12-05', '2026-12-03', '2026-12-05']);

        $this->assertSame(['2026-12-03', '2026-12-05'], $result['assigned']);
        $this->assertSame(2, Duty::where('employee_id', $employee->id)->count());
        Queue::assertPushed(SendTelegramMessage::class, fn ($job) => $job->chatId === $employee->telegram_id
            && str_contains($job->text, 'назначено')
            && str_contains($job->text, '03.12.2026')
            && str_contains($job->text, '05.12.2026'));
        Queue::assertPushed(SendTelegramMessage::class, 1);
    }

    public function test_only_one_duty_per_date_reassignment_replaces_and_notifies_previous(): void
    {
        $admin = Employee::factory()->admin()->create();
        $first = Employee::factory()->create();
        $second = Employee::factory()->create();

        $this->service->assign($admin, $first, ['2026-12-03']);
        $result = $this->service->assign($admin, $second, ['2026-12-03']);

        $this->assertSame(1, Duty::where('date', '2026-12-03')->count());
        $this->assertSame($second->id, Duty::where('date', '2026-12-03')->first()->employee_id);
        $this->assertSame($first->id, $result['replaced']['2026-12-03']->id);
        Queue::assertPushed(SendTelegramMessage::class, fn ($job) => $job->chatId === $first->telegram_id && str_contains($job->text, 'отменено'));
        Queue::assertPushed(SendTelegramMessage::class, fn ($job) => $job->chatId === $second->telegram_id && str_contains($job->text, 'назначено'));
    }

    public function test_reassigning_same_employee_changes_nothing(): void
    {
        $admin = Employee::factory()->admin()->create();
        $employee = Employee::factory()->create();

        $this->service->assign($admin, $employee, ['2026-12-03']);
        $result = $this->service->assign($admin, $employee, ['2026-12-03']);

        $this->assertSame([], $result['assigned']);
        Queue::assertPushed(SendTelegramMessage::class, 1);
    }

    public function test_regular_employee_cannot_assign(): void
    {
        $user = Employee::factory()->create();

        $this->expectException(DutyException::class);
        $this->service->assign($user, $user, ['2026-12-03']);
    }

    public function test_cannot_assign_past_date(): void
    {
        $admin = Employee::factory()->admin()->create();

        $this->expectException(DutyException::class);
        $this->service->assign($admin, $admin, ['2026-12-01']);
    }

    public function test_cannot_assign_inactive_employee(): void
    {
        $admin = Employee::factory()->admin()->create();
        $inactive = Employee::factory()->inactive()->create();

        $this->expectException(DutyException::class);
        $this->service->assign($admin, $inactive, ['2026-12-03']);
    }

    public function test_admin_cancels_duty_employee_is_notified_and_pending_transfers_voided(): void
    {
        $admin = Employee::factory()->admin()->create();
        $employee = Employee::factory()->create();
        $other = Employee::factory()->create();
        $this->service->assign($admin, $employee, ['2026-12-03']);
        $transfer = $this->service->requestTransfer($employee, '2026-12-03', $other);

        $this->service->cancel($admin, '2026-12-03');

        $this->assertDatabaseMissing('duties', ['date' => '2026-12-03']);
        $this->assertSame(TransferStatus::Cancelled, $transfer->fresh()->status);
        $this->assertNull($transfer->fresh()->duty_id); // история сохранена
        Queue::assertPushed(SendTelegramMessage::class, fn ($job) => $job->chatId === $employee->telegram_id && str_contains($job->text, 'отменено'));
        Queue::assertPushed(SendTelegramMessage::class, fn ($job) => $job->chatId === $other->telegram_id && str_contains($job->text, 'не актуален'));
    }

    public function test_regular_employee_cannot_cancel(): void
    {
        $admin = Employee::factory()->admin()->create();
        $employee = Employee::factory()->create();
        $this->service->assign($admin, $employee, ['2026-12-03']);

        try {
            $this->service->cancel($employee, '2026-12-03');
            $this->fail('Ожидалось исключение');
        } catch (DutyException) {
            $this->assertDatabaseHas('duties', ['date' => '2026-12-03']);
        }
    }

    public function test_cancel_missing_duty_fails(): void
    {
        $admin = Employee::factory()->admin()->create();

        $this->expectException(DutyException::class);
        $this->service->cancel($admin, '2026-12-03');
    }

    public function test_reassignment_voids_pending_transfer(): void
    {
        $admin = Employee::factory()->admin()->create();
        $a = Employee::factory()->create();
        $b = Employee::factory()->create();
        $c = Employee::factory()->create();
        $this->service->assign($admin, $a, ['2026-12-03']);
        $transfer = $this->service->requestTransfer($a, '2026-12-03', $b);

        $this->service->assign($admin, $c, ['2026-12-03']);

        $this->assertSame(TransferStatus::Cancelled, $transfer->fresh()->status);
        $this->expectException(DutyException::class);
        $this->service->acceptTransfer($b, $transfer->id);
    }
}
