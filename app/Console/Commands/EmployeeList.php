<?php

namespace App\Console\Commands;

use App\Models\Employee;
use Illuminate\Console\Command;

class EmployeeList extends Command
{
    protected $signature = 'employee:list';

    protected $description = 'Показать список сотрудников';

    public function handle(): int
    {
        $this->table(
            ['ID', 'Telegram ID', 'Имя', 'Username', 'Роль', 'Доступ'],
            Employee::orderBy('name')->get()->map(fn (Employee $e) => [
                $e->id,
                $e->telegram_id,
                $e->name,
                $e->username ? '@'.$e->username : '—',
                $e->role->label(),
                $e->is_active ? 'да' : 'нет',
            ]),
        );

        return self::SUCCESS;
    }
}
