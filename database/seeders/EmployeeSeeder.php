<?php

namespace Database\Seeders;

use App\Enums\EmployeeRole;
use App\Models\Employee;
use Illuminate\Database\Seeder;

/**
 * Создаёт администраторов из DUTY_DEFAULT_ADMINS, если их ещё нет.
 * Уже существующие записи (в том числе отключённые) не изменяются.
 */
class EmployeeSeeder extends Seeder
{
    public function run(): void
    {
        foreach (config('duty.default_admins') as $telegramId) {
            Employee::firstOrCreate(
                ['telegram_id' => (int) $telegramId],
                [
                    'name' => Employee::placeholderName((int) $telegramId),
                    'role' => EmployeeRole::Admin,
                    'is_active' => true,
                ],
            );
        }
    }
}
