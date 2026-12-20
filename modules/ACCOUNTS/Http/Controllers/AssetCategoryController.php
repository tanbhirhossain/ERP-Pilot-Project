<?php

namespace Modules\ACCOUNTS\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\ACCOUNTS\Models\Account;
use Modules\ACCOUNTS\Models\AssetCategory;

/**
 * Maintain fixed-asset categories and their posting-account mapping through the authorized UI.
 *
 * A category is usable only when its gross cost, accumulated depreciation, and depreciation expense
 * map to active posting accounts with the expected account type and normal balance. The depreciation
 * engine then inherits these defaults for assets in the category.
 */
class AssetCategoryController extends Controller
{
    public function index(Request $request): Response
    {
        $categories = AssetCategory::query()
            ->with([
                'assetAccount:id,code,name',
                'accumDepAccount:id,code,name',
                'depExpenseAccount:id,code,name',
            ])
            ->orderBy('name')
            ->orderBy('code')
            ->get();

        $accounts = Account::query()
            ->active()
            ->posting()
            ->where('is_group', false)
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'account_type', 'nature'])
            ->map(fn (Account $account) => [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'account_type' => $account->account_type,
                'nature' => $account->nature,
            ])
            ->values();

        return Inertia::render('ACCOUNTS::Assets/Categories', [
            'categories' => $categories,
            'accounts' => $accounts,
            'canManage' => (bool) $request->user()?->can('accounts.assets.manage'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedData($request);
        $data['created_by'] = $request->user()?->id;
        $data['is_active'] = $data['is_active'] ?? true;

        $category = AssetCategory::create($data);

        return back()->with('success', 'Asset category '.$category->code.' created.');
    }

    public function update(Request $request, AssetCategory $category): RedirectResponse
    {
        $category->update($this->validatedData($request, $category));

        return back()->with('success', 'Asset category '.$category->code.' updated.');
    }

    /** @return array<string, mixed> */
    private function validatedData(Request $request, ?AssetCategory $category = null): array
    {
        $code = $request->input('code');
        if (is_string($code)) {
            $request->merge(['code' => strtoupper(trim($code))]);
        }

        $uniqueCode = Rule::unique('acc_asset_categories', 'code');
        if ($category) {
            $uniqueCode->ignore($category->getKey());
        }

        return $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Z0-9][A-Z0-9_-]*$/', $uniqueCode],
            'asset_account_id' => [
                'required', 'integer',
                Rule::exists('acc_accounts', 'id')
                    ->where('account_type', 'asset')
                    ->where('nature', 'debit')
                    ->where('is_active', true)
                    ->where('is_posting', true)
                    ->where('is_group', 0)
                    ->whereNull('deleted_at'),
            ],
            'accum_dep_account_id' => [
                'required', 'integer',
                Rule::exists('acc_accounts', 'id')
                    ->where('account_type', 'asset')
                    ->where('nature', 'credit')
                    ->where('is_active', true)
                    ->where('is_posting', true)
                    ->where('is_group', 0)
                    ->whereNull('deleted_at'),
            ],
            'dep_expense_account_id' => [
                'required', 'integer',
                Rule::exists('acc_accounts', 'id')
                    ->where('account_type', 'expense')
                    ->where('nature', 'debit')
                    ->where('is_active', true)
                    ->where('is_posting', true)
                    ->where('is_group', 0)
                    ->whereNull('deleted_at'),
            ],
            'default_method' => ['required', Rule::in(['straight_line', 'declining_balance'])],
            'default_useful_life_years' => ['required', 'integer', 'min:1', 'max:100'],
            'default_salvage_pct' => ['required', 'numeric', 'between:0,100'],
            'default_db_factor' => ['required', 'numeric', 'between:0.01,10'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'asset_account_id.exists' => 'Choose an active debit-balance asset posting account for gross cost.',
            'accum_dep_account_id.exists' => 'Choose an active credit-balance asset posting account for accumulated depreciation.',
            'dep_expense_account_id.exists' => 'Choose an active debit-balance expense posting account for depreciation expense.',
        ]);
    }
}
