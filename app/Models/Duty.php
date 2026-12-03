<?php

namespace App\Models;

use App\Support\RuDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Дата хранится строкой Y-m-d без часового пояса.
 *
 * @property int $id
 * @property string $date
 * @property int $employee_id
 * @property int|null $assigned_by
 */
class Duty extends Model
{
    protected $fillable = ['date', 'employee_id', 'assigned_by', 'reminder_sent_at', 'start_notified_at'];

    protected function casts(): array
    {
        return [
            'employee_id' => 'integer',
            'assigned_by' => 'integer',
            'reminder_sent_at' => 'datetime',
            'start_notified_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function transfers(): HasMany
    {
        return $this->hasMany(DutyTransfer::class);
    }

    public function day(): CarbonImmutable
    {
        return RuDate::parse((string) $this->date);
    }

    public function dateKey(): string
    {
        return substr((string) $this->date, 0, 10);
    }
}
