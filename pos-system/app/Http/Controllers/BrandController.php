<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Services\ItemCode;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BrandController extends Controller
{
    public function index()
    {
        return view('products.brands', [
            'brands' => Brand::withCount('products')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $brand = Brand::create($this->validated($request));

        return $request->expectsJson()
            ? response()->json($brand->only(['id', 'name', 'code']))
            : back()->with('ok', 'Brand added.');
    }

    public function update(Request $request, Brand $brand)
    {
        $brand->update($this->validated($request, $brand));

        return back()->with('ok', 'Brand updated.');
    }

    public function destroy(Brand $brand)
    {
        if ($brand->products()->exists()) {
            return back()->withErrors(['brand' => 'Brand has products – move them first or deactivate it.']);
        }
        $brand->delete();

        return back()->with('ok', 'Brand deleted.');
    }

    private function validated(Request $request, ?Brand $brand = null): array
    {
        $request->merge(['name' => ItemCode::capitalise($request->input('name')), 'code' => ItemCode::clean($request->input('code'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('brands')->ignore($brand)],
            'code' => ['nullable', 'string', 'max:4', Rule::unique('brands')->ignore($brand)],
        ]);
        $data['is_active'] = $request->boolean('is_active', true);

        return $data;
    }
}
