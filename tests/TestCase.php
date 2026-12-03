<?php

namespace Tests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'duty.timezone' => 'Europe/Moscow',
            'duty.reminder_time' => '18:00',
            'duty.start_time' => '09:00',
            'duty.telegram.token' => 'test-token',
        ]);

        // Среда, 10:00 по Москве.
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'Europe/Moscow'));
    }
}
