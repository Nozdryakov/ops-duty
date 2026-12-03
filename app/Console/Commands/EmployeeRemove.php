<?php

namespace App\Console\Commands;

use App\Models\Employee;
use Illuminate\Console\Command;

class EmployeeRemove extends Command
{
    protected $signature = 'employee:remove {telegram_id : Telegram ID сотрудника}';

    protected $description = 'Закрыть сотруднику доступ к боту (история дежурств сохраняется)';

    public function handle(): int
    {
        $employee = Employee::where('telegram_id', (int) $this->argument('telegram_id'))->first();

        if (! $employee) {
            $this->error('Сотрудник не найден.');

            return self::FAILURE;
        }

        $employee->update(['is_active' => false]);
        $this->info("Доступ для {$employee->name} закрыт. Назначенные ему дежурства переназначьте через бота.");

        return self::SUCCESS;
    }
}
