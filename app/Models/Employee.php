<?php

namespace App\Models;

use App\Enums\EmployeeRole;
use Database\Factories\EmployeeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $telegram_id
 * @property string $name
 * @property string|null $username
 * @property EmployeeRole $role
 * @property bool $is_active
 */
class Employee extends Model
{
    /** @use HasFactory<EmployeeFactory> */
    use HasFactory;

    protected $fillable = ['telegram_id', 'name', 'username', 'role', 'is_active'];

    protected function casts(): array
    {
        return [
            'telegram_id' => 'integer',
            'role' => EmployeeRole::class,
            'is_active' => 'boolean',
        ];
    }

    public function duties(): HasMany
    {
        return $this->hasMany(Duty::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** Временное имя для сотрудника, добавленного без имени. */
    public static function placeholderName(int $telegramId): string
    {
        return "Сотрудник {$telegramId}";
    }

    public function hasPlaceholderName(): bool
    {
        return $this->name === self::placeholderName($this->telegram_id);
    }

    public function isAdmin(): bool
    {
        return $this->role === EmployeeRole::Admin;
    }

    public function usernameLabel(): string
    {
        return $this->username ? '@'.$this->username : 'username не указан';
    }

    /** Имя и username для вывода в сообщениях (HTML-экранировано). */
    public function displayName(): string
    {
        $name = e($this->name);

        return $this->username ? "{$name} (@".e($this->username).')' : $name;
    }
}
