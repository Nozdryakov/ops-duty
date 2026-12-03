<?php

namespace App\Enums;

enum EmployeeRole: string
{
    case Admin = 'admin';
    case Employee = 'employee';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'администратор',
            self::Employee => 'сотрудник',
        };
    }
}
