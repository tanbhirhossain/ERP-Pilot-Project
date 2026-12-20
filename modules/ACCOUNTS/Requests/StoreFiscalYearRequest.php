<?php

namespace Modules\ACCOUNTS\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\ACCOUNTS\Models\FiscalYear;

class StoreFiscalYearRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('accounts.fiscal.manage') ?? false;
    }

    public function rules(): array
    {
        $id = $this->route('fiscalYear')?->id ?? $this->route('fiscal_year')?->id;

        return [
            'name' => ['required', 'string', 'max:100', $id ? "unique:acc_fiscal_years,name,{$id}" : 'unique:acc_fiscal_years,name'],
            'code' => ['required', 'string', 'max:20', $id ? "unique:acc_fiscal_years,code,{$id}" : 'unique:acc_fiscal_years,code'],
            'start_date' => ['required', 'date'],
            // SQA-113 — fiscal years must never overlap: date-containment resolution would
            // become ambiguous (two FYs match, lowest-id wins by luck) and closing the
            // second year would re-close P&L already closed under the first.
            'end_date' => ['required', 'date', 'after:start_date', function ($attr, $value, $fail) use ($id): void {
                $start = $this->input('start_date');
                try {
                    $s = \Carbon\Carbon::parse($start)->toDateString();
                    $e = \Carbon\Carbon::parse($value)->toDateString();
                } catch (\Throwable $ex) {
                    return;
                }
                $clash = FiscalYear::whereKeyNot($id ?? 0)
                    ->whereDate('start_date', '<=', $e)
                    ->whereDate('end_date', '>=', $s)
                    ->orderBy('start_date')->first();
                if ($clash) {
                    $fail("Range {$s}..{$e} overlaps fiscal year {$clash->name} ({$clash->start_date}..{$clash->end_date}). Fiscal years must not overlap.");
                }
            }],
            'status' => ['sometimes', 'in:draft,open,closed,locked'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
