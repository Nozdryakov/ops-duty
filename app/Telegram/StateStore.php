<?php

namespace App\Telegram;

use Illuminate\Support\Facades\Cache;

/**
 * Временное состояние многошаговых диалогов (например, выбранные даты).
 */
class StateStore
{
    private const TTL = 3600;

    public function get(int $employeeId, string $flow): ?array
    {
        return Cache::get($this->key($employeeId, $flow));
    }

    public function put(int $employeeId, string $flow, array $state): void
    {
        Cache::put($this->key($employeeId, $flow), $state, self::TTL);
    }

    public function forget(int $employeeId, string $flow): void
    {
        Cache::forget($this->key($employeeId, $flow));
    }

    private function key(int $employeeId, string $flow): string
    {
        return "telegram:state:{$flow}:{$employeeId}";
    }
}
