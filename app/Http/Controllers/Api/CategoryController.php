<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AureliaLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CategoryController extends Controller
{
    private function uniqueSlug(string $baseSlug, ?string $ignoreId = null): string
    {
        $slug = $baseSlug;
        $counter = 1;
        while (
            DB::table('categories')
                ->where('slug', $slug)
                ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->exists()
        ) {
            $slug = $baseSlug . '-' . $counter;
            $counter++;
        }

        return $slug;
    }

    public function index(): JsonResponse
    {
        $categories = DB::table('categories')
            ->leftJoin('products', 'categories.id', '=', 'products.category_id')
            ->select(
                'categories.id',
                'categories.name',
                'categories.slug',
                'categories.display_order',
                DB::raw('COUNT(products.id) as products_count')
            )
            ->groupBy('categories.id', 'categories.name', 'categories.slug', 'categories.display_order')
            ->orderBy('categories.display_order')
            ->get();

        return response()->json(['categories' => $categories]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'slug' => ['nullable', 'string', 'max:80'],
            'display_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $name = trim($validated['name']);
        if (DB::table('categories')->where('name', $name)->exists()) {
            return response()->json(['message' => 'هذا الصنف موجود مسبقاً.'], 409);
        }

        $id = 'cat-' . Str::random(6);
        $rawSlug = trim((string) ($validated['slug'] ?? ''));
        $baseSlug = $rawSlug !== '' ? (Str::slug($rawSlug) ?: $rawSlug) : (Str::slug($name) ?: $id);
        $slug = $this->uniqueSlug($baseSlug);

        DB::table('categories')->insert([
            'id' => $id,
            'name' => $name,
            'slug' => $slug,
            'display_order' => (int) ($validated['display_order'] ?? 99),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AureliaLogger::recordActivity($request->user()->name, $request->user()->role, "إضافة تصنيف جديد: {$name}");

        return response()->json(['category' => DB::table('categories')->where('id', $id)->first()], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $row = DB::table('categories')->where('id', $id)->first();
        if (!$row) {
            return response()->json(['message' => 'الصنف غير موجود.'], 404);
        }

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'min:2', 'max:80'],
            'slug' => ['nullable', 'string', 'max:80'],
            'display_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $name = trim((string) ($validated['name'] ?? $row->name));
        if (DB::table('categories')->where('name', $name)->where('id', '!=', $id)->exists()) {
            return response()->json(['message' => 'اسم الصنف مستخدم مسبقاً.'], 409);
        }

        $slug = $row->slug;
        if (array_key_exists('slug', $validated) && trim((string) $validated['slug']) !== '') {
            $rawSlug = trim((string) $validated['slug']);
            $slug = $this->uniqueSlug(Str::slug($rawSlug) ?: $rawSlug, $id);
        }

        DB::table('categories')->where('id', $id)->update([
            'name' => $name,
            'slug' => $slug,
            'display_order' => (int) ($validated['display_order'] ?? $row->display_order),
            'updated_at' => now(),
        ]);

        DB::table('products')->where('category_id', $id)->update([
            'category' => $name,
            'updated_at' => now(),
        ]);

        AureliaLogger::recordActivity($request->user()->name, $request->user()->role, "تحديث التصنيف: {$name}");

        return response()->json(['category' => DB::table('categories')->where('id', $id)->first()]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $row = DB::table('categories')->where('id', $id)->first();
        if (!$row) {
            return response()->json(['message' => 'الصنف غير موجود.'], 404);
        }

        DB::table('categories')->where('id', $id)->delete();
        AureliaLogger::recordActivity($request->user()->name, $request->user()->role, "حذف التصنيف: {$row->name}");

        return response()->json(['message' => 'تم حذف الصنف بنجاح.']);
    }
}
