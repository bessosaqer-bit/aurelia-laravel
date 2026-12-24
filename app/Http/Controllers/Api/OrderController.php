<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AureliaLogger;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OrderController extends Controller
{
    private const STATUS_LABELS = [
        'pending' => 'قيد المراجعة',
        'processing' => 'قيد التجهيز',
        'shipped' => 'تم الشحن',
        'delivered' => 'تم التوصيل',
        'cancelled' => 'ملغي',
    ];

    private const PAYMENT_LABELS = [
        'cod' => 'الدفع عند الاستلام',
        'card' => 'بطاقة مدى / ائتمانية',
        'jawali_pay' => 'محفظة جوال باي',
        'paypal' => 'باي بال (PayPal)',
        'bank_transfer' => 'حساب بنكي (تحويل)',
    ];

    private function formatOrder(object $order): array
    {
        $items = DB::table('order_items')->where('order_id', $order->id)->get()->map(fn ($i) => [
            'productId' => $i->product_id,
            'name' => $i->name,
            'price' => (int) $i->price,
            'quantity' => (int) $i->quantity,
            'volume' => $i->volume,
        ])->values()->all();

        return [
            'id' => $order->id,
            'orderNumber' => $order->order_number,
            'userId' => $order->user_id,
            'customerName' => $order->customer_name,
            'customerEmail' => $order->customer_email,
            'phone' => $order->phone,
            'city' => $order->city,
            'address' => $order->address,
            'paymentMethod' => $order->payment_method,
            'paymentDetails' => $order->payment_details,
            'items' => $items,
            'subtotal' => (int) $order->subtotal,
            'discountAmount' => (int) $order->discount_amount,
            'couponCode' => $order->coupon_code,
            'shippingFee' => (int) $order->shipping_fee,
            'total' => (int) $order->total,
            'status' => $order->status,
            'createdAt' => (string) $order->created_at,
            'updatedAt' => (string) $order->updated_at,
        ];
    }

    private function jsonError(string $message, int $status): never
    {
        throw new HttpResponseException(response()->json(['message' => $message], $status));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.productId' => ['required', 'string'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:20'],
            'customerName' => ['required', 'string', 'min:2', 'max:120'],
            'customerEmail' => ['nullable', 'email', 'max:160'],
            'phone' => ['required', 'string', 'min:7', 'max:40'],
            'city' => ['required', 'string', 'max:80'],
            'address' => ['required', 'string', 'min:4', 'max:255'],
            'paymentMethod' => ['required', 'in:cod,card,jawali_pay,paypal,bank_transfer'],
        ]);

        $paymentMethod = $validated['paymentMethod'];
        $walletDigits = preg_replace('/\D/', '', (string) $request->input('walletPhone', ''));
        $paypalEmail = mb_strtolower(trim((string) $request->input('paypalEmail', '')));
        $bankReference = trim((string) $request->input('bankReference', ''));
        $bankDigits = preg_replace('/\D/', '', (string) $request->input('bankPhone', ''));

        if ($paymentMethod === 'jawali_pay' && (strlen($walletDigits) < 8 || strlen($walletDigits) > 15)) {
            return response()->json(['message' => 'يرجى إدخال رقم محفظة جوال باي صحيح (8 أرقام على الأقل).'], 400);
        }
        if ($paymentMethod === 'paypal' && !filter_var($paypalEmail, FILTER_VALIDATE_EMAIL)) {
            return response()->json(['message' => 'يرجى إدخال بريد إلكتروني صحيح لحساب PayPal.'], 400);
        }
        if ($paymentMethod === 'bank_transfer' && (mb_strlen($bankReference) < 3 || mb_strlen($bankReference) > 80 || strlen($bankDigits) < 8 || strlen($bankDigits) > 15)) {
            return response()->json(['message' => 'يرجى إدخال رقم الهاتف ومرجع التحويل البنكي بشكل صحيح.'], 400);
        }

        $paymentDetails = match ($paymentMethod) {
            'cod' => self::PAYMENT_LABELS['cod'],
            'card' => self::PAYMENT_LABELS['card'],
            'jawali_pay' => 'محفظة جوال باي (****' . substr($walletDigits, -4) . ')',
            'paypal' => "PayPal ({$paypalEmail})",
            'bank_transfer' => 'تحويل بنكي (' . $bankReference . ' · هاتف ****' . substr($bankDigits, -4) . ')',
        };

        $order = DB::transaction(function () use ($request, $validated, $paymentMethod, $paymentDetails) {
            $subtotal = 0;
            $lineItems = [];
            $evalItems = [];

            foreach ($validated['items'] as $raw) {
                $product = DB::table('products')->where('id', $raw['productId'])->lockForUpdate()->first();
                if (!$product) {
                    $this->jsonError('أحد المنتجات المختارة غير متاح حالياً.', 404);
                }
                if ($product->stock < $raw['quantity']) {
                    $this->jsonError("الكمية المطلوبة من \"{$product->name}\" تتجاوز المخزون المتاح ({$product->stock}).", 409);
                }
                DB::table('products')->where('id', $product->id)->decrement('stock', $raw['quantity']);
                $lineTotal = $product->price * $raw['quantity'];
                $subtotal += $lineTotal;
                $lineItems[] = [
                    'product_id' => $product->id,
                    'name' => $product->name,
                    'price' => $product->price,
                    'quantity' => $raw['quantity'],
                    'volume' => $product->volume,
                ];
                $evalItems[] = ['category' => $product->category, 'lineTotal' => $lineTotal];
            }

            $discount = 0;
            $appliedCoupon = null;
            $couponCode = strtoupper(trim((string) $request->input('couponCode', '')));
            if ($couponCode !== '') {
                $today = date('Y-m-d');
                $coupon = DB::table('coupons')->where('code', $couponCode)->lockForUpdate()->first();
                if (!$coupon || !$coupon->active || (!empty($coupon->expires_at) && $coupon->expires_at < $today)) {
                    $this->jsonError('كود الخصم غير صالح أو منتهي الصلاحية.', 400);
                }
                if ($subtotal < $coupon->min_order) {
                    $this->jsonError("الحد الأدنى لاستخدام الكود {$coupon->code} هو {$coupon->min_order} ر.س.", 400);
                }

                $eligibleSubtotal = $coupon->category === 'الكل'
                    ? $subtotal
                    : collect($evalItems)->where('category', $coupon->category)->sum('lineTotal');

                if ($eligibleSubtotal <= 0) {
                    $this->jsonError("هذا الكوبون مخصص لمستحضرات فئة \"{$coupon->category}\" فقط.", 400);
                }

                $discount = $coupon->discount_type === 'percent'
                    ? (int) round(($eligibleSubtotal * $coupon->discount_value) / 100)
                    : (int) min($eligibleSubtotal, $coupon->discount_value);
                $discount = max(0, min($subtotal, $discount));
                $appliedCoupon = $coupon->code;
                DB::table('coupons')->where('id', $coupon->id)->increment('usage_count');
            }

            $shippingFee = $subtotal >= 350 ? 0 : 25;
            $total = max(0, $subtotal - $discount) + $shippingFee;
            $orderId = 'ord-' . Str::random(8);

            $highestNum = DB::table('orders')->lockForUpdate()->pluck('order_number')->reduce(function ($max, $val) {
                $num = (int) preg_replace('/\D/', '', (string) $val);
                return $num > $max ? $num : $max;
            }, 1040);
            $orderNumber = 'AUR-' . ($highestNum + 1);

            $user = $request->user('sanctum');
            $customerName = trim($validated['customerName']);
            $paymentLabel = self::PAYMENT_LABELS[$paymentMethod];

            DB::table('orders')->insert([
                'id' => $orderId,
                'order_number' => $orderNumber,
                'user_id' => $user ? $user->id : 'guest',
                'customer_name' => $customerName,
                'customer_email' => trim((string) ($validated['customerEmail'] ?? $user?->email ?? '')),
                'phone' => trim($validated['phone']),
                'city' => trim($validated['city']),
                'address' => trim($validated['address']),
                'payment_method' => $paymentMethod,
                'payment_details' => $paymentDetails,
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
                'coupon_code' => $appliedCoupon,
                'shipping_fee' => $shippingFee,
                'total' => $total,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($lineItems as $item) {
                DB::table('order_items')->insert(array_merge($item, ['order_id' => $orderId]));
            }

            if ($user) {
                AureliaLogger::pushNotification(
                    "تم استلام طلبك #{$orderNumber}",
                    "شكراً لاختيارك أوريليا. إجمالي الطلب {$total} ر.س ({$paymentLabel}) وحالته الآن: قيد المراجعة.",
                    'order',
                    'user',
                    $user->id,
                    '/profile'
                );
            }
            $orderKind = $user ? 'جديد' : 'مباشر (زائر)';
            AureliaLogger::pushNotification(
                "طلب {$orderKind} #{$orderNumber}",
                "قام {$customerName} بإتمام طلب بقيمة {$total} ر.س عبر {$paymentLabel}.",
                'order',
                'role',
                'manager',
                '/manager'
            );
            AureliaLogger::recordActivity(
                $user ? $user->name : "{$customerName} (زائر)",
                $user ? $user->role : 'system',
                "إنشاء طلب جديد #{$orderNumber} بقيمة {$total} ر.س ({$paymentLabel})"
            );

            return DB::table('orders')->where('id', $orderId)->first();
        });

        return response()->json(['order' => $this->formatOrder($order)], 201);
    }

    public function myOrders(Request $request): JsonResponse
    {
        $orders = DB::table('orders')
            ->where('user_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($o) => $this->formatOrder($o));

        return response()->json(['orders' => $orders]);
    }

    public function index(): JsonResponse
    {
        $orders = DB::table('orders')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($o) => $this->formatOrder($o));

        return response()->json(['orders' => $orders]);
    }

    public function updateStatus(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:pending,processing,shipped,delivered,cancelled'],
        ]);

        $order = DB::table('orders')->where('id', $id)->first();
        if (!$order) {
            return response()->json(['message' => 'الطلب غير موجود.'], 404);
        }

        $status = $validated['status'];
        $statusLabel = self::STATUS_LABELS[$status];

        DB::table('orders')->where('id', $id)->update([
            'status' => $status,
            'updated_at' => now(),
        ]);

        if (!empty($order->user_id) && $order->user_id !== 'guest') {
            AureliaLogger::pushNotification(
                "تحديث حالة الطلب #{$order->order_number}",
                "أصبحت حالة طلبك الآن: {$statusLabel}.",
                'order',
                'user',
                $order->user_id,
                '/profile'
            );
        }
        AureliaLogger::recordActivity(
            $request->user()->name,
            $request->user()->role,
            "تحديث حالة الطلب #{$order->order_number} إلى {$statusLabel}"
        );

        return response()->json(['order' => $this->formatOrder(DB::table('orders')->where('id', $id)->first())]);
    }
}
