<?php

namespace Modules\INVENTORY\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// SQA-072 — locations (bins/shelves) had a table + model but no way to add one. One request
// serves store (nested under the warehouse) and update (location carries its warehouse).
class StoreLocationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $warehouseId = $this->route('warehouse')?->id ?? $this->route('location')?->warehouse_id;

        return [
            'name' => ['required', 'string', 'max:255'],
            // Codes repeat across warehouses (every site has an A-01) but must not collide
            // within one; trashed rows don't squat.
            'code' => ['required', 'string', 'max:30', Rule::unique('inventory_locations', 'code')->where('warehouse_id', $warehouseId)->whereNull('deleted_at')->ignore($this->route('location')?->id)],
            // Same vocabulary StoreWarehouseRequest already blesses for nested locations.
            'type' => ['required', Rule::in(['receiving', 'storage', 'packing', 'shipping', 'qc', 'return', 'other'])],
            'parent_id' => ['nullable', 'exists:inventory_locations,id'],
            'aisle' => ['nullable', 'string', 'max:50'],
            'rack' => ['nullable', 'string', 'max:50'],
            'shelf' => ['nullable', 'string', 'max:50'],
            'bin' => ['nullable', 'string', 'max:50'],
            'capacity' => ['nullable', 'numeric', 'min:0'],
            'capacity_uom' => ['nullable', 'string', 'max:20'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
