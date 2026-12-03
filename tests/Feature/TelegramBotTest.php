<?php

namespace Tests\Feature;

use App\Enums\TransferStatus;
use App\Jobs\SendTelegramMessage;
use App\Models\Duty;
use App\Models\DutyTransfer;
use App\Models\Employee;
use App\Services\DutyService;
use App\Telegram\StateStore;
use App\Telegram\UpdateHandler;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TelegramBotTest extends TestCase
{
    use RefreshDatabase;

    private int $updateId = 1;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake(['*' => Http::response(['ok' => true, 'result' => true])]);
    }

    public function test_unknown_user_gets_access_denied(): void
    {
        $this->message(555, '/start');

        $this->assertSent('sendMessage', fn ($p) => $p['chat_id'] === 555 && str_contains($p['text'], 'Доступ запрещён') && str_contains($p['text'], '555'));
    }

    public function test_inactive_employee_gets_access_denied(): void
    {
        $employee = Employee::factory()->inactive()->create();

        $this->message($employee->telegram_id, '/start');

        $this->assertSent('sendMessage', fn ($p) => str_contains($p['text'], 'Доступ запрещён'));
    }

    public function test_start_shows_menu_and_hides_assign_for_regular_employee(): void
    {
        $employee = Employee::factory()->create(['username' => 'old']);

        $this->message($employee->telegram_id, '/start', 'new_name');

        $this->assertSent('sendMessage', function ($p) {
            $buttons = collect($p['reply_markup']['keyboard'])->flatten()->all();

            return in_array('👤 Кто дежурный?', $buttons, true) && ! in_array('✏️ Назначить дежурство', $buttons, true);
        });
        $this->assertSame('new_name', $employee->fresh()->username);
    }

    public function test_admin_sees_assign_button(): void
    {
        $admin = Employee::factory()->admin()->create();

        $this->message($admin->telegram_id, '/start');

        $this->assertSent('sendMessage', fn ($p) => in_array('✏️ Назначить дежурство', collect($p['reply_markup']['keyboard'])->flatten()->all(), true));
    }

    public function test_regular_employee_cannot_assign_via_crafted_callback(): void
    {
        $employee = Employee::factory()->create();
        app(StateStore::class)->put($employee->id, 'assign', ['employee_id' => $employee->id, 'dates' => ['2026-12-03']]);

        $this->press($employee->telegram_id, 'as:ok');
        $this->message($employee->telegram_id, '✏️ Назначить дежурство');

        $this->assertSame(0, Duty::count());
        $this->assertSent('answerCallbackQuery', fn ($p) => str_contains($p['text'] ?? '', 'Недостаточно прав'));
        $this->assertSent('sendMessage', fn ($p) => str_contains($p['text'], 'Недостаточно прав'));
    }

    public function test_admin_assigns_duty_through_buttons(): void
    {
        $admin = Employee::factory()->admin()->create();
        $employee = Employee::factory()->create();

        $this->press($admin->telegram_id, 'as:new');
        $this->press($admin->telegram_id, "as:emp:{$employee->id}");
        $this->press($admin->telegram_id, 'as:d:2026-12-03');
        $this->press($admin->telegram_id, 'as:d:2026-12-04');
        $this->press($admin->telegram_id, 'as:d:2026-12-04'); // снять выбор
        $this->press($admin->telegram_id, 'as:d:2026-12-01'); // прошедшая дата — игнорируется
        $this->press($admin->telegram_id, 'as:review');
        $this->press($admin->telegram_id, 'as:ok');

        $this->assertSame(['2026-12-03'], Duty::pluck('date')->map(fn ($d) => substr($d, 0, 10))->all());
        $this->assertSame($employee->id, Duty::first()->employee_id);
        Queue::assertPushed(SendTelegramMessage::class, fn ($job) => $job->chatId === $employee->telegram_id);
        $this->assertSent('editMessageText', fn ($p) => str_contains($p['text'], 'Назначение выполнено'));
    }

    public function test_admin_cancels_duty_through_buttons(): void
    {
        $admin = Employee::factory()->admin()->create();
        $employee = Employee::factory()->create();
        app(DutyService::class)->assign($admin, $employee, ['2026-12-03']);

        $this->press($admin->telegram_id, 'as:e:2026-12-03');
        $this->press($admin->telegram_id, 'as:delok:2026-12-03');

        $this->assertSame(0, Duty::count());
    }

    public function test_transfer_and_accept_through_buttons(): void
    {
        $admin = Employee::factory()->admin()->create();
        $from = Employee::factory()->create();
        $to = Employee::factory()->create();
        app(DutyService::class)->assign($admin, $from, ['2026-12-02']);

        $this->press($from->telegram_id, 'tr:p:2026-12-02');
        $this->press($from->telegram_id, "tr:ok:2026-12-02:{$to->id}");

        $transfer = DutyTransfer::firstOrFail();
        $this->assertSame($from->id, Duty::first()->employee_id);

        // Посторонний не может принять чужой запрос.
        $this->press($admin->telegram_id, "tf:a:{$transfer->id}");
        $this->assertSame($from->id, Duty::first()->employee_id);

        $this->press($to->telegram_id, "tf:a:{$transfer->id}");
        $this->assertSame($to->id, Duty::first()->employee_id);
        $this->assertSame(TransferStatus::Accepted, $transfer->fresh()->status);

        // Повторное принятие отклоняется.
        $this->press($to->telegram_id, "tf:a:{$transfer->id}");
        $this->assertSent('answerCallbackQuery', fn ($p) => str_contains($p['text'] ?? '', 'уже принят'));
    }

    public function test_crafted_self_transfer_is_rejected(): void
    {
        $admin = Employee::factory()->admin()->create();
        $from = Employee::factory()->create();
        app(DutyService::class)->assign($admin, $from, ['2026-12-02']);

        $this->press($from->telegram_id, "tr:ok:2026-12-02:{$from->id}");

        $this->assertSame(0, DutyTransfer::count());
        $this->assertSent('answerCallbackQuery', fn ($p) => str_contains($p['text'] ?? '', 'самому себе'));
    }

    public function test_who_is_on_duty(): void
    {
        $admin = Employee::factory()->admin()->create();
        $current = Employee::factory()->create(['name' => 'Иван', 'username' => 'ivan']);
        $next = Employee::factory()->create(['name' => 'Пётр', 'username' => 'petr']);
        app(DutyService::class)->assign($admin, $current, ['2026-12-02']);
        app(DutyService::class)->assign($admin, $next, ['2026-12-05']);

        $this->message($admin->telegram_id, '👤 Кто дежурный?');

        $this->assertSent('sendMessage', fn ($p) => str_contains($p['text'], 'Иван') && str_contains($p['text'], '@ivan')
            && str_contains($p['text'], '02.12.2026') && str_contains($p['text'], 'Пётр') && str_contains($p['text'], '05.12.2026'));
    }

    public function test_who_is_on_duty_when_nobody_assigned(): void
    {
        $employee = Employee::factory()->create();

        $this->message($employee->telegram_id, '👤 Кто дежурный?');

        $this->assertSent('sendMessage', fn ($p) => str_contains($p['text'], 'дежурный не назначен'));
    }

    public function test_schedule_shows_week_with_today_and_empty_days(): void
    {
        $admin = Employee::factory()->admin()->create();
        $employee = Employee::factory()->create(['name' => 'Иван']);
        app(DutyService::class)->assign($admin, $employee, ['2026-12-02']);

        $this->message($admin->telegram_id, '📅 График дежурств');
        $this->press($admin->telegram_id, 'sch:2026-12-07');

        $this->assertSent('sendMessage', fn ($p) => str_contains($p['text'], '30.11.2026 – 06.12.2026')
            && str_contains($p['text'], '👉 <b>Ср 02.12 — Иван')
            && str_contains($p['text'], 'не назначен'));
        $this->assertSent('editMessageText', fn ($p) => str_contains($p['text'], '07.12.2026 – 13.12.2026'));
    }

    public function test_notifications_are_sent_once(): void
    {
        $admin = Employee::factory()->admin()->create();
        $today = Employee::factory()->create();
        $tomorrow = Employee::factory()->create();
        app(DutyService::class)->assign($admin, $today, ['2026-12-02']);
        app(DutyService::class)->assign($admin, $tomorrow, ['2026-12-03']);
        Queue::fake();

        $this->travelTo(CarbonImmutable::parse('2026-12-02 08:59', 'Europe/Moscow'));
        $this->artisan('duty:notify')->assertSuccessful();
        Queue::assertNothingPushed();

        $this->travelTo(CarbonImmutable::parse('2026-12-02 18:00', 'Europe/Moscow'));
        $this->artisan('duty:notify')->assertSuccessful();
        $this->artisan('duty:notify')->assertSuccessful();

        Queue::assertPushed(SendTelegramMessage::class, 2);
        Queue::assertPushed(SendTelegramMessage::class, fn ($job) => $job->chatId === $today->telegram_id && str_contains($job->text, 'началось'));
        Queue::assertPushed(SendTelegramMessage::class, fn ($job) => $job->chatId === $tomorrow->telegram_id && str_contains($job->text, 'завтра'));
    }

    public function test_employee_add_command(): void
    {
        $this->artisan('employee:add', ['telegram_id' => '123456', 'name' => 'Анна', '--username' => '@anna', '--admin' => true])
            ->assertSuccessful();

        $employee = Employee::where('telegram_id', 123456)->first();
        $this->assertTrue($employee->isAdmin());
        $this->assertSame('anna', $employee->username);

        $this->artisan('employee:remove', ['telegram_id' => '123456'])->assertSuccessful();
        $this->assertFalse($employee->fresh()->is_active);
    }

    private function message(int $fromId, string $text, ?string $username = null): void
    {
        app(UpdateHandler::class)->handle([
            'update_id' => $this->updateId++,
            'message' => [
                'message_id' => 1,
                'from' => array_filter(['id' => $fromId, 'first_name' => 'Test', 'username' => $username]),
                'chat' => ['id' => $fromId, 'type' => 'private'],
                'text' => $text,
            ],
        ]);
    }

    private function press(int $fromId, string $data): void
    {
        app(UpdateHandler::class)->handle([
            'update_id' => $this->updateId++,
            'callback_query' => [
                'id' => (string) $this->updateId,
                'from' => ['id' => $fromId, 'first_name' => 'Test'],
                'message' => ['message_id' => 10, 'chat' => ['id' => $fromId, 'type' => 'private']],
                'data' => $data,
            ],
        ]);
    }

    private function assertSent(string $method, callable $check): void
    {
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/'.$method) && $check($request->data()));
    }
}
