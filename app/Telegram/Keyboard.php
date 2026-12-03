<?php

namespace App\Telegram;

use App\Models\Employee;

class Keyboard
{
    public const WHO = '👤 Кто дежурный?';

    public const SCHEDULE = '📅 График дежурств';

    public const ASSIGN = '✏️ Назначить дежурство';

    public const TRANSFER = '🔄 Передать дежурство';

    public const ACCEPT = '✅ Принять дежурство';

    /** Главное меню (reply-клавиатура). */
    public static function mainMenu(Employee $employee): array
    {
        $rows = [[self::WHO, self::SCHEDULE]];

        if ($employee->isAdmin()) {
            $rows[] = [self::ASSIGN];
        }

        $rows[] = [self::TRANSFER, self::ACCEPT];

        return [
            'keyboard' => array_map(fn ($row) => array_map(fn ($t) => ['text' => $t], $row), $rows),
            'resize_keyboard' => true,
            'is_persistent' => true,
        ];
    }

    public static function inline(array $rows): array
    {
        return ['inline_keyboard' => array_values(array_filter($rows))];
    }

    public static function button(string $text, string $data): array
    {
        return ['text' => $text, 'callback_data' => $data];
    }

    public static function cancel(): array
    {
        return self::button('✖️ Отмена', 'x');
    }

    public static function back(string $data): array
    {
        return self::button('⬅️ Назад', $data);
    }

    public static function noop(string $text): array
    {
        return self::button($text, 'noop');
    }
}
