<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AureliaDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $jsonPath = database_path('seeders/database.json');
        if (!file_exists($jsonPath)) {
            $jsonPath = base_path('../data/database.json');
        }
        if (!file_exists($jsonPath)) {
            return;
        }

        $data = json_decode(file_get_contents($jsonPath), true);
        if (!is_array($data)) {
            return;
        }

        $now = now();

        $defaultCategories = [
            ['id' => 'cat-face', 'name' => 'مكياج الوجه', 'slug' => 'face-makeup', 'display_order' => 1],
            ['id' => 'cat-eyes-makeup', 'name' => 'مكياج العيون', 'slug' => 'eye-makeup', 'display_order' => 2],
            ['id' => 'cat-lips', 'name' => 'الشفاه', 'slug' => 'lips', 'display_order' => 3],
            ['id' => 'cat-serum', 'name' => 'السيروم', 'slug' => 'serums', 'display_order' => 4],
            ['id' => 'cat-moisturizers', 'name' => 'المرطبات', 'slug' => 'moisturizers', 'display_order' => 5],
            ['id' => 'cat-eye-care', 'name' => 'العناية بالعين', 'slug' => 'eye-care', 'display_order' => 6],
            ['id' => 'cat-cleansers', 'name' => 'التنظيف والماسكات', 'slug' => 'cleansers-masks', 'display_order' => 7],
            ['id' => 'cat-sun', 'name' => 'الحماية من الشمس', 'slug' => 'sun-protection', 'display_order' => 8],
            ['id' => 'cat-fragrance', 'name' => 'العطور والانتعاش', 'slug' => 'fragrances-mists', 'display_order' => 9],
            ['id' => 'cat-hair-nails', 'name' => 'العناية بالشعر والأظافر', 'slug' => 'hair-nails', 'display_order' => 10],
            ['id' => 'cat-tools', 'name' => 'أدوات التجميل', 'slug' => 'beauty-tools', 'display_order' => 11],
        ];

        $categoryMap = [];
        foreach ($defaultCategories as $cat) {
            $existingCategory = DB::table('categories')
                ->where('id', $cat['id'])
                ->orWhere('name', $cat['name'])
                ->orWhere('slug', $cat['slug'])
                ->first();

            if ($existingCategory) {
                $categoryMap[$cat['name']] = $existingCategory->id;
            } else {
                DB::table('categories')->insert([
                    'id' => $cat['id'],
                    'name' => $cat['name'],
                    'slug' => $cat['slug'],
                    'display_order' => $cat['display_order'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $categoryMap[$cat['name']] = $cat['id'];
            }
        }

        foreach ($data['products'] ?? [] as $p) {
            $productPayload = [
                'sku' => $p['sku'],
                'name' => $p['name'],
                'subtitle' => $p['subtitle'] ?? '',
                'category_id' => $categoryMap[$p['category']] ?? null,
                'category' => $p['category'],
                'price' => $p['price'],
                'volume' => $p['volume'] ?? '30 مل',
                'stock' => $p['stock'] ?? 0,
                'featured' => (bool) ($p['featured'] ?? false),
                'badge' => $p['badge'] ?? 'جديد',
                'description' => $p['description'] ?? '',
                'ingredients' => json_encode($p['ingredients'] ?? []),
                'how_to_use' => $p['howToUse'] ?? '',
                'image_url' => $p['imageUrl'] ?? '/src/assets/images/hero_cosmetics_atelier_1797450125862.jpg',
                'updated_at' => $now,
            ];

            $existingProduct = DB::table('products')->where('id', $p['id'])->first();
            if ($existingProduct) {
                DB::table('products')->where('id', $p['id'])->update($productPayload);
            } elseif (!DB::table('products')->where('sku', $p['sku'])->exists()) {
                DB::table('products')->insert(array_merge([
                    'id' => $p['id'],
                    'created_at' => $now,
                ], $productPayload));
            }
        }

        foreach ($data['coupons'] ?? [] as $c) {
            $couponPayload = [
                'code' => $c['code'],
                'title' => $c['title'],
                'discount_type' => $c['discountType'],
                'discount_value' => $c['discountValue'],
                'min_order' => $c['minOrder'] ?? 0,
                'category' => $c['category'] ?? 'الكل',
                'expires_at' => $c['expiresAt'] ?? '2026-12-31',
                'active' => (bool) ($c['active'] ?? true),
                'usage_count' => $c['usageCount'] ?? 0,
                'updated_at' => $now,
            ];

            $existingCoupon = DB::table('coupons')->where('id', $c['id'])->first();
            if ($existingCoupon) {
                DB::table('coupons')->where('id', $c['id'])->update($couponPayload);
            } elseif (!DB::table('coupons')->where('code', $c['code'])->exists()) {
                DB::table('coupons')->insert(array_merge([
                    'id' => $c['id'],
                    'created_at' => $now,
                ], $couponPayload));
            }
        }

        foreach ($data['promotions'] ?? [] as $pr) {
            DB::table('promotions')->updateOrInsert(['id' => $pr['id']], [
                'kicker' => $pr['kicker'] ?? '',
                'headline' => $pr['headline'],
                'description' => $pr['description'] ?? '',
                'discount_label' => $pr['discountLabel'] ?? '',
                'coupon_code' => $pr['couponCode'] ?? '',
                'target_category' => $pr['targetCategory'] ?? 'الكل',
                'product_id' => $pr['productId'] ?? null,
                'image_url' => $pr['imageUrl'] ?? '/src/assets/images/hero_cosmetics_atelier_1797450125862.jpg',
                'valid_until' => $pr['validUntil'] ?? '2026-12-31',
                'active' => (bool) ($pr['active'] ?? true),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        foreach ($data['reviews'] ?? [] as $r) {
            if (!DB::table('products')->where('id', $r['productId'])->exists()) {
                continue;
            }
            DB::table('product_reviews')->updateOrInsert(['id' => $r['id']], [
                'product_id' => $r['productId'],
                'user_id' => $r['userId'] ?? null,
                'author_name' => $r['authorName'],
                'skin_type' => $r['skinType'] ?? 'عادية',
                'rating' => $r['rating'],
                'comment' => $r['comment'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        foreach ($data['notifications'] ?? [] as $n) {
            DB::table('notifications')->updateOrInsert(['id' => $n['id']], [
                'title' => $n['title'],
                'message' => $n['message'],
                'category' => $n['category'] ?? 'promo',
                'target_type' => $n['targetType'] ?? 'all',
                'target_value' => $n['targetValue'] ?? '*',
                'link' => $n['link'] ?? '/notifications',
                'read_by' => json_encode($n['readBy'] ?? []),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        foreach ($data['activity'] ?? [] as $act) {
            DB::table('activity_logs')->updateOrInsert(['id' => $act['id']], [
                'actor_name' => $act['actorName'] ?? 'النظام',
                'actor_role' => $act['actorRole'] ?? 'system',
                'action' => $act['action'] ?? '',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
}
