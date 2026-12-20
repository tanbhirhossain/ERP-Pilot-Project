<?php

use Illuminate\Support\Facades\Route;
use Modules\HRM\Http\Controllers\AttendanceDebugController;
use Spatie\Permission\Middleware\PermissionMiddleware;

/*
|--------------------------------------------------------------------------
| Entry routes
|--------------------------------------------------------------------------
|
| The admin application lives inside the CORE module (premium dashboard,
| tree sidebar with ACL menu, audit trail). Both starter-kit entry points
| forward into it, so a fresh login lands straight on the real dashboard
| instead of the kit's placeholder pages.
|
*/

/*
| The landing must match the user's access: /core needs the dashboard.view
| permission, so sending everyone there bounced every employee into a 403
| modal right after login. Staff without it start at their My HR dashboard
| instead (which renders a NotLinked notice when no employee record exists).
*/
Route::get('/', function () {
    if (! auth()->check()) {
        return redirect()->route('login');
    }

    return auth()->user()->can('dashboard.view')
        ? redirect()->route('core.dashboard')
        : redirect()->route('hrm.my.dashboard');
})->name('home');

Route::get('dashboard', function () {
    return auth()->user()->can('dashboard.view')
        ? redirect()->route('core.dashboard')
        : redirect()->route('hrm.my.dashboard');
})->middleware(['auth', 'verified'])->name('dashboard');

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';

/*
|--------------------------------------------------------------------------
| Attendance diagnostics
|--------------------------------------------------------------------------
|
| Registered only outside production and only for holders of the HRM
| attendance permission. These endpoints expose raw punch data and can
| rebuild attendance rows, so they must never be reachable by an anonymous
| visitor or by an ordinary authenticated user.
|
*/
if (! app()->environment('production')) {
    Route::middleware(['web', 'auth'])
        ->prefix('hrm')
        ->name('hrm.')
        ->group(function (): void {
            Route::get('debug/attendance-orphans', [AttendanceDebugController::class, 'orphanStats'])
                ->middleware(PermissionMiddleware::class.':hrm.attendance.manage')
                ->name('debug.orphans');

            Route::post('debug/attendance-orphans/reprocess', [AttendanceDebugController::class, 'reprocessOrphans'])
                ->middleware(PermissionMiddleware::class.':hrm.attendance.manage')
                ->name('debug.reprocess');
        });
}
