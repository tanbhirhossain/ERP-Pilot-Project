<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

test('the database queue does not redeliver a still-running long job at the old 400-second boundary', function () {
    $this->travelTo(now()->startOfSecond());
    DB::table('jobs')->insert([
        'queue' => 'reservation-probe',
        'payload' => json_encode(['uuid' => 'reservation-probe', 'displayName' => 'Reservation probe', 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'data' => []], JSON_THROW_ON_ERROR),
        'attempts' => 1,
        'reserved_at' => now()->subSeconds(600)->timestamp,
        'available_at' => now()->subSeconds(1200)->timestamp,
        'created_at' => now()->subSeconds(1200)->timestamp,
    ]);
    expect(Queue::connection('database')->pop('reservation-probe'))->toBeNull();
    $this->travel((int) config('queue.connections.database.retry_after') + 1)->seconds();
    expect(Queue::connection('database')->pop('reservation-probe'))->not->toBeNull();
});

test('the actual database reservation window exceeds the longest declared job timeout', function () {
    expect((int) config('queue.connections.database.retry_after'))->toBeGreaterThanOrEqual(1860);
});
