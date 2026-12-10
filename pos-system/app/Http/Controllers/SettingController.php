<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class SettingController extends Controller
{
    public function index()
    {
        return view('settings.index', [
            'allBranches' => Branch::orderBy('id')->get(),
            'users' => User::with('branch:id,name')->orderBy('name')->get(),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'store_name' => 'required|string|max:100',
            'store_address' => 'nullable|string|max:255',
            'store_phone' => 'nullable|string|max:60',
            'currency' => 'required|string|max:8',
            'tax_rate' => 'required|numeric|min:0|max:100',
            'tax_label' => 'required|string|max:20',
            'receipt_footer' => 'nullable|string|max:255',
            'products_per_page' => 'required|integer|min:5|max:60',
            'cost_from_sell_pct' => 'required|numeric|min:0|max:99',
            'site_tagline' => 'nullable|string|max:150',
            'site_about' => 'nullable|string|max:2000',
            'site_email' => 'nullable|email|max:100',
            'site_whatsapp' => 'nullable|string|max:30',
            'site_hours' => 'nullable|string|max:150',
        ]);
        $data['allow_negative_stock'] = $request->boolean('allow_negative_stock') ? '1' : '0';
        $data['site_hide_unpriced'] = $request->boolean('site_hide_unpriced') ? '1' : '0';
        foreach (['site_tagline', 'site_about', 'site_email', 'site_whatsapp', 'site_hours'] as $k) {
            $data[$k] = (string) ($data[$k] ?? '');
        }
        Setting::store($data);

        // Re-price every item's cost with the new rule (past bills keep the cost they were sold at).
        if ($request->boolean('recalc_costs') && (float) $data['cost_from_sell_pct'] > 0) {
            $keep = 1 - (float) $data['cost_from_sell_pct'] / 100;
            $n = \Illuminate\Support\Facades\DB::update('UPDATE '.px('products').' SET cost_price = ROUND(sell_price * ?, 2), updated_at = ?', [$keep, now()]);

            return back()->with('ok', "Settings saved. Cost price recalculated for {$n} item(s).");
        }

        return back()->with('ok', 'Settings saved.');
    }

    public function storeBranch(Request $request)
    {
        Branch::create($this->branchData($request));
        Cache::forget('branches.active');

        return back()->with('ok', 'Branch added.');
    }

    public function updateBranch(Request $request, Branch $branch)
    {
        $branch->update($this->branchData($request, $branch));
        Cache::forget('branches.active');

        return back()->with('ok', 'Branch updated.');
    }

    public function storeUser(Request $request)
    {
        User::create($this->userData($request));

        return back()->with('ok', 'User added.');
    }

    public function updateUser(Request $request, User $user)
    {
        $data = $this->userData($request, $user);
        if ($user->id === $request->user()->id) {
            $data['role'] = 'admin';
            $data['is_active'] = true; // cannot lock yourself out
        }
        $user->update($data);

        return back()->with('ok', 'User updated.');
    }

    private function branchData(Request $request, ?Branch $branch = null): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'code' => ['required', 'alpha_num', 'max:10', Rule::unique('branches')->ignore($branch)],
            'address' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:30',
        ]);
        $data['code'] = strtoupper($data['code']);
        $data['is_active'] = $request->boolean('is_active', true);

        return $data;
    }

    private function userData(Request $request, ?User $user = null): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'email' => ['required', 'email', Rule::unique('users')->ignore($user)],
            'role' => 'required|in:admin,cashier',
            'branch_id' => 'nullable|exists:branches,id',
            'password' => [$user ? 'nullable' : 'required', Password::min(6)],
        ]);
        if (empty($data['password'])) {
            unset($data['password']);
        }
        $data['is_active'] = $request->boolean('is_active', true);

        return $data;
    }
}
