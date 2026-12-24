<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AureliaLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OfferController extends Controller
{
    private function formatCoupon(object $c): array
    {
        return [
            'id' => $c->id,
            'code' => $c->code,
            'title' => $c->title,
            'discountType' => $c->discount_type,
            'discountValue' => (int) $c->discount_value,
            'minOrder' => (int) $c->min_order,
            'category' => $c->category,
            'expiresAt' => $c->expires_at,
            'active' => (bool) $c->active,
            'usageCount' => (int) $c->usage_count,
            'createdAt' => (string) $c->created_at,
        ];
    }

    private function formatPromo(object $p): array
    {
        return [
            'id' => $p->id,
            'kicker' => $p->kicker,
            'headline' => $p->headline,
            'description' => $p->description,
            'discountLabel' => $p->discount_label,
            'couponCode' => $p->coupon_code,
            'targetCategory' => $p->target_category,
            'productId' => $p->product_id,
            'imageUrl' => $p->image_url,
            'validUntil' => $p->valid_until,
            'active' => (bool) $p->active,
            'createdAt' => (string) $p->created_at,
        ];
    }

    public function publicOffers(): JsonResponse
    {
        return response()->json([
            'promotions' => DB::table('promotions')->where('active', true)->orderByDesc('created_at')->get()->map(fn ($p) => $this->formatPromo($p)),
            'coupons' => DB::table('coupons')->where('active', true)->orderByDesc('created_at')->get()->map(fn ($c) => $this->formatCoupon($c)),
        ]);
    }

    public function manageOffers(): JsonResponse
    {
        return response()->json([
            'promotions' => DB::table('promotions')->orderByDesc('created_at')->get()->map(fn ($p) => $this->formatPromo($p)),
            'coupons' => DB::table('coupons')->orderByDesc('created_at')->get()->map(fn ($c) => $this->formatCoupon($c)),
        ]);
    }

    public function validateCoupon(Request $request): JsonResponse
    {
        $code = strtoupper(trim((string) $request->input('code', '')));
        $items = $request->input('items', []);
        if ($code === '' || !is_array($items) || empty($items)) {
            return response()->json(['message' => 'يرجى إدخال كود الخصم وإضافة مستحضر واحد على الأقل إلى الحقيبة.'], 400);
        }

        $today = date('Y-m-d');
        $coupon = DB::table('coupons')->where('code', $code)->first();
        if (!$coupon || !$coupon->active || (!empty($coupon->expires_at) && $coupon->expires_at < $today)) {
            return response()->json(['message' => 'كود الخصم غير صالح أو منتهي الصلاحية.'], 400);
        }

        $subtotal = 0;
        $eligibleSubtotal = 0;
        foreach ($items as $line) {
            $product = DB::table('products')->where('id', $line['productId'] ?? '')->first();
            $qty = max(1, (int) ($line['quantity'] ?? 1));
            if (!$product) {
                continue;
            }
            $lineTotal = $product->price * $qty;
            $subtotal += $lineTotal;
            if ($coupon->category === 'الكل' || $product->category === $coupon->category) {
                $eligibleSubtotal += $lineTotal;
            }
        }

        if ($subtotal < $coupon->min_order) {
            return response()->json(['message' => "الحد الأدنى لاستخدام الكود {$coupon->code} هو {$coupon->min_order} ر.س."], 400);
        }
        if ($eligibleSubtotal <= 0) {
            return response()->json(['message' => "هذا الكوبون مخصص لمستحضرات فئة \"{$coupon->category}\" فقط."], 400);
        }

        $discount = $coupon->discount_type === 'percent'
            ? (int) round(($eligibleSubtotal * $coupon->discount_value) / 100)
            : (int) min($eligibleSubtotal, $coupon->discount_value);

        return response()->json([
            'valid' => true,
            'coupon' => $this->formatCoupon($coupon),
            'discountAmount' => max(0, min($subtotal, $discount)),
        ]);
    }

    public function storeCoupon(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'min:3', 'max:40'],
            'title' => ['required', 'string', 'min:3', 'max:180'],
            'discountType' => ['required', 'in:percent,fixed'],
            'discountValue' => ['required', 'integer', 'min:1'],
        ]);

        $code = strtoupper(preg_replace('/[^A-Z0-9_-]/i', '', trim($validated['code'])));
        if (strlen($code) < 3) {
            return response()->json(['message' => 'يرجى إدخال كود خصم صالح باللغة الإنجليزية والأرقام (3 أحرف على الأقل).'], 400);
        }
        if ($validated['discountType'] === 'percent' && (int) $validated['discountValue'] > 80) {
            return response()->json(['message' => 'نسبة الخصم لا يمكن أن تتجاوز 80%.'], 400);
        }
        if (DB::table('coupons')->where('code', $code)->exists()) {
            return response()->json(['message' => 'كود الخصم موجود مسبقاً.'], 409);
        }

        $id = 'cpn-' . Str::random(6);
        $title = trim($validated['title']);

        DB::table('coupons')->insert([
            'id' => $id,
            'code' => $code,
            'title' => $title,
            'discount_type' => $validated['discountType'],
            'discount_value' => (int) $validated['discountValue'],
            'min_order' => max(0, (int) $request->input('minOrder', 0)),
            'category' => trim((string) $request->input('category', 'الكل')) ?: 'الكل',
            'expires_at' => trim((string) $request->input('expiresAt', '2026-12-31')) ?: '2026-12-31',
            'active' => true,
            'usage_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AureliaLogger::pushNotification(
            "كوبون خصم جديد: {$code}",
            "{$title} — استخدمي الكود عند إتمام الطلب.",
            'promo',
            'all',
            '*',
            '/offers'
        );
        AureliaLogger::recordActivity($request->user()->name, $request->user()->role, "إنشاء كوبون خصم: {$code}");

        return response()->json(['coupon' => $this->formatCoupon(DB::table('coupons')->where('id', $id)->first())], 201);
    }

    public function toggleCoupon(Request $request, string $id): JsonResponse
    {
        $coupon = DB::table('coupons')->where('id', $id)->first();
        if (!$coupon) {
            return response()->json(['message' => 'الكوبون غير موجود.'], 404);
        }

        DB::table('coupons')->where('id', $id)->update([
            'active' => $request->has('active') ? (bool) $request->input('active') : !$coupon->active,
            'updated_at' => now(),
        ]);

        AureliaLogger::recordActivity($request->user()->name, $request->user()->role, "تحديث حالة الكوبون {$coupon->code}");

        return response()->json(['coupon' => $this->formatCoupon(DB::table('coupons')->where('id', $id)->first())]);
    }

    public function destroyCoupon(Request $request, string $id): JsonResponse
    {
        $coupon = DB::table('coupons')->where('id', $id)->first();
        if (!$coupon) {
            return response()->json(['message' => 'الكوبون غير موجود.'], 404);
        }

        DB::table('coupons')->where('id', $id)->delete();
        AureliaLogger::recordActivity($request->user()->name, $request->user()->role, "حذف الكوبون {$coupon->code}");

        return response()->json(['message' => 'تم حذف الكوبون.']);
    }

    public function storePromotion(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'headline' => ['required', 'string', 'min:3', 'max:180'],
            'description' => ['required', 'string', 'min:5'],
            'discountLabel' => ['required', 'string', 'max:60'],
        ]);

        $id = 'promo-' . Str::random(6);
        $rawImg = trim((string) $request->input('imageUrl', ''));
        $safeImg = Str::startsWith($rawImg, '/src/assets/images/')
            ? $rawImg
            : '/src/assets/images/hero_cosmetics_atelier_1797450125862.jpg';

        $headline = trim($validated['headline']);
        $description = trim($validated['description']);

        DB::table('promotions')->insert([
            'id' => $id,
            'kicker' => trim((string) $request->input('kicker', 'عرض خاص')) ?: 'عرض خاص',
            'headline' => $headline,
            'description' => $description,
            'discount_label' => trim($validated['discountLabel']),
            'coupon_code' => strtoupper(trim((string) $request->input('couponCode', ''))),
            'target_category' => trim((string) $request->input('targetCategory', 'الكل')) ?: 'الكل',
            'product_id' => $request->input('productId'),
            'image_url' => $safeImg,
            'valid_until' => trim((string) $request->input('validUntil', '2026-12-31')) ?: '2026-12-31',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AureliaLogger::pushNotification(
            "إعلان عرض جديد: {$headline}",
            $description,
            'promo',
            'all',
            '*',
            '/offers'
        );
        AureliaLogger::recordActivity($request->user()->name, $request->user()->role, "نشر إعلان عرض: {$headline}");

        return response()->json(['promotion' => $this->formatPromo(DB::table('promotions')->where('id', $id)->first())], 201);
    }

    public function destroyPromotion(Request $request, string $id): JsonResponse
    {
        $promo = DB::table('promotions')->where('id', $id)->first();
        if (!$promo) {
            return response()->json(['message' => 'العرض غير موجود.'], 404);
        }

        DB::table('promotions')->where('id', $id)->delete();
        AureliaLogger::recordActivity($request->user()->name, $request->user()->role, "حذف العرض: {$promo->headline}");

        return response()->json(['message' => 'تم حذف الإعلان.']);
    }
}
