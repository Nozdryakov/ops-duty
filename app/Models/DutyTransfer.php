<?php

namespace App\Models;

use App\Enums\TransferStatus;
use App\Support\RuDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int|null $duty_id
 * @property string $duty_date
 * @property int $from_employee_id
 * @property int $to_employee_id
 * @property TransferStatus $status
 */
class DutyTransfer extends Model
{
    protected $fillable = ['duty_id', 'duty_date', 'from_employee_id', 'to_employee_id', 'status', 'responded_at'];

    protected function casts(): array
    {
        return [
            'duty_id' => 'integer',
            'from_employee_id' => 'integer',
            'to_employee_id' => 'integer',
            'status' => TransferStatus::class,
            'responded_at' => 'datetime',
        ];
    }

    public function duty(): BelongsTo
    {
        return $this->belongsTo(Duty::class);
    }

    public function fromEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'from_employee_id');
    }

    public function toEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'to_employee_id');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', TransferStatus::Pending->value);
    }

    public function day(): CarbonImmutable
    {
        return RuDate::parse((string) $this->duty_date);
    }
}
