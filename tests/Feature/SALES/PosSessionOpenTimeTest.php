<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\CORE\Database\Seeders\SuperAdminSeeder;
use Modules\CORE\Models\User;
use Modules\INVENTORY\Models\Warehouse;
use Modules\SALES\Repositories\PosRepository;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(SuperAdminSeeder::class);
    $this->actingAs(User::first());
});

it('stamps opened_at in app time rather than the database default', function () {
    // The migration's useCurrent() writes SQLite's CURRENT_TIMESTAMP (UTC). closed_at is set
    // from PHP in Asia/Dhaka, so a session opened 12:02 and closed 18:03 looked six hours long
    // and reported on the wrong business day.
    $repo = app(PosRepository::class);
    $warehouse = Warehouse::factory()->create();

    $before = now();
    $session = $repo->openSession(['warehouse_id' => $warehouse->id, 'opening_cash' => 0]);
    $after = now();

    expect($session->opened_at)->not->toBeNull();
    expect($session->opened_at->timestamp)->toBeGreaterThanOrEqual($before->timestamp);
    expect($session->opened_at->timestamp)->toBeLessThanOrEqual($after->timestamp);
});

it('stores opened_at close to closed_at for a session opened and closed back to back', function () {
    $repo = app(PosRepository::class);
    $warehouse = Warehouse::factory()->create();

    $session = $repo->openSession(['warehouse_id' => $warehouse->id, 'opening_cash' => 0]);
    $closed = $repo->closeSession($session, ['closing_cash' => 0]);

    // Without the fix this delta sits near six hours (UTC vs Asia/Dhaka).
    expect(abs($closed->closed_at->timestamp - $closed->opened_at->timestamp))->toBeLessThan(120);
});
