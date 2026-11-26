<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Services\ItemCode;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CategoryController extends Controller
{
    public function index()
    {
        return view('products.categories', [
            'categories' => Category::withCount(['products', 'subCategories'])->orderBy('sort_order')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        Category::create($this->validated($request));

        return back()->with('ok', 'Category added.');
    }

    public function update(Request $request, Category $category)
    {
        $category->update($this->validated($request, $category));

        return back()->with('ok', 'Category updated.');
    }

    public function destroy(Category $category)
    {
        if ($category->products()->exists() || $category->subCategories()->exists()) {
            return back()->withErrors(['category' => 'Category has products or sub categories – move them first or deactivate it.']);
        }
        $category->delete();

        return back()->with('ok', 'Category deleted.');
    }

    private function validated(Request $request, ?Category $category = null): array
    {
        $request->merge(['name' => ItemCode::capitalise($request->input('name')), 'code' => ItemCode::clean($request->input('code'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('categories')->ignore($category)],
            'code' => ['nullable', 'string', 'max:4', Rule::unique('categories')->ignore($category)],
            'icon' => 'required|string|max:40|regex:/^fa-[a-z0-9-]+$/',
            'sort_order' => 'nullable|integer|min:0|max:999',
        ]);
        $data['sort_order'] = $data['sort_order'] ?? 0;
        $data['is_active'] = $request->boolean('is_active', true);

        return $data;
    }
}
