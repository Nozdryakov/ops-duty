<?php

namespace App\Console\Commands;

use App\Enums\EmployeeRole;
use App\Models\Employee;
use Illuminate\Console\Command;

class EmployeeAdd extends Command
{
    protected $signature = 'employee:add
        {telegram_id : Telegram ID сотрудника (число)}
        {name : Имя сотрудника}
        {--username= : Telegram username (без @)}
        {--admin : Назначить роль администратора}';

    protected $description = 'Добавить сотрудника (или обновить существующего) и открыть ему доступ к боту';

    public function handle(): int
    {
        $telegramId = $this->argument('telegram_id');

        if (! preg_match('/^\d{1,20}$/', $telegramId)) {
            $this->error('Telegram ID должен быть числом.');

            return self::FAILURE;
        }

        $attributes = [
            'name' => $this->argument('name'),
            'role' => $this->option('admin') ? EmployeeRole::Admin : EmployeeRole::Employee,
            'is_active' => true,
        ];

        if ($this->option('username')) {
            $attributes['username'] = ltrim($this->option('username'), '@');
        }

        $employee = Employee::updateOrCreate(['telegram_id' => (int) $telegramId], $attributes);

        $this->info(sprintf(
            '%s: %s (ID %d), роль: %s.',
            $employee->wasRecentlyCreated ? 'Сотрудник добавлен' : 'Сотрудник обновлён',
            $employee->name,
            $employee->telegram_id,
            $employee->role->label(),
        ));

        return self::SUCCESS;
    }
}
