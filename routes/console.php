<?php

use Illuminate\Support\Facades\Schedule;

// Напоминания о завтрашнем дежурстве и уведомления о начале дежурства.
// Время и часовой пояс задаются в config/duty.php (DUTY_* в .env).
Schedule::command('duty:notify')
    ->everyMinute()
    ->withoutOverlapping();
