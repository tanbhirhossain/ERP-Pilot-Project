<?php

namespace Modules\INVENTORY\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Modules\INVENTORY\Models\Location;
use Modules\INVENTORY\Models\Warehouse;
use Modules\INVENTORY\Requests\StoreLocationRequest;
use Modules\INVENTORY\Services\LocationService;

// SQA-072 — locations are managed inline on the warehouse Show card, so there are no
// index/create/edit pages: store + update + destroy only, always back to the warehouse.
class LocationController extends Controller
{
    public function __construct(private readonly LocationService $svc) {}

    public function store(StoreLocationRequest $r, Warehouse $warehouse): RedirectResponse
    {
        $loc = $this->svc->create($warehouse, $r->validated());

        return redirect()->route('inventory.warehouses.show', $warehouse->id)->with('success', "Location {$loc->code} added to {$warehouse->code}.");
    }

    public function update(StoreLocationRequest $r, Location $location): RedirectResponse
    {
        $this->svc->update($location, $r->validated());

        return redirect()->route('inventory.warehouses.show', $location->warehouse_id)->with('success', "Location {$location->code} updated.");
    }

    public function destroy(Location $location): RedirectResponse
    {
        try {
            $this->svc->delete($location);

            return redirect()->route('inventory.warehouses.show', $location->warehouse_id)->with('success', "Location {$location->code} deleted.");
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }
    }
}
