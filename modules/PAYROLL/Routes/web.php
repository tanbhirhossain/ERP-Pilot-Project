<?php

use Illuminate\Support\Facades\Route;
use Modules\PAYROLL\Http\Controllers\PayrollAdjustmentController;
use Modules\PAYROLL\Http\Controllers\PayrollBonusController;
use Modules\PAYROLL\Http\Controllers\PayrollCutlistController;
use Modules\PAYROLL\Http\Controllers\PayrollDashboardController;
use Modules\PAYROLL\Http\Controllers\PayrollBankAccountImportController;
use Modules\PAYROLL\Http\Controllers\PayrollFinanceController;
use Modules\PAYROLL\Http\Controllers\PayrollLoanController;
use Modules\PAYROLL\Http\Controllers\PayrollReopenController;
use Modules\PAYROLL\Http\Controllers\PayrollSalarySheetController;
use Modules\PAYROLL\Http\Controllers\PayrollSettingsController;
use Modules\PAYROLL\Http\Controllers\PayrollSettlementController;
use Modules\PAYROLL\Http\Controllers\PayrollSlipController;
use Modules\PAYROLL\Http\Controllers\ProvidentFundController;
use Modules\PAYROLL\Http\Controllers\SalaryIncrementController;
use Modules\PAYROLL\Http\Controllers\TaxConfigurationController;
use Modules\PAYROLL\Http\Middleware\EnsureCutlistReviewer;
use Modules\PAYROLL\Http\Middleware\EnsureLoanReviewer;
use Spatie\Permission\Middleware\PermissionMiddleware;

Route::middleware(['web', 'auth'])->prefix('payroll')->name('payroll.')->group(function (): void {
    Route::get('/', PayrollDashboardController::class)->middleware(PermissionMiddleware::class.':payroll.view')->name('dashboard');

    Route::get('salary-sheets', [PayrollSalarySheetController::class, 'index'])->middleware(PermissionMiddleware::class.':payroll.sheets.manage')->name('sheets.index');
    Route::get('salary-sheets/create', [PayrollSalarySheetController::class, 'create'])->middleware(PermissionMiddleware::class.':payroll.sheets.manage')->name('sheets.create');
    Route::post('salary-sheets', [PayrollSalarySheetController::class, 'store'])->middleware(PermissionMiddleware::class.':payroll.sheets.manage')->name('sheets.store');
    Route::post('salary-sheets/{salarySheet}/release', [PayrollSalarySheetController::class, 'release'])->middleware(PermissionMiddleware::class.':payroll.sheets.release')->name('sheets.release');
    // Literal segments before the {salarySheet} binding, or "departments" is read as an id.
    Route::get('salary-sheets/{salarySheet}/departments', [PayrollSalarySheetController::class, 'departments'])->middleware(PermissionMiddleware::class.':payroll.sheets.manage')->name('sheets.departments');
    Route::get('salary-sheets/{salarySheet}/release-check', [PayrollSalarySheetController::class, 'releaseCheck'])->middleware(PermissionMiddleware::class.':payroll.sheets.manage')->name('sheets.release-check');
    Route::get('salary-sheets/{salarySheet}', [PayrollSalarySheetController::class, 'show'])->middleware(PermissionMiddleware::class.':payroll.sheets.manage')->name('sheets.show');
    Route::get('cutlists', [PayrollCutlistController::class, 'index'])->middleware(EnsureCutlistReviewer::class)->name('cutlists.index');
    Route::post('cutlists/generate', [PayrollCutlistController::class, 'generate'])->middleware(PermissionMiddleware::class.':payroll.sheets.manage')->name('cutlists.generate');
    Route::get('cutlists/{cutlist}', [PayrollCutlistController::class, 'show'])->middleware(EnsureCutlistReviewer::class)->name('cutlists.show');
    Route::get('cutlists/{cutlist}/sign-off', [PayrollCutlistController::class, 'signOff'])->middleware(EnsureCutlistReviewer::class)->name('cutlists.sign-off');
    Route::post('cutlists/{cutlist}/approve', [PayrollCutlistController::class, 'approve'])->middleware(EnsureCutlistReviewer::class)->name('cutlists.approve');
    Route::post('cutlists/{cutlist}/reopen', [PayrollCutlistController::class, 'reopen'])->middleware(EnsureCutlistReviewer::class)->name('cutlists.reopen');
    Route::patch('cutlists/{cutlist}/items/{item}', [PayrollCutlistController::class, 'updateItem'])->middleware(EnsureCutlistReviewer::class)->name('cutlists.items.update');

    Route::get('slips/{slip}', [PayrollSlipController::class, 'show'])->middleware(PermissionMiddleware::class.':payroll.slips.view')->name('slips.show');
    Route::post('slips/{slip}/payment-status', [PayrollSlipController::class, 'setPaymentStatus'])->middleware(PermissionMiddleware::class.':payroll.slips.pay')->name('slips.payment-status');

    Route::get('increments', [SalaryIncrementController::class, 'index'])->middleware(PermissionMiddleware::class.':payroll.increments.manage')->name('increments.index');
    // Literal segment before any {increment} binding, or "eligible-count" is read as an id.
    Route::get('increments/eligible-count', [SalaryIncrementController::class, 'eligibleCount'])->middleware(PermissionMiddleware::class.':payroll.increments.manage')->name('increments.eligible-count');
    Route::get('increments/create', [SalaryIncrementController::class, 'create'])->middleware(PermissionMiddleware::class.':payroll.increments.manage')->name('increments.create');
    Route::post('increments', [SalaryIncrementController::class, 'store'])->middleware(PermissionMiddleware::class.':payroll.increments.manage')->name('increments.store');
    Route::post('increments/{increment}/approve', [SalaryIncrementController::class, 'approve'])->middleware(PermissionMiddleware::class.':payroll.increments.approve')->name('increments.approve');
    Route::post('increments/{increment}/reject', [SalaryIncrementController::class, 'reject'])->middleware(PermissionMiddleware::class.':payroll.increments.approve')->name('increments.reject');

    // Staff advances. Five screens, and the order below is not cosmetic: `loans/{loan}` is declared
    // last so that `register` and `schedule` remain reachable — a `{loan}` segment in front of them
    // would swallow both, and `whereNumber` alone does not help because route *order* is what wins.
    Route::get('loans', [PayrollLoanController::class, 'index'])->middleware(EnsureLoanReviewer::class)->name('loans.index');
    Route::get('loans/register', [PayrollLoanController::class, 'register'])->middleware(EnsureLoanReviewer::class)->name('loans.register');
    Route::get('loans/schedule', [PayrollLoanController::class, 'schedule'])->middleware(EnsureLoanReviewer::class)->name('loans.schedule');
    Route::get('loans/create', [PayrollLoanController::class, 'create'])->middleware(PermissionMiddleware::class.':payroll.loans.manage')->name('loans.create');
    Route::post('loans', [PayrollLoanController::class, 'store'])->middleware(PermissionMiddleware::class.':payroll.loans.manage')->name('loans.store');
    Route::post('loans/allocate-installments', [PayrollLoanController::class, 'allocateInstallments'])->middleware(PermissionMiddleware::class.':payroll.loans.manage')->name('loans.allocate-installments');
    Route::post('loans/allocate-monthly', [PayrollLoanController::class, 'allocateMonthly'])->middleware(PermissionMiddleware::class.':payroll.loans.manage')->name('loans.allocate-monthly');
    Route::post('loans/post-ledger', [PayrollLoanController::class, 'postLedger'])->middleware([PermissionMiddleware::class.':payroll.loans.manage', 'throttle:payroll-bulk-write'])->name('loans.post-ledger');
    Route::post('loans/{loan}/approve', [PayrollLoanController::class, 'approve'])->middleware(PermissionMiddleware::class.':payroll.loans.approve')->name('loans.approve');
    Route::post('loans/{loan}/reject', [PayrollLoanController::class, 'reject'])->middleware(PermissionMiddleware::class.':payroll.loans.approve')->name('loans.reject');
    Route::get('loans/{loan}', [PayrollLoanController::class, 'show'])->middleware(EnsureLoanReviewer::class)->whereNumber('loan')->name('loans.show');

    // Provident fund. The fund is a liability with its own lifecycle (allocate -> accrue -> settle ->
    // withdraw), so it gets its own module rather than three buttons on one page. Every POST that
    // moves money or writes many rows is throttled like the rest of the module's bulk writes.
    Route::get('provident-fund', [ProvidentFundController::class, 'dashboard'])->middleware(PermissionMiddleware::class.':payroll.pf.view')->name('pf.dashboard');
    Route::get('provident-fund/contributions', [ProvidentFundController::class, 'index'])->middleware(PermissionMiddleware::class.':payroll.pf.view')->name('pf.index');
    Route::get('provident-fund/members', [ProvidentFundController::class, 'members'])->middleware(PermissionMiddleware::class.':payroll.pf.view')->name('pf.members');
    Route::post('provident-fund/allocate', [ProvidentFundController::class, 'allocate'])->middleware(PermissionMiddleware::class.':payroll.pf.manage')->middleware('throttle:payroll-bulk-write')->name('pf.allocate');
    Route::post('provident-fund/policies', [ProvidentFundController::class, 'storePolicy'])->middleware(PermissionMiddleware::class.':payroll.pf.manage')->name('pf.policies.store');
    Route::post('provident-fund/accrue', [ProvidentFundController::class, 'accrue'])->middleware(PermissionMiddleware::class.':payroll.pf.manage')->middleware('throttle:payroll-bulk-write')->name('pf.accrue');
    Route::post('provident-fund/backfill', [ProvidentFundController::class, 'backfill'])->middleware(PermissionMiddleware::class.':payroll.pf.manage')->middleware('throttle:payroll-bulk-write')->name('pf.backfill');
    Route::post('provident-fund/settle', [ProvidentFundController::class, 'settle'])->middleware(PermissionMiddleware::class.':payroll.pf.manage')->name('pf.settle');
    Route::post('provident-fund/withdrawals', [ProvidentFundController::class, 'requestWithdrawal'])->middleware(PermissionMiddleware::class.':payroll.pf.manage')->name('pf.withdrawals.store');
    Route::post('provident-fund/withdrawals/decide', [ProvidentFundController::class, 'decideWithdrawal'])->middleware(PermissionMiddleware::class.':payroll.pf.manage')->name('pf.withdrawals.decide');
    Route::get('provident-fund/withdrawals', [ProvidentFundController::class, 'withdrawals'])->middleware(PermissionMiddleware::class.':payroll.pf.view')->name('pf.withdrawals.index');
    // The account statement must be declared after every literal path above, or `{account}` swallows
    // 'withdrawals', 'members' and 'contributions' — `whereNumber` narrows it but route order is what
    // actually decides, so it stays last.
    Route::get('provident-fund/{account}', [ProvidentFundController::class, 'show'])->whereNumber('account')->middleware(PermissionMiddleware::class.':payroll.pf.view')->name('pf.show');

    Route::get('tax', [TaxConfigurationController::class, 'index'])->middleware(PermissionMiddleware::class.':payroll.tax.manage')->name('tax.index');
    Route::put('tax', [TaxConfigurationController::class, 'update'])->middleware(PermissionMiddleware::class.':payroll.tax.manage')->name('tax.update');
    Route::post('tax/employee-profiles', [TaxConfigurationController::class, 'storeProfile'])->middleware(PermissionMiddleware::class.':payroll.tax.manage')->name('tax.profiles.store');

    Route::get('adjustments', [PayrollAdjustmentController::class, 'index'])->middleware(PermissionMiddleware::class.':payroll.adjustments.manage')->name('adjustments.index');
    Route::post('adjustments', [PayrollAdjustmentController::class, 'store'])->middleware(PermissionMiddleware::class.':payroll.adjustments.manage')->name('adjustments.store');
    Route::put('adjustments/{kind}/{id}', [PayrollAdjustmentController::class, 'update'])->middleware(PermissionMiddleware::class.':payroll.adjustments.manage')->name('adjustments.update');
    Route::delete('adjustments/{kind}/{id}', [PayrollAdjustmentController::class, 'destroy'])->middleware(PermissionMiddleware::class.':payroll.adjustments.manage')->name('adjustments.destroy');

    Route::get('settings', [PayrollSettingsController::class, 'index'])->middleware(PermissionMiddleware::class.':payroll.settings.manage')->name('settings.index');
    Route::put('settings', [PayrollSettingsController::class, 'update'])->middleware(PermissionMiddleware::class.':payroll.settings.manage')->name('settings.update');

    Route::get('bonuses', [PayrollBonusController::class, 'index'])->middleware(PermissionMiddleware::class.':payroll.bonus.manage')->name('bonuses.index');
    Route::post('bonuses/policies', [PayrollBonusController::class, 'storePolicy'])->middleware(PermissionMiddleware::class.':payroll.bonus.manage')->name('bonuses.policies.store');
    Route::put('bonuses/policies/{policy}', [PayrollBonusController::class, 'updatePolicy'])->middleware(PermissionMiddleware::class.':payroll.bonus.manage')->name('bonuses.policies.update');
    Route::delete('bonuses/policies/{policy}', [PayrollBonusController::class, 'destroyPolicy'])->middleware(PermissionMiddleware::class.':payroll.bonus.manage')->name('bonuses.policies.destroy');
    Route::delete('bonuses/{run}', [PayrollBonusController::class, 'destroyRun'])->middleware(PermissionMiddleware::class.':payroll.bonus.manage')->name('bonuses.destroy');
    Route::post('bonuses/{run}/release', [PayrollBonusController::class, 'release'])->middleware(PermissionMiddleware::class.':payroll.bonus.manage')->name('bonuses.release');
    Route::post('bonuses/generate', [PayrollBonusController::class, 'generate'])->middleware(PermissionMiddleware::class.':payroll.bonus.manage')->name('bonuses.generate');

    Route::get('settlements', [PayrollSettlementController::class, 'index'])->middleware(PermissionMiddleware::class.':payroll.settlements.manage')->name('settlements.index');
    Route::get('settlements/create', [PayrollSettlementController::class, 'create'])->middleware(PermissionMiddleware::class.':payroll.settlements.manage')->name('settlements.create');
    Route::post('settlements', [PayrollSettlementController::class, 'store'])->middleware(PermissionMiddleware::class.':payroll.settlements.manage')->name('settlements.store');
    Route::post('settlements/gratuity-policies', [PayrollSettlementController::class, 'storeGratuityPolicy'])->middleware(PermissionMiddleware::class.':payroll.settlements.manage')->name('settlements.gratuity-policies.store');
    Route::post('settlements/{settlement}/approve', [PayrollSettlementController::class, 'approve'])->middleware(PermissionMiddleware::class.':payroll.settlements.approve')->name('settlements.approve');
    Route::post('settlements/{settlement}/paid', [PayrollSettlementController::class, 'paid'])->middleware(PermissionMiddleware::class.':payroll.settlements.manage')->name('settlements.paid');

    // ── Finance Bridge (ACCOUNTS posting + BEFTN) ───────────────────────
    Route::get('finance/sheets/{salarySheet}', [PayrollFinanceController::class, 'showSheetFinance'])->middleware(PermissionMiddleware::class.':payroll.finance.view')->name('finance.sheets.show');
    Route::post('finance/sheets/{salarySheet}/post-accrual', [PayrollFinanceController::class, 'postAccrual'])->middleware(PermissionMiddleware::class.':payroll.finance.post')->name('finance.sheets.post-accrual');
    Route::post('finance/posts/{post}/void', [PayrollFinanceController::class, 'voidPosting'])->middleware(PermissionMiddleware::class.':payroll.finance.void')->name('finance.posts.void');
    Route::get('finance/journals', function () {
        return redirect()->route('payroll.sheets.index');
    })->name('finance.journals'); // placeholder, full journals via ACCOUNTS

    // Bank accounts, imported from the staff spreadsheet that already holds them.
    Route::get('bank-accounts', [PayrollBankAccountImportController::class, 'index'])->middleware(PermissionMiddleware::class.':payroll.settings.manage')->name('bank-accounts.index');
    Route::post('bank-accounts/preview', [PayrollBankAccountImportController::class, 'preview'])->middleware(PermissionMiddleware::class.':payroll.settings.manage')->name('bank-accounts.preview');
    Route::post('bank-accounts/apply', [PayrollBankAccountImportController::class, 'apply'])->middleware(PermissionMiddleware::class.':payroll.settings.manage')->name('bank-accounts.apply');

    Route::get('bank-advices', [PayrollFinanceController::class, 'indexAdvices'])->middleware(PermissionMiddleware::class.':payroll.bank-advices.view')->name('bank-advices.index');
    Route::post('bank-advices/generate/{salarySheet}', [PayrollFinanceController::class, 'generateAdvice'])->middleware(PermissionMiddleware::class.':payroll.bank-advices.manage')->name('bank-advices.generate');
    Route::get('bank-advices/{advice}', [PayrollFinanceController::class, 'showAdvice'])->middleware(PermissionMiddleware::class.':payroll.bank-advices.view')->name('bank-advices.show');
    Route::get('bank-advices/{advice}/download', [PayrollFinanceController::class, 'downloadAdvice'])->middleware(PermissionMiddleware::class.':payroll.bank-advices.view')->name('bank-advices.download');
    Route::post('bank-advices/{advice}/confirm', [PayrollFinanceController::class, 'confirmAdvice'])->middleware(PermissionMiddleware::class.':payroll.bank-advices.manage')->name('bank-advices.confirm');
    Route::post('bank-advices/{advice}/paid', [PayrollFinanceController::class, 'markAdvicePaid'])->middleware(PermissionMiddleware::class.':payroll.bank-advices.manage')->name('bank-advices.paid');

    // ── Payroll Reopen (Finance reverses JV) ───────────────────────
    Route::get('reopens', [PayrollReopenController::class, 'index'])->middleware(PermissionMiddleware::class.':payroll.finance.view')->name('reopens.index');
    Route::post('reopens/request/{salarySheet}', [PayrollReopenController::class, 'request'])->middleware(PermissionMiddleware::class.':payroll.finance.post')->name('reopens.request');
    Route::post('reopens/{reopen}/approve', [PayrollReopenController::class, 'approve'])->middleware(PermissionMiddleware::class.':payroll.finance.void')->name('reopens.approve');
});
