<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\SubCategory;
use App\Services\ItemCode;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubCategoryController extends Controller
{
    public function index(Request $request)
    {
        $subs = SubCategory::with('category:id,name,code')->withCount('products')
            ->when($request->filled('category'), fn ($q) => $q->where('category_id', (int) $request->category))
            ->join('categories as c', 'c.id', '=', 'sub_categories.category_id')
            ->orderBy('c.name')->orderBy('sub_categories.name')
            ->select('sub_categories.*')->get();

        return view('products.sub-categories', [
            'subs' => $subs,
            'categories' => Category::orderBy('name')->get(['id', 'name', 'code']),
        ]);
    }

    /** JSON list for the product form's dependent dropdown. */
    public function forCategory(Category $category)
    {
        return response()->json($category->subCategories()->where('is_active', true)->get(['id', 'name', 'code']));
    }

    public function store(Request $request)
    {
        $sub = SubCategory::create($this->validated($request));

        return $request->expectsJson()
            ? response()->json($sub->only(['id', 'name', 'code', 'category_id']))
            : back()->with('ok', 'Sub category added.');
    }

    public function update(Request $request, SubCategory $subCategory)
    {
        $subCategory->update($this->validated($request, $subCategory));

        return back()->with('ok', 'Sub category updated.');
    }

    public function destroy(SubCategory $subCategory)
    {
        if ($subCategory->products()->exists()) {
            return back()->withErrors(['sub_category' => 'Sub category has products – move them first or deactivate it.']);
        }
        $subCategory->delete();

        return back()->with('ok', 'Sub category deleted.');
    }

    private function validated(Request $request, ?SubCategory $sub = null): array
    {
        $request->merge(['name' => ItemCode::capitalise($request->input('name')), 'code' => ItemCode::clean($request->input('code'))]);
        $catId = (int) $request->input('category_id');
        $data = $request->validate([
            'category_id' => 'required|exists:categories,id',
            'name' => ['required', 'string', 'max:80', Rule::unique('sub_categories')->where('category_id', $catId)->ignore($sub)],
            'code' => ['nullable', 'string', 'max:4', Rule::unique('sub_categories')->where('category_id', $catId)->ignore($sub)],
        ], ['name.unique' => 'This category already has a sub category with that name.', 'code.unique' => 'This code is already used in the category.']);
        $data['is_active'] = $request->boolean('is_active', true);

        return $data;
    }
}
