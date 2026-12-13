<?php

namespace Modules\INVENTORY\Services;

use Illuminate\Support\Facades\DB;
use Modules\INVENTORY\Models\Location;
use Modules\INVENTORY\Models\Warehouse;

// SQA-072 — the locations table + model existed with no writer: the warehouse Show card
// dead-ended at "No locations — add bins/shelves" and stock location_id could never be set.
class LocationService
{
    public function create(Warehouse $warehouse, array $data): Location
    {
        $data['warehouse_id'] = $warehouse->id;
        $data['is_active'] = (bool) ($data['is_active'] ?? true);

        return Location::create($data);
    }

    public function update(Location $location, array $data): Location
    {
        if (array_key_exists('is_active', $data)) {
            $data['is_active'] = (bool) $data['is_active'];
        }
        unset($data['warehouse_id']);

        $location->update($data);

        return $location->fresh();
    }

    public function delete(Location $location): void
    {
        // Stock sitting on a bin must survive the bin's removal: refuse while any stock
        // row points at it rather than orphaning quantities to nowhere.
        if (DB::table('inventory_stocks')->where('location_id', $location->id)->exists()) {
            throw new \DomainException("Location {$location->code} still holds stock — move it out before deleting the bin.");
        }
        if ($location->children()->exists()) {
            throw new \DomainException("Location {$location->code} still has sub-locations — delete those first.");
        }

        $location->delete();
    }
}
