<?php

use Illuminate\Support\Facades\Route;
use Modules\PURCHASE\Http\Controllers\GoodsReceiptController;
use Modules\PURCHASE\Http\Controllers\LandedCostController;
use Modules\PURCHASE\Http\Controllers\OptionsController;
use Modules\PURCHASE\Http\Controllers\PurchaseOrderController;
use Modules\PURCHASE\Http\Controllers\PurchaseRequisitionController;
use Modules\PURCHASE\Http\Controllers\PurchaseReturnController;
use Modules\PURCHASE\Http\Controllers\PurchaseRfqController;
use Modules\PURCHASE\Http\Controllers\VendorBillController;
use Spatie\Permission\Middleware\PermissionMiddleware;

Route::middleware(['web', 'auth'])->prefix('purchase')->name('purchase.')->group(function (): void {
    // Typeahead source for the pickers. Authorised per type inside the
    // controller, so a single route can serve receipts/orders/bills without
    // exposing a document the caller may not read.
    Route::get('api/options/{type}', OptionsController::class)
        ->where('type', '[a-z\-]+')
        ->name('api.options');

    // Orders
    Route::get('orders', [PurchaseOrderController::class, 'index'])->middleware(PermissionMiddleware::class.':purchase.orders.view')->name('orders.index');
    Route::get('orders/create', [PurchaseOrderController::class, 'create'])->middleware(PermissionMiddleware::class.':purchase.orders.manage')->name('orders.create');
    Route::post('orders', [PurchaseOrderController::class, 'store'])->middleware(PermissionMiddleware::class.':purchase.orders.manage')->name('orders.store');
    Route::get('orders/{order}', [PurchaseOrderController::class, 'show'])->middleware(PermissionMiddleware::class.':purchase.orders.view')->name('orders.show');
    Route::get('orders/{order}/edit', [PurchaseOrderController::class, 'edit'])->middleware(PermissionMiddleware::class.':purchase.orders.manage')->name('orders.edit');
    Route::put('orders/{order}', [PurchaseOrderController::class, 'update'])->middleware(PermissionMiddleware::class.':purchase.orders.manage')->name('orders.update');
    Route::delete('orders/{order}', [PurchaseOrderController::class, 'destroy'])->middleware(PermissionMiddleware::class.':purchase.orders.manage')->name('orders.destroy');
    Route::post('orders/{order}/confirm', [PurchaseOrderController::class, 'confirm'])->middleware(PermissionMiddleware::class.':purchase.orders.confirm')->name('orders.confirm');
    Route::post('orders/{order}/approve', [PurchaseOrderController::class, 'approve'])->middleware(PermissionMiddleware::class.':purchase.orders.approve')->name('orders.approve');
    Route::post('orders/{order}/send', [PurchaseOrderController::class, 'send'])->middleware(PermissionMiddleware::class.':purchase.orders.manage')->name('orders.send');
    Route::post('orders/{order}/cancel', [PurchaseOrderController::class, 'cancel'])->middleware(PermissionMiddleware::class.':purchase.orders.manage')->name('orders.cancel');

    // GRN
    Route::get('receipts', [GoodsReceiptController::class, 'index'])->middleware(PermissionMiddleware::class.':purchase.receipts.view')->name('receipts.index');
    Route::get('receipts/create', [GoodsReceiptController::class, 'create'])->middleware(PermissionMiddleware::class.':purchase.receipts.manage')->name('receipts.create');
    Route::post('receipts', [GoodsReceiptController::class, 'store'])->middleware(PermissionMiddleware::class.':purchase.receipts.manage')->name('receipts.store');
    Route::get('receipts/{receipt}', [GoodsReceiptController::class, 'show'])->middleware(PermissionMiddleware::class.':purchase.receipts.view')->name('receipts.show');
    Route::get('receipts/{receipt}/edit', [GoodsReceiptController::class, 'edit'])->middleware(PermissionMiddleware::class.':purchase.receipts.manage')->name('receipts.edit');
    Route::put('receipts/{receipt}', [GoodsReceiptController::class, 'update'])->middleware(PermissionMiddleware::class.':purchase.receipts.manage')->name('receipts.update');
    Route::delete('receipts/{receipt}', [GoodsReceiptController::class, 'destroy'])->middleware(PermissionMiddleware::class.':purchase.receipts.manage')->name('receipts.destroy');
    Route::post('receipts/{receipt}/post', [GoodsReceiptController::class, 'post'])->middleware(PermissionMiddleware::class.':purchase.receipts.post')->name('receipts.post');
    Route::post('receipts/{receipt}/void', [GoodsReceiptController::class, 'void'])->middleware(PermissionMiddleware::class.':purchase.receipts.void')->name('receipts.void');

    // Bills
    Route::get('bills', [VendorBillController::class, 'index'])->middleware(PermissionMiddleware::class.':purchase.bills.view')->name('bills.index');
    Route::get('bills/create', [VendorBillController::class, 'create'])->middleware(PermissionMiddleware::class.':purchase.bills.manage')->name('bills.create');
    // Before `bills/{bill}`: otherwise "create-asset" binds as a bill id and 404s on model binding.
    Route::get('bills/create-asset', [VendorBillController::class, 'createAsset'])->middleware(PermissionMiddleware::class.':purchase.bills.manage')->name('bills.create_asset');
    Route::post('bills', [VendorBillController::class, 'store'])->middleware(PermissionMiddleware::class.':purchase.bills.manage')->name('bills.store');
    Route::get('bills/{bill}', [VendorBillController::class, 'show'])->middleware(PermissionMiddleware::class.':purchase.bills.view')->name('bills.show');
    Route::get('bills/{bill}/edit', [VendorBillController::class, 'edit'])->middleware(PermissionMiddleware::class.':purchase.bills.manage')->name('bills.edit');
    Route::put('bills/{bill}', [VendorBillController::class, 'update'])->middleware(PermissionMiddleware::class.':purchase.bills.manage')->name('bills.update');
    Route::delete('bills/{bill}', [VendorBillController::class, 'destroy'])->middleware(PermissionMiddleware::class.':purchase.bills.manage')->name('bills.destroy');
    Route::post('bills/{bill}/post', [VendorBillController::class, 'post'])->middleware(PermissionMiddleware::class.':purchase.bills.post')->name('bills.post');
    Route::post('bills/{bill}/void', [VendorBillController::class, 'void'])->middleware(PermissionMiddleware::class.':purchase.bills.void')->name('bills.void');
    Route::post('bills/{bill}/pay', [VendorBillController::class, 'pay'])->middleware(PermissionMiddleware::class.':purchase.payments.manage')->name('bills.pay');
    Route::post('bills/payments/{payment}/void', [VendorBillController::class, 'voidPayment'])->middleware(PermissionMiddleware::class.':purchase.payments.manage')->name('bills.payments.void');

    // Returns (Purchase Return / Debit Note)
    Route::get('returns', [PurchaseReturnController::class, 'index'])->middleware(PermissionMiddleware::class.':purchase.returns.view')->name('returns.index');
    Route::get('returns/create', [PurchaseReturnController::class, 'create'])->middleware(PermissionMiddleware::class.':purchase.returns.manage')->name('returns.create');
    Route::post('returns', [PurchaseReturnController::class, 'store'])->middleware(PermissionMiddleware::class.':purchase.returns.manage')->name('returns.store');
    Route::get('returns/{return}', [PurchaseReturnController::class, 'show'])->middleware(PermissionMiddleware::class.':purchase.returns.view')->name('returns.show');
    Route::get('returns/{return}/edit', [PurchaseReturnController::class, 'edit'])->middleware(PermissionMiddleware::class.':purchase.returns.manage')->name('returns.edit');
    Route::put('returns/{return}', [PurchaseReturnController::class, 'update'])->middleware(PermissionMiddleware::class.':purchase.returns.manage')->name('returns.update');
    Route::delete('returns/{return}', [PurchaseReturnController::class, 'destroy'])->middleware(PermissionMiddleware::class.':purchase.returns.manage')->name('returns.destroy');
    Route::post('returns/{return}/post', [PurchaseReturnController::class, 'post'])->middleware(PermissionMiddleware::class.':purchase.returns.post')->name('returns.post');
Route::post('returns/{return}/void', [PurchaseReturnController::class, 'void'])->middleware(PermissionMiddleware::class.':purchase.returns.post')->name('returns.void'); // SQA-070 — no returns.void grant exists; whoever could post can un-post

    // Landed Costs (Freight/Customs allocation)
    Route::get('landed-costs', [LandedCostController::class, 'index'])->middleware(PermissionMiddleware::class.':purchase.landed.view')->name('landed-costs.index');
    Route::get('landed-costs/create', [LandedCostController::class, 'create'])->middleware(PermissionMiddleware::class.':purchase.landed.manage')->name('landed-costs.create');
    Route::post('landed-costs', [LandedCostController::class, 'store'])->middleware(PermissionMiddleware::class.':purchase.landed.manage')->name('landed-costs.store');
    Route::get('landed-costs/{landedCost}', [LandedCostController::class, 'show'])->middleware(PermissionMiddleware::class.':purchase.landed.view')->name('landed-costs.show');
    Route::post('landed-costs/{landedCost}/allocate', [LandedCostController::class, 'post'])->middleware(PermissionMiddleware::class.':purchase.landed.manage')->name('landed-costs.allocate');
    Route::post('landed-costs/{landedCost}/cancel', [LandedCostController::class, 'cancel'])->middleware(PermissionMiddleware::class.':purchase.landed.manage')->name('landed-costs.cancel');

    // ── F18 · Requisitions (ask) ────────────────────────────────────────────────────────────────
    // A requisition never posts anything, so its routes never touch a posting grant: raise it (manage),
    // read it (view), decide on it (approve). `request-quotes` sits under the RFQ grant because it opens
    // a round rather than answering one.
    Route::get('requisitions', [PurchaseRequisitionController::class, 'index'])->middleware(PermissionMiddleware::class.':purchase.requisitions.view')->name('requisitions.index');
    Route::get('requisitions/create', [PurchaseRequisitionController::class, 'create'])->middleware(PermissionMiddleware::class.':purchase.requisitions.manage')->name('requisitions.create');
    Route::post('requisitions', [PurchaseRequisitionController::class, 'store'])->middleware(PermissionMiddleware::class.':purchase.requisitions.manage')->name('requisitions.store');
    Route::get('requisitions/{requisition}', [PurchaseRequisitionController::class, 'show'])->middleware(PermissionMiddleware::class.':purchase.requisitions.view')->name('requisitions.show');
    Route::get('requisitions/{requisition}/edit', [PurchaseRequisitionController::class, 'edit'])->middleware(PermissionMiddleware::class.':purchase.requisitions.manage')->name('requisitions.edit');
    Route::put('requisitions/{requisition}', [PurchaseRequisitionController::class, 'update'])->middleware(PermissionMiddleware::class.':purchase.requisitions.manage')->name('requisitions.update');
    Route::delete('requisitions/{requisition}', [PurchaseRequisitionController::class, 'destroy'])->middleware(PermissionMiddleware::class.':purchase.requisitions.manage')->name('requisitions.destroy');
    Route::post('requisitions/{requisition}/submit', [PurchaseRequisitionController::class, 'submit'])->middleware(PermissionMiddleware::class.':purchase.requisitions.manage')->name('requisitions.submit');
    Route::post('requisitions/{requisition}/approve', [PurchaseRequisitionController::class, 'approve'])->middleware(PermissionMiddleware::class.':purchase.requisitions.approve')->name('requisitions.approve');
    Route::post('requisitions/{requisition}/reject', [PurchaseRequisitionController::class, 'reject'])->middleware(PermissionMiddleware::class.':purchase.requisitions.approve')->name('requisitions.reject');
    Route::post('requisitions/{requisition}/cancel', [PurchaseRequisitionController::class, 'cancel'])->middleware(PermissionMiddleware::class.':purchase.requisitions.manage')->name('requisitions.cancel');
    Route::post('requisitions/{requisition}/request-quotes', [PurchaseRequisitionController::class, 'requestQuotes'])->middleware(PermissionMiddleware::class.':purchase.rfq.manage')->name('requisitions.requestQuotes');

    // ── F18 · RFQ rounds (ask the market, compare, award) ─────────────────────────────────────────
    // `quote` is `manage` and `award` is `award`: keying in what a vendor said is not the same act as
    // deciding to buy from them, and the whole point of the round is that those can be different people.
    Route::get('rfqs', [PurchaseRfqController::class, 'index'])->middleware(PermissionMiddleware::class.':purchase.rfq.view')->name('rfqs.index');
    Route::get('rfqs/create', [PurchaseRfqController::class, 'create'])->middleware(PermissionMiddleware::class.':purchase.rfq.manage')->name('rfqs.create');
    Route::post('rfqs', [PurchaseRfqController::class, 'store'])->middleware(PermissionMiddleware::class.':purchase.rfq.manage')->name('rfqs.store');
    Route::get('rfqs/{rfq}', [PurchaseRfqController::class, 'show'])->middleware(PermissionMiddleware::class.':purchase.rfq.view')->name('rfqs.show');
Route::get('rfqs/{rfq}/edit', [PurchaseRfqController::class, 'edit'])->middleware(PermissionMiddleware::class.':purchase.rfq.manage')->name('rfqs.edit');
    Route::put('rfqs/{rfq}', [PurchaseRfqController::class, 'update'])->middleware(PermissionMiddleware::class.':purchase.rfq.manage')->name('rfqs.update');
    Route::delete('rfqs/{rfq}', [PurchaseRfqController::class, 'destroy'])->middleware(PermissionMiddleware::class.':purchase.rfq.manage')->name('rfqs.destroy');
    Route::post('rfqs/{rfq}/send', [PurchaseRfqController::class, 'send'])->middleware(PermissionMiddleware::class.':purchase.rfq.manage')->name('rfqs.send');
    Route::post('rfqs/{rfq}/close', [PurchaseRfqController::class, 'close'])->middleware(PermissionMiddleware::class.':purchase.rfq.manage')->name('rfqs.close');
    Route::post('rfqs/{rfq}/cancel', [PurchaseRfqController::class, 'cancel'])->middleware(PermissionMiddleware::class.':purchase.rfq.manage')->name('rfqs.cancel');
    Route::post('rfqs/{rfq}/quotes', [PurchaseRfqController::class, 'quote'])->middleware(PermissionMiddleware::class.':purchase.rfq.manage')->name('rfqs.quotes.store');
    Route::post('rfqs/quotes/{quote}/withdraw', [PurchaseRfqController::class, 'withdrawQuote'])->middleware(PermissionMiddleware::class.':purchase.rfq.manage')->name('rfqs.quotes.withdraw');
    Route::post('rfqs/{rfq}/award', [PurchaseRfqController::class, 'award'])->middleware(PermissionMiddleware::class.':purchase.rfq.award')->name('rfqs.award');
});
