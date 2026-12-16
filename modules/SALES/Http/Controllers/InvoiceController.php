<?php

namespace Modules\SALES\Http\Controllers;

use App\Http\Controllers\Controller;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\CORE\Models\Attachment;
use Modules\CORE\Services\ActivityTimelineService;
use Modules\CORE\Support\DataTableQuery;
use Modules\CORE\Support\PaginatedResource;
use Modules\ACCOUNTS\Models\Bank;
use Modules\SALES\Models\Invoice;
use Modules\SALES\Models\Order;
use Modules\SALES\Models\Payment;
use Modules\SALES\Requests\StoreInvoiceRequest;
use Modules\SALES\Services\InvoiceService;

class InvoiceController extends Controller
{
    public function __construct(private readonly InvoiceService $svc) {}

    public function index(Request $r): Response
    {
        $dt = DataTableQuery::fromRequest($r, ['invoice_no', 'invoice_date', 'created_at'], ['status', 'payment_status']);

        return Inertia::render('SALES::Invoices/Index', [
            'invoices' => PaginatedResource::from($this->svc->paginate($dt)->through(fn (Invoice $inv) => [
                'id' => $inv->id, 'invoice_no' => $inv->invoice_no, 'customer' => $inv->customer ? ['name' => $inv->customer->name] : null,
                'invoice_date' => $inv->invoice_date->format('Y-m-d'), 'due_date' => $inv->due_date?->format('Y-m-d'),
                'total_amount' => $inv->total_amount, 'paid_amount' => $inv->paid_amount, 'status' => $inv->status, 'payment_status' => $inv->payment_status, 'items_count' => $inv->items_count, 'created_at' => $inv->created_at?->toIso8601String(),
            ])),
        ]);
    }

    public function create(Request $r): Response
    {
        $order = $r->query('order_id') ? Order::with(['customer', 'warehouse', 'items.product'])->find($r->query('order_id')) : null;

        return Inertia::render('SALES::Invoices/Create', ['order' => $order]);
    }

    public function store(StoreInvoiceRequest $r): RedirectResponse
    {
        $inv = $this->svc->create($r->validated());

        return redirect()->route('sales.invoices.show', $inv->id)->with('success', "Invoice {$inv->invoice_no} created.");
    }

    public function show(Invoice $invoice, ActivityTimelineService $timeline): Response
    {
        $invoice->load(['customer', 'warehouse', 'order', 'items.product', 'payments', 'journal']);

        return Inertia::render('SALES::Invoices/Show', [
            'invoice' => $invoice,
            'activities' => $timeline->for($invoice),
            'attachments' => Attachment::where('attachable_type', $invoice::class)
                ->where('attachable_id', $invoice->id)
                ->with('uploader:id,name')->orderByDesc('created_at')->get(),
            'canManageAttachments' => request()->user()->can('sales.invoices.manage'),
            // The Record-payment panel offers Bank and bKash beside Cash; the server requires a bank
            // or wallet account for either, so the page needs the same active-bank list the vendor
            // bill screen already receives - without it those two methods could not be used at all.
            'paymentAccounts' => request()->user()->can('sales.invoices.manage')
                ? Bank::active()->whereNotNull('account_id')->orderBy('name')->get(['id', 'name'])->map(fn ($b) => ['value' => $b->id, 'label' => $b->name])
                : [],
        ]);
    }

    public function edit(Invoice $invoice): Response
    {
        $invoice->load('items');

        return Inertia::render('SALES::Invoices/Edit', ['invoice' => $invoice]);
    }

    public function update(StoreInvoiceRequest $r, Invoice $invoice): RedirectResponse
    {
        try {
            $this->svc->update($invoice, $r->validated());

            return redirect()->route('sales.invoices.show', $invoice->id)->with('success', 'Invoice updated.');
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function destroy(Invoice $invoice): RedirectResponse
    {
        try {
            $this->svc->delete($invoice);

            return redirect()->route('sales.invoices.index')->with('success', 'Invoice deleted.');
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function post(Invoice $invoice): RedirectResponse
    {
        try {
            $this->svc->post($invoice);

            return back()->with('success', "Invoice {$invoice->invoice_no} posted — stock deducted & ledger updated.");
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function pay(Request $r, Invoice $invoice): RedirectResponse
    {
        $r->validate(['amount' => 'required|numeric|min:0.01', 'payment_date' => 'required|date', 'method' => 'required|in:cash,bank,bkash,card', 'bank_id' => 'nullable|exists:acc_banks,id', 'reference_no' => 'nullable|string|max:100']);
        try {
            $this->svc->recordPayment($invoice, $r->only(['amount', 'payment_date', 'method', 'bank_id', 'reference_no']));

            return back()->with('success', 'Payment recorded.');
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function voidPayment(Request $r, Payment $payment): RedirectResponse
    {
        $r->validate(['reason' => 'required|string|max:500']);
        try {
            $this->svc->voidPayment($payment, $r->input('reason'));

            return back()->with('success', "Collection {$payment->payment_no} voided — invoice, receivable and ledger updated.");
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function mushak(Invoice $invoice)
    {
        $invoice->load(['customer', 'warehouse', 'items.product']);
        if ($invoice->status === 'draft') {
            abort(403, 'Only posted invoices can generate Mushak 6.3');
        }
        $pdf = Pdf::loadView('sales::mushak63', ['invoice' => $invoice]);
        $pdf->setPaper('A4', 'portrait');

        return $pdf->download('Mushak-6.3-'.$invoice->invoice_no.'.pdf');
    }
}
