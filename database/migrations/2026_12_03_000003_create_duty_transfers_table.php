<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('duty_transfers', function (Blueprint $table) {
            $table->id();
            // При отмене дежурства история передач сохраняется (duty_id обнуляется).
            $table->foreignId('duty_id')->nullable()->constrained('duties')->nullOnDelete();
            $table->date('duty_date');
            $table->foreignId('from_employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('to_employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('status', 20)->default('pending')->index();
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->index(['duty_id', 'status']);
            $table->index(['to_employee_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('duty_transfers');
    }
};
