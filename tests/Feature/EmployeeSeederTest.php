<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Telegram\UpdateHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EmployeeSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_admins_are_created_once_and_existing_are_untouched(): void
    {
        config(['duty.default_admins' => ['111', '222']]);
        Employee::factory()->inactive()->create(['telegram_id' => 222, 'name' => 'Отключён']);

        $this->seed();
        $this->seed();

        $this->assertSame(2, Employee::count());
        $this->assertTrue(Employee::where('telegram_id', 111)->first()->isAdmin());
        $this->assertSame('Сотрудник 111', Employee::where('telegram_id', 111)->first()->name);
        $this->assertFalse(Employee::where('telegram_id', 222)->first()->is_active);
    }

    public function test_placeholder_name_is_replaced_by_telegram_name(): void
    {
        Http::fake(['*' => Http::response(['ok' => true, 'result' => true])]);
        config(['duty.default_admins' => ['111']]);
        $this->seed();
        $named = Employee::factory()->create(['name' => 'Своё имя']);

        foreach ([[111, 'Анна', 'Смирнова'], [$named->telegram_id, 'Другое', null]] as [$id, $first, $last]) {
            app(UpdateHandler::class)->handle(['update_id' => 1, 'message' => [
                'message_id' => 1,
                'from' => array_filter(['id' => $id, 'first_name' => $first, 'last_name' => $last, 'username' => 'u'.$id]),
                'chat' => ['id' => $id, 'type' => 'private'],
                'text' => '/start',
            ]]);
        }

        $this->assertSame('Анна Смирнова', Employee::where('telegram_id', 111)->first()->name);
        $this->assertSame('u111', Employee::where('telegram_id', 111)->first()->username);
        $this->assertSame('Своё имя', $named->fresh()->name);
    }
}
