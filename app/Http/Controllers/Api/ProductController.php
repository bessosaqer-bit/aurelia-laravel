<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AureliaLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProductController extends Controller
{
    private function formatProduct(object $row): array
    {
        return [
            'id' => $row->id,
            'sku' => $row->sku,
            'name' => $row->name,
            'subtitle' => $row->subtitle,
            'categoryId' => $row->category_id ?? null,
            'category' => $row->category,
            'price' => (int) $row->price,
            'volume' => $row->volume,
            'stock' => (int) $row->stock,
            'featured' => (bool) $row->featured,
            'badge' => $row->badge,
            'description' => $row->description,
            'ingredients' => json_decode($row->ingredients ?? '[]', true) ?: [],
            'howToUse' => $row->how_to_use ?? '',
            'imageUrl' => $row->image_url ?? '',
            'createdAt' => (string) $row->created_at,
        ];
    }

    private function resolveCategoryId(string $categoryName): ?string
    {
        $existing = DB::table('categories')->where('name', $categoryName)->first();
        if ($existing) {
            return $existing->id;
        }
        $catId = 'cat-' . Str::random(6);
        $slug = Str::slug($categoryName) ?: $catId;
        if (DB::table('categories')->where('slug', $slug)->exists()) {
            $slug = $catId;
        }

        DB::table('categories')->insert([
            'id' => $catId,
            'name' => $categoryName,
            'slug' => $slug,
            'display_order' => 99,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $catId;
    }

    private function resolveSafeImage(string $category, string $candidate): string
    {
        $clean = trim($candidate);
        if (Str::startsWith($clean, '/src/assets/images/')) {
            return $clean;
        }

        return match ($category) {
            'السيروم', 'العناية بالعين' => '/src/assets/images/product_amber_serum_1797450126388.jpg',
            'المرطبات', 'التنظيف والماسكات', 'الحماية من الشمس' => '/src/assets/images/product_velvet_cream_1797450126546.jpg',
            'الشفاه' => '/src/assets/images/product_matte_lipstick_1797450128044.jpg',
            'العطور والانتعاش', 'العناية بالشعر والأظافر' => '/src/assets/images/product_neroli_mist_1797450128728.jpg',
            default => '/src/assets/images/hero_cosmetics_atelier_1797450125862.jpg',
        };
    }

    public function index(Request $request): JsonResponse
    {
        $query = DB::table('products');

        if ($request->filled('category') && $request->input('category') !== 'الكل') {
            $query->where('category', $request->input('category'));
        }
        if ($request->filled('search')) {
            $q = '%' . trim((string) $request->input('search')) . '%';
            $query->where(function ($sub) use ($q) {
                $sub->where('name', 'like', $q)
                    ->orWhere('subtitle', 'like', $q)
                    ->orWhere('category', 'like', $q)
                    ->orWhere('description', 'like', $q);
            });
        }
        if ($request->boolean('featured')) {
            $query->where('featured', true);
        }

        $sort = trim((string) $request->input('sort', ''));
        if ($sort === 'price_asc') {
            $query->orderBy('price');
        } elseif ($sort === 'price_desc') {
            $query->orderByDesc('price');
        } else {
            $query->orderByDesc('created_at');
        }

        $products = $query->get()->map(fn ($row) => $this->formatProduct($row));

        return response()->json(['products' => $products]);
    }

    public function show(string $id): JsonResponse
    {
        $row = DB::table('products')->where('id', $id)->first();
        if (!$row) {
            return response()->json(['message' => 'المنتج غير موجود.'], 404);
        }
        return response()->json(['product' => $this->formatProduct($row)]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:180'],
            'category' => ['required', 'string', 'max:80'],
            'price' => ['required', 'numeric', 'min:1'],
            'stock' => ['required', 'integer', 'min:0'],
        ]);

        $id = 'p-' . Str::random(6);
        $now = now();
        $categoryName = trim($validated['category']);
        $categoryId = $this->resolveCategoryId($categoryName);
        $safeImg = $this->resolveSafeImage($categoryName, (string) $request->input('imageUrl', ''));

        $ingredientsRaw = $request->input('ingredients', ['خلاصة نباتية نقية']);
        $ingredients = is_array($ingredientsRaw)
            ? array_values(array_filter(array_map(fn ($i) => trim((string) $i), $ingredientsRaw)))
            : ['خلاصة نباتية نقية'];

        $price = (int) round((float) $validated['price']);
        $name = trim($validated['name']);

        do {
            $sku = 'AUR-' . random_int(1000, 9999);
        } while (DB::table('products')->where('sku', $sku)->exists());

        DB::table('products')->insert([
            'id' => $id,
            'sku' => $sku,
            'name' => $name,
            'subtitle' => trim((string) $request->input('subtitle', 'Aurelia Botanical Formula')) ?: 'Aurelia Botanical Formula',
            'category_id' => $categoryId,
            'category' => $categoryName,
            'price' => $price,
            'volume' => trim((string) $request->input('volume', '30 مل')) ?: '30 مل',
            'stock' => (int) $validated['stock'],
            'featured' => (bool) $request->boolean('featured'),
            'badge' => Str::limit(trim((string) $request->input('badge', 'جديد')) ?: 'جديد', 40, ''),
            'description' => trim((string) $request->input('description', 'مستحضر تجميلي نباتي مصمم بعناية فائقة.')) ?: 'مستحضر تجميلي نباتي مصمم بعناية فائقة.',
            'ingredients' => json_encode($ingredients ?: ['خلاصة نباتية نقية']),
            'how_to_use' => trim((string) $request->input('howToUse', 'يطبق يومياً على بشرة نظيفة.')) ?: 'يطبق يومياً على بشرة نظيفة.',
            'image_url' => $safeImg,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        AureliaLogger::pushNotification(
            "منتج جديد: {$name}",
            "أضيف حديثاً إلى قسم {$categoryName} بسعر {$price} ر.س.",
            'promo',
            'all',
            '*',
            "/product/{$id}"
        );
        AureliaLogger::recordActivity($request->user()->name, $request->user()->role, "إضافة منتج جديد: {$name}");

        $created = DB::table('products')->where('id', $id)->first();
        return response()->json(['product' => $this->formatProduct($created)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $row = DB::table('products')->where('id', $id)->first();
        if (!$row) {
            return response()->json(['message' => 'المنتج غير موجود.'], 404);
        }

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'min:2', 'max:180'],
            'price' => ['nullable', 'numeric', 'min:1'],
            'stock' => ['nullable', 'integer', 'min:0'],
        ]);

        $categoryName = trim((string) $request->input('category', $row->category)) ?: $row->category;
        $categoryId = $this->resolveCategoryId($categoryName);
        $img = $request->has('imageUrl') ? (string) $request->input('imageUrl') : (string) $row->image_url;
        $safeImg = $this->resolveSafeImage($categoryName, $img);

        $newStock = isset($validated['stock']) ? (int) $validated['stock'] : (int) $row->stock;
        $newPrice = isset($validated['price']) ? (int) round((float) $validated['price']) : (int) $row->price;
        $newName = trim((string) ($validated['name'] ?? $row->name)) ?: $row->name;

        $ingredientsJson = $row->ingredients;
        if ($request->has('ingredients') && is_array($request->input('ingredients'))) {
            $filtered = array_values(array_filter(array_map(fn ($i) => trim((string) $i), $request->input('ingredients'))));
            if (!empty($filtered)) {
                $ingredientsJson = json_encode($filtered);
            }
        }

        DB::table('products')->where('id', $id)->update([
            'name' => $newName,
            'subtitle' => trim((string) $request->input('subtitle', $row->subtitle)),
            'category_id' => $categoryId,
            'category' => $categoryName,
            'price' => $newPrice,
            'stock' => $newStock,
            'volume' => trim((string) $request->input('volume', $row->volume)),
            'featured' => $request->has('featured') ? $request->boolean('featured') : (bool) $row->featured,
            'badge' => Str::limit(trim((string) $request->input('badge', $row->badge)), 40, ''),
            'description' => trim((string) $request->input('description', $row->description)),
            'how_to_use' => trim((string) $request->input('howToUse', $row->how_to_use ?? '')),
            'ingredients' => $ingredientsJson,
            'image_url' => $safeImg,
            'updated_at' => now(),
        ]);

        if ($newStock <= 5) {
            AureliaLogger::pushNotification(
                "تنبيه انخفاض المخزون: {$newName}",
                "المتبقي في المستودع {$newStock} قطع فقط.",
                'stock',
                'role',
                'manager',
                '/manager'
            );
        }
        AureliaLogger::recordActivity($request->user()->name, $request->user()->role, "تحديث المنتج: {$newName}");

        return response()->json(['product' => $this->formatProduct(DB::table('products')->where('id', $id)->first())]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $row = DB::table('products')->where('id', $id)->first();
        if (!$row) {
            return response()->json(['message' => 'المنتج غير موجود.'], 404);
        }

        DB::table('products')->where('id', $id)->delete();
        AureliaLogger::recordActivity($request->user()->name, $request->user()->role, "حذف المنتج: {$row->name}");

        return response()->json(['message' => 'تم حذف المنتج بنجاح.']);
    }

    public function reviews(string $id): JsonResponse
    {
        $reviews = DB::table('product_reviews')
            ->where('product_id', $id)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'productId' => $r->product_id,
                'userId' => $r->user_id,
                'authorName' => $r->author_name,
                'skinType' => $r->skin_type,
                'rating' => (int) $r->rating,
                'comment' => $r->comment,
                'createdAt' => (string) $r->created_at,
            ]);

        return response()->json(['reviews' => $reviews]);
    }

    public function storeReview(Request $request, string $id): JsonResponse
    {
        $product = DB::table('products')->where('id', $id)->first();
        if (!$product) {
            return response()->json(['message' => 'المنتج غير موجود.'], 404);
        }

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['required', 'string', 'min:4', 'max:400'],
        ]);

        $user = $request->user();
        $revId = 'rev-' . Str::random(8);
        DB::table('product_reviews')->insert([
            'id' => $revId,
            'product_id' => $id,
            'user_id' => $user->id,
            'author_name' => $user->name,
            'skin_type' => $user->skin_type ?? 'مختلطة',
            'rating' => (int) $validated['rating'],
            'comment' => trim($validated['comment']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AureliaLogger::recordActivity($user->name, $user->role, "إضافة تقييم على: {$product->name}");

        $r = DB::table('product_reviews')->where('id', $revId)->first();
        return response()->json([
            'review' => [
                'id' => $r->id,
                'productId' => $r->product_id,
                'userId' => $r->user_id,
                'authorName' => $r->author_name,
                'skinType' => $r->skin_type,
                'rating' => (int) $r->rating,
                'comment' => $r->comment,
                'createdAt' => (string) $r->created_at,
            ],
        ], 201);
    }
}
