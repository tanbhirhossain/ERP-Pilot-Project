<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\CORE\Models\User;
use Modules\HRM\Models\Department;
use Modules\HRM\Models\Designation;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

test('view-only HR users cannot open write forms or submit changes', function () {
    foreach (['hrm.departments.view', 'hrm.departments.manage', 'hrm.designations.view', 'hrm.designations.manage'] as $name) {
        Permission::findOrCreate($name, 'web');
    }
    $viewer = User::factory()->create();
    $viewer->givePermissionTo(['hrm.departments.view', 'hrm.designations.view']);
    $dept = Department::factory()->create();
    $designation = Designation::factory()->create();
    $this->actingAs($viewer);
    $this->get(route('hrm.departments.index'))->assertOk();
    $this->get(route('hrm.designations.index'))->assertOk();
    $this->get(route('hrm.departments.create'))->assertForbidden();
    $this->get(route('hrm.designations.create'))->assertForbidden();
    $this->get(route('hrm.departments.edit', $dept))->assertForbidden();
    $this->get(route('hrm.designations.edit', $designation))->assertForbidden();
    $this->post(route('hrm.departments.store'), ['name' => 'Denied'])->assertForbidden();
    $this->post(route('hrm.designations.store'), ['name' => 'Denied'])->assertForbidden();
});

test('HR managers with manage permission can open the write forms', function () {
    foreach (['hrm.departments.view', 'hrm.departments.manage', 'hrm.designations.view', 'hrm.designations.manage'] as $name) {
        Permission::findOrCreate($name, 'web');
    }
    $manager = User::factory()->create();
    $manager->givePermissionTo(['hrm.departments.view', 'hrm.departments.manage', 'hrm.designations.view', 'hrm.designations.manage']);
    $dept = Department::factory()->create();
    $designation = Designation::factory()->create();
    $this->actingAs($manager);
    $this->get(route('hrm.departments.create'))->assertOk();
    $this->get(route('hrm.designations.create'))->assertOk();
    $this->get(route('hrm.departments.edit', $dept))->assertOk();
    $this->get(route('hrm.designations.edit', $designation))->assertOk();
});
