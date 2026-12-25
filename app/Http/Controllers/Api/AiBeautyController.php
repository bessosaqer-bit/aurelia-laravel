<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AiBeautyController extends Controller
{
    private function resolveLang(Request $request): bool
    {
        return $request->input('lang') !== 'en';
    }

    private function resolveGeminiKey(): string
    {
        return trim((string) config('aurelia.gemini_api_key', ''));
    }

    private function resolveGeminiModel(): string
    {
        $model = trim((string) config('aurelia.gemini_model', 'gemini-3.5-flash-lite'));
        return $model !== '' ? $model : 'gemini-3.5-flash-lite';
    }

    private function resolveGeminiEndpoint(): string
    {
        $base = rtrim(trim((string) config('aurelia.gemini_api_base', 'https://generativelanguage.googleapis.com/v1beta')), '/');
        return $base . '/interactions';
    }

    private function missingKeyResponse(bool $isAr): JsonResponse
    {
        return response()->json([
            'message' => $isAr
                ? 'خدمة الذكاء الاصطناعي غير مفعّلة حالياً. يرجى التأكد من إضافة مفتاح GEMINI_API_KEY في إعدادات الخادم (Settings > Secrets أو ملف .env).'
                : 'AI service is not configured yet. Please set GEMINI_API_KEY in Settings > Secrets or server .env.',
        ], 503);
    }

    private function resolveSafeImage(string $category, ?string $candidate): string
    {
        $clean = trim((string) $candidate);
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

    private function formatProductRow(object $row, string $aiReason = '', string $aiWhenToUse = ''): array
    {
        $image = $this->resolveSafeImage((string) ($row->category ?? ''), $row->image_url ?? '');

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
            'image' => $image,
            'imageUrl' => $image,
            'createdAt' => (string) $row->created_at,
            'aiReason' => $aiReason,
            'aiWhenToUse' => $aiWhenToUse,
        ];
    }

    /**
     * @return array{lines: string, map: array<string, object>}
     */
    private function loadCatalogContext(int $maxItems = 28): array
    {
        $rows = DB::table('products')
            ->where('stock', '>', 0)
            ->orderByDesc('featured')
            ->orderByDesc('created_at')
            ->limit(min($maxItems, 28))
            ->get();

        $lines = [];
        $map = [];
        foreach ($rows as $row) {
            $map[$row->id] = $row;
            $ingredients = json_decode($row->ingredients ?? '[]', true);
            $actives = is_array($ingredients) ? implode(', ', array_slice($ingredients, 0, 2)) : '';
            $lines[] = sprintf(
                '%s|%s|%s|%d|%s',
                $row->id,
                $row->name,
                $row->category ?? '',
                (int) $row->price,
                $actives
            );
        }

        return [
            'lines' => implode("\n", $lines),
            'map' => $map,
        ];
    }

    /**
     * @param  array<string, object>  $catalogMap
     * @param  mixed  $recommendations
     */
    private function hydrateAiProducts(array $catalogMap, mixed $recommendations, int $maxCount = 6): array
    {
        if (!is_array($recommendations)) {
            return [];
        }

        $seen = [];
        $out = [];
        foreach ($recommendations as $rec) {
            $pid = is_array($rec)
                ? trim((string) ($rec['productId'] ?? ''))
                : trim((string) $rec);

            if ($pid === '' || isset($seen[$pid])) {
                continue;
            }

            $row = $catalogMap[$pid] ?? DB::table('products')->where('id', $pid)->first();
            if (!$row) {
                continue;
            }

            $seen[$pid] = true;
            $reason = is_array($rec) ? trim((string) ($rec['reason'] ?? '')) : '';
            $whenToUse = is_array($rec) ? trim((string) ($rec['whenToUse'] ?? '')) : '';
            $out[] = $this->formatProductRow($row, $reason, $whenToUse);

            if (count($out) >= $maxCount) {
                break;
            }
        }

        return $out;
    }

    private function extractInteractionText(array $payload): string
    {
        if (!empty($payload['output_text']) && is_string($payload['output_text'])) {
            return trim($payload['output_text']);
        }

        $steps = $payload['steps'] ?? [];
        if (is_array($steps)) {
            for ($i = count($steps) - 1; $i >= 0; $i--) {
                $step = $steps[$i] ?? null;
                if (!is_array($step) || ($step['type'] ?? '') !== 'model_output') {
                    continue;
                }
                if (isset($step['text']) && is_string($step['text'])) {
                    return trim($step['text']);
                }
                $content = $step['content'] ?? [];
                if (is_array($content)) {
                    $chunks = [];
                    foreach ($content as $block) {
                        if (is_array($block) && ($block['type'] ?? '') === 'text' && isset($block['text'])) {
                            $chunks[] = (string) $block['text'];
                        }
                    }
                    $joined = trim(implode('', $chunks));
                    if ($joined !== '') {
                        return $joined;
                    }
                }
            }
        }

        return '';
    }

    /**
     * @param  string|array<int, array<string, mixed>>  $input
     * @param  array<string, mixed>  $schema
     * @return array{ok: true, data: array<string, mixed>}|array{ok: false, response: JsonResponse}
     */
    private function callGeminiJson(
        string $apiKey,
        string $systemInstruction,
        string|array $input,
        array $schema,
        bool $isAr,
        string $label
    ): array {
        $model = $this->resolveGeminiModel();
        $thinkingLevel = $model === 'gemini-3.5-flash-lite' ? 'minimal' : 'low';

        $body = [
            'model' => $model,
            'system_instruction' => $systemInstruction,
            'input' => $input,
            'generation_config' => [
                'thinking_level' => $thinkingLevel,
            ],
            'response_format' => [
                'type' => 'text',
                'mime_type' => 'application/json',
                'schema' => $schema,
            ],
            'store' => false,
        ];

        try {
            $response = Http::withHeaders([
                'x-goog-api-key' => $apiKey,
                'User-Agent' => 'aistudio-build',
                'Content-Type' => 'application/json',
            ])
                ->connectTimeout(10)
                ->timeout(30)
                ->post($this->resolveGeminiEndpoint(), $body);
        } catch (ConnectionException $e) {
            $errMsg = $e->getMessage();
            Log::error("{$label} Gemini connection error: {$errMsg}");

            $isSslError = stripos($errMsg, 'cURL error 60') !== false || stripos($errMsg, 'SSL certificate') !== false;
            $isTimeout = stripos($errMsg, 'cURL error 28') !== false || stripos($errMsg, 'timed out') !== false;

            if ($isSslError) {
                $message = $isAr
                    ? 'مشكلة شهادة SSL في PHP على Windows (cURL error 60). يرجى تفعيل ملف cacert.pem في إعداد curl.cainfo داخل php.ini ثم إعادة تشغيل السيرفر.'
                    : 'PHP SSL certificate error (cURL error 60). Configure curl.cainfo with cacert.pem in php.ini and restart the server.';
            } elseif ($isTimeout) {
                $message = $isAr
                    ? 'انتهت مهلة الاتصال بخدمة الذكاء الاصطناعي (cURL error 28). تأكدي من سرعة الإنترنت ثم أعيدي المحاولة.'
                    : 'AI service request timed out (cURL error 28). Check your internet connection and retry.';
            } else {
                $message = $isAr
                    ? 'تعذّر الاتصال بخدمة الذكاء الاصطناعي حالياً. راجعي آخر سطر في storage/logs/laravel.log لمعرفة السبب الدقيق.'
                    : 'Could not reach the AI service right now. Check storage/logs/laravel.log for details.';
            }

            return [
                'ok' => false,
                'response' => response()->json(['message' => $message], 502),
            ];
        }

        if (!$response->successful()) {
            $status = $response->status();
            $errText = $response->body();
            Log::error("{$label} Gemini API error ({$status}): {$errText}");

            if ($status === 403 || ($status === 400 && stripos($errText, 'API_KEY') !== false)) {
                return [
                    'ok' => false,
                    'response' => response()->json([
                        'message' => $isAr
                            ? 'تعذّر التحقق من مفتاح Gemini API. يرجى التحقق من المفتاح في إعدادات الخادم (Settings > Secrets أو .env).'
                            : 'Invalid or unauthorized Gemini API key. Please check Settings > Secrets or server .env.',
                    ], $status),
                ];
            }

            if ($status === 429) {
                return [
                    'ok' => false,
                    'response' => response()->json([
                        'message' => $isAr
                            ? 'تم تجاوز حد الطلبات مؤقتاً. يرجى الانتظار قليلاً والمحاولة مجدداً.'
                            : 'Rate limit reached. Please retry shortly.',
                    ], 429),
                ];
            }

            return [
                'ok' => false,
                'response' => response()->json([
                    'message' => $isAr
                        ? 'حدث خطأ أثناء الاتصال بخدمة التجميل الذكية. يرجى المحاولة مرة أخرى.'
                        : 'An error occurred while contacting the beauty AI service. Please try again.',
                ], 502),
            ];
        }

        $payload = $response->json();
        $rawText = is_array($payload) ? $this->extractInteractionText($payload) : '';
        if ($rawText === '') {
            return [
                'ok' => false,
                'response' => response()->json([
                    'message' => $isAr
                        ? 'لم يرجع الذكاء الاصطناعي نتيجة قابلة للقراءة. يرجى المحاولة مرة أخرى.'
                        : 'AI did not return a readable result. Please try again.',
                ], 502),
            ];
        }

        $parsed = json_decode($rawText, true);
        if (!is_array($parsed)) {
            return [
                'ok' => false,
                'response' => response()->json([
                    'message' => $isAr
                        ? 'تعذّر قراءة مخرجات التحليل. يرجى إعادة المحاولة.'
                        : 'Could not parse AI output. Please try again.',
                ], 502),
            ];
        }

        return ['ok' => true, 'data' => $parsed];
    }

    public function skinAnalyzer(Request $request): JsonResponse
    {
        $isAr = $this->resolveLang($request);
        $apiKey = $this->resolveGeminiKey();
        if ($apiKey === '' || $apiKey === 'MY_GEMINI_API_KEY') {
            return $this->missingKeyResponse($isAr);
        }

        $skinType = mb_substr(trim((string) $request->input('skinType', '')), 0, 60);
        if ($skinType === '') {
            return response()->json([
                'message' => $isAr ? 'يرجى اختيار نوع البشرة أولاً.' : 'Please select your skin type first.',
            ], 400);
        }

        $sensitivity = mb_substr(trim((string) $request->input('sensitivity', 'normal')), 0, 40);
        $goal = mb_substr(trim((string) $request->input('goal', '')), 0, 120);
        $climate = mb_substr(trim((string) $request->input('climate', '')), 0, 80);
        $notes = mb_substr(trim((string) $request->input('notes', '')), 0, 500);
        $rawConcerns = $request->input('concerns', []);
        $concerns = is_array($rawConcerns)
            ? array_slice(array_values(array_filter(array_map(fn ($c) => mb_substr(trim((string) $c), 0, 60), $rawConcerns))), 0, 8)
            : [];

        $imageBlock = null;
        $rawImage = trim((string) $request->input('imageData', ''));
        if ($rawImage !== '') {
            if (!preg_match('/^data:(image\/(?:jpeg|jpg|png|webp));base64,([A-Za-z0-9+\/=\s]+)$/', $rawImage, $matches)) {
                return response()->json([
                    'message' => $isAr
                        ? 'صيغة الصورة غير مدعومة. استخدمي JPG أو PNG أو WebP.'
                        : 'Unsupported image format. Please upload JPG, PNG, or WebP.',
                ], 400);
            }
            $cleanBase64 = preg_replace('/\s+/', '', $matches[2]) ?? '';
            if (strlen($cleanBase64) > 6 * 1024 * 1024) {
                return response()->json([
                    'message' => $isAr
                        ? 'حجم الصورة كبير جداً. الحد الأقصى 4 ميجابايت.'
                        : 'Image is too large. Maximum allowed size is 4MB.',
                ], 400);
            }
            $mime = $matches[1] === 'image/jpg' ? 'image/jpeg' : $matches[1];
            $imageBlock = [
                'type' => 'image',
                'mime_type' => $mime,
                'data' => $cleanBase64,
            ];
        }

        $catalog = $this->loadCatalogContext(60);

        $promptLines = array_filter([
            $isAr
                ? 'حلّل احتياجات البشرة التالية وقدّم خطة عناية تجميلية مخصصة باللغة العربية الفصحى الهادئة والواضحة:'
                : 'Analyze the following skincare profile and return a calm, luxury cosmetic routine in English:',
            "Skin type: {$skinType}",
            'Concerns: ' . (!empty($concerns) ? implode(', ', $concerns) : 'General radiance & balance'),
            "Sensitivity: {$sensitivity}",
            'Primary goal: ' . ($goal !== '' ? $goal : 'Healthy balanced glow'),
            'Climate: ' . ($climate !== '' ? $climate : 'Mediterranean / Moderate'),
            $notes !== '' ? "Extra notes: {$notes}" : '',
            $imageBlock !== null
                ? ($isAr
                    ? 'تم إرفاق صورة للوجه: لاحظ فقط المظهر التجميلي العام مثل اللمعان أو الجفاف الظاهري أو تفاوت المظهر دون أي تشخيص طبي.'
                    : 'A face photo is attached: note only visible cosmetic traits such as surface shine, apparent dryness, or uneven tone—never medical diagnosis.')
                : '',
            '',
            'Available Aurélia catalog (recommend 3 to 5 products using EXACT id values from this list only):',
            $catalog['lines'],
        ], fn ($line) => $line !== '');

        $promptText = implode("\n", $promptLines);
        $systemInstruction = $isAr
            ? 'أنت خبير عناية بالبشرة تجميلي لدى دار أوريليا لمستحضرات التجميل. قدّم توصيات تجميلية آمنة وواقعية وغير طبية فقط. لا تقدّم أي تشخيص طبي أو وعود علاجية. التزم باستخدام معرفات المنتجات (productId) الموجودة حرفياً في الكتالوج المرفق، واجعل جميع النصوص باللغة العربية.'
            : 'You are a luxury cosmetic skincare advisor at Aurélia Cosmetics. Provide safe, non-medical cosmetic guidance only—no medical diagnoses or disease claims. Only recommend productId values that exist verbatim in the provided catalog. Write all text in English.';

        $schema = [
            'type' => 'object',
            'properties' => [
                'skinProfileSummary' => ['type' => 'string', 'description' => 'Concise cosmetic assessment (2-3 sentences).'],
                'hydrationFocus' => ['type' => 'string', 'description' => 'Short hydration/barrier guidance (1 sentence).'],
                'morningRoutine' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'step' => ['type' => 'string'],
                            'category' => ['type' => 'string'],
                            'instruction' => ['type' => 'string'],
                        ],
                        'required' => ['step', 'category', 'instruction'],
                    ],
                ],
                'eveningRoutine' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'step' => ['type' => 'string'],
                            'category' => ['type' => 'string'],
                            'instruction' => ['type' => 'string'],
                        ],
                        'required' => ['step', 'category', 'instruction'],
                    ],
                ],
                'ingredientsToSeek' => ['type' => 'array', 'items' => ['type' => 'string']],
                'ingredientsToAvoid' => ['type' => 'array', 'items' => ['type' => 'string']],
                'lifestyleTips' => ['type' => 'array', 'items' => ['type' => 'string']],
                'recommendedProducts' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'productId' => ['type' => 'string'],
                            'reason' => ['type' => 'string'],
                            'whenToUse' => ['type' => 'string'],
                        ],
                        'required' => ['productId', 'reason', 'whenToUse'],
                    ],
                ],
            ],
            'required' => [
                'skinProfileSummary',
                'hydrationFocus',
                'morningRoutine',
                'eveningRoutine',
                'ingredientsToSeek',
                'ingredientsToAvoid',
                'lifestyleTips',
                'recommendedProducts',
            ],
        ];

        $input = $imageBlock !== null
            ? [$imageBlock, ['type' => 'text', 'text' => $promptText]]
            : $promptText;

        $result = $this->callGeminiJson($apiKey, $systemInstruction, $input, $schema, $isAr, 'Skin analyzer');
        if (!$result['ok']) {
            return $result['response'];
        }

        $parsed = $result['data'];
        return response()->json([
            'analysis' => [
                'skinProfileSummary' => (string) ($parsed['skinProfileSummary'] ?? ''),
                'hydrationFocus' => (string) ($parsed['hydrationFocus'] ?? ''),
                'morningRoutine' => is_array($parsed['morningRoutine'] ?? null) ? array_slice($parsed['morningRoutine'], 0, 5) : [],
                'eveningRoutine' => is_array($parsed['eveningRoutine'] ?? null) ? array_slice($parsed['eveningRoutine'], 0, 5) : [],
                'ingredientsToSeek' => is_array($parsed['ingredientsToSeek'] ?? null) ? array_slice($parsed['ingredientsToSeek'], 0, 8) : [],
                'ingredientsToAvoid' => is_array($parsed['ingredientsToAvoid'] ?? null) ? array_slice($parsed['ingredientsToAvoid'], 0, 8) : [],
                'lifestyleTips' => is_array($parsed['lifestyleTips'] ?? null) ? array_slice($parsed['lifestyleTips'], 0, 5) : [],
            ],
            'products' => $this->hydrateAiProducts($catalog['map'], $parsed['recommendedProducts'] ?? [], 5),
        ]);
    }

    public function beautyAdvisor(Request $request): JsonResponse
    {
        $isAr = $this->resolveLang($request);
        $apiKey = $this->resolveGeminiKey();
        if ($apiKey === '' || $apiKey === 'MY_GEMINI_API_KEY') {
            return $this->missingKeyResponse($isAr);
        }

        $occasion = mb_substr(trim((string) $request->input('occasion', '')), 0, 80);
        $undertone = mb_substr(trim((string) $request->input('undertone', '')), 0, 60);
        $focus = mb_substr(trim((string) $request->input('focus', 'full')), 0, 60);
        $budgetRaw = (float) $request->input('budgetIls', 600);
        $budgetIls = max(0, min(10000, $budgetRaw > 0 ? $budgetRaw : 600));
        $question = mb_substr(trim((string) $request->input('question', '')), 0, 500);

        if ($occasion === '' && $question === '') {
            return response()->json([
                'message' => $isAr ? 'يرجى اختيار المناسبة أو كتابة سؤالك أولاً.' : 'Please select an occasion or enter your question.',
            ], 400);
        }

        $catalog = $this->loadCatalogContext(70);

        $promptText = implode("\n", array_filter([
            $isAr
                ? 'بصفتك مستشار تجميل فوري لدى دار أوريليا، قدّم إرشاداً عملياً وراقياً ومختصراً باللغة العربية:'
                : "As Aurélia's Instant Beauty Advisor, deliver refined, practical cosmetic guidance in English:",
            $occasion !== '' ? "Occasion: {$occasion}" : '',
            $undertone !== '' ? "Skin undertone: {$undertone}" : '',
            "Focus: {$focus}",
            "Approximate total budget: {$budgetIls} ILS",
            $question !== '' ? "User question: {$question}" : '',
            '',
            'Available Aurélia catalog (recommend 3 to 5 products using EXACT id values only):',
            $catalog['lines'],
        ], fn ($line) => $line !== ''));

        $systemInstruction = $isAr
            ? 'أنت مستشار تجميل فوري لدى دار أوريليا لمستحضرات التجميل. قدّم نصائح تجميلية وألوان متناسقة وخطوات تطبيق عملية باللغة العربية الفصحى الهادئة. استخدم فقط معرفات المنتجات (productId) الموجودة حرفياً في الكتالوج، والتزم بحد الميزانية التقريبي قدر الإمكان. لا تقدّم أي تشخيص طبي.'
            : "You are Aurélia Cosmetics' Instant Beauty Advisor. Give concise, editorial shade harmony, application order, and routine advice in English. Only reference exact productId values from the provided catalog, respecting the approximate budget. Cosmetic advice only.";

        $schema = [
            'type' => 'object',
            'properties' => [
                'lookTitle' => ['type' => 'string'],
                'summary' => ['type' => 'string'],
                'shadePaletteAdvice' => ['type' => 'string'],
                'applicationSteps' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'title' => ['type' => 'string'],
                            'detail' => ['type' => 'string'],
                        ],
                        'required' => ['title', 'detail'],
                    ],
                ],
                'proTips' => ['type' => 'array', 'items' => ['type' => 'string']],
                'recommendedProducts' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'productId' => ['type' => 'string'],
                            'reason' => ['type' => 'string'],
                            'whenToUse' => ['type' => 'string'],
                        ],
                        'required' => ['productId', 'reason', 'whenToUse'],
                    ],
                ],
            ],
            'required' => ['lookTitle', 'summary', 'shadePaletteAdvice', 'applicationSteps', 'proTips', 'recommendedProducts'],
        ];

        $result = $this->callGeminiJson($apiKey, $systemInstruction, $promptText, $schema, $isAr, 'Beauty advisor');
        if (!$result['ok']) {
            return $result['response'];
        }

        $parsed = $result['data'];
        return response()->json([
            'advice' => [
                'lookTitle' => (string) ($parsed['lookTitle'] ?? ''),
                'summary' => (string) ($parsed['summary'] ?? ''),
                'shadePaletteAdvice' => (string) ($parsed['shadePaletteAdvice'] ?? ''),
                'applicationSteps' => is_array($parsed['applicationSteps'] ?? null) ? array_slice($parsed['applicationSteps'], 0, 6) : [],
                'proTips' => is_array($parsed['proTips'] ?? null) ? array_slice($parsed['proTips'], 0, 5) : [],
            ],
            'products' => $this->hydrateAiProducts($catalog['map'], $parsed['recommendedProducts'] ?? [], 5),
        ]);
    }

    public function recommendations(Request $request): JsonResponse
    {
        $isAr = $this->resolveLang($request);
        $apiKey = $this->resolveGeminiKey();
        if ($apiKey === '' || $apiKey === 'MY_GEMINI_API_KEY') {
            return $this->missingKeyResponse($isAr);
        }

        $skinType = mb_substr(trim((string) $request->input('skinType', '')), 0, 60);
        $budgetRaw = (float) $request->input('budgetIls', 500);
        $budgetIls = max(50, min(10000, $budgetRaw > 0 ? $budgetRaw : 500));

        $cleanList = function (mixed $raw, int $maxItems, int $maxLen): array {
            if (!is_array($raw)) {
                return [];
            }
            return array_slice(
                array_values(array_filter(array_map(fn ($v) => mb_substr(trim((string) $v), 0, $maxLen), $raw))),
                0,
                $maxItems
            );
        };

        $preferredCategories = $cleanList($request->input('preferredCategories', []), 6, 60);
        $wishlistNames = $cleanList($request->input('wishlistNames', []), 10, 80);
        $cartNames = $cleanList($request->input('cartNames', []), 10, 80);

        $catalog = $this->loadCatalogContext(70);

        $promptText = implode("\n", array_filter([
            $isAr
                ? 'استناداً إلى تفضيلات المستخدمة ومفضلتها وحقيبتها، اقترح مجموعة توصيات مخصصة متكاملة من كتالوج أوريليا باللغة العربية:'
                : "Based on the shopper's profile, wishlist, and bag signals, curate a personalized product edit from Aurélia in English:",
            $skinType !== '' ? "Skin type: {$skinType}" : '',
            "Max budget per bundle hint: {$budgetIls} ILS",
            !empty($preferredCategories) ? 'Preferred categories: ' . implode(', ', $preferredCategories) : '',
            !empty($wishlistNames) ? 'Saved wishlist items: ' . implode(', ', $wishlistNames) : '',
            !empty($cartNames) ? 'Items already in bag (avoid duplicating exact same product; pick complements): ' . implode(', ', $cartNames) : '',
            '',
            'Available Aurélia catalog (recommend 4 to 6 products using EXACT id values only):',
            $catalog['lines'],
        ], fn ($line) => $line !== ''));

        $systemInstruction = $isAr
            ? 'أنت محرك توصيات مخصص لدى دار أوريليا لمستحضرات التجميل. اختر مستحضرات تكمّل ما لدى المستخدمة في حقيبتها ومفضلتها وتناسب نوع بشرتها وميزانيتها. استخدم معرفات المنتجات (productId) الموجودة حرفياً فقط واكتب الأسباب بإيجاز ووضوح بالعربية.'
            : "You are Aurélia Cosmetics' Personalized Recommendation Engine. Curate complementary items matching the shopper's skin type, wishlist, bag, and budget. Only use exact productId values from the catalog and keep match reasons crisp and concise in English.";

        $schema = [
            'type' => 'object',
            'properties' => [
                'editTitle' => ['type' => 'string'],
                'rationale' => ['type' => 'string'],
                'recommendedProducts' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'productId' => ['type' => 'string'],
                            'reason' => ['type' => 'string'],
                            'whenToUse' => ['type' => 'string'],
                        ],
                        'required' => ['productId', 'reason', 'whenToUse'],
                    ],
                ],
            ],
            'required' => ['editTitle', 'rationale', 'recommendedProducts'],
        ];

        $result = $this->callGeminiJson($apiKey, $systemInstruction, $promptText, $schema, $isAr, 'Recommendations engine');
        if (!$result['ok']) {
            return $result['response'];
        }

        $parsed = $result['data'];
        return response()->json([
            'editTitle' => (string) ($parsed['editTitle'] ?? ''),
            'rationale' => (string) ($parsed['rationale'] ?? ''),
            'products' => $this->hydrateAiProducts($catalog['map'], $parsed['recommendedProducts'] ?? [], 6),
        ]);
    }

    public function beautyAssistant(Request $request): JsonResponse
    {
        $isAr = $this->resolveLang($request);
        $apiKey = $this->resolveGeminiKey();
        if ($apiKey === '' || $apiKey === 'MY_GEMINI_API_KEY') {
            return $this->missingKeyResponse($isAr);
        }

        $rawMessages = $request->input('messages', []);
        if (!is_array($rawMessages)) {
            $rawMessages = [];
        }

        $cleaned = [];
        foreach (array_slice($rawMessages, -8) as $m) {
            if (!is_array($m)) {
                continue;
            }
            $text = mb_substr(trim((string) ($m['text'] ?? '')), 0, 600);
            if ($text === '') {
                continue;
            }
            $role = ($m['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
            $cleaned[] = [
                'role' => $role,
                'text' => $text,
            ];
        }

        if (empty($cleaned)) {
            return response()->json([
                'message' => $isAr ? 'يرجى كتابة رسالتك أولاً.' : 'Please enter a message first.',
            ], 400);
        }

        $catalog = $this->loadCatalogContext(60);
        $conversationLines = array_map(
            fn ($m) => ($m['role'] === 'assistant' ? 'Assistant' : 'Customer') . ': ' . $m['text'],
            $cleaned
        );

        $promptText = implode("\n", [
            'Available Aurélia catalog (only cite productId values from this list when helpful):',
            $catalog['lines'],
            '',
            'Conversation history:',
            implode("\n", $conversationLines),
            '',
            $isAr
                ? 'أجب على آخر رسالة من العميلة بلغة عربية دافئة ومختصرة وواضحة (2-4 جمل)، واقترح حتى 3 منتجات مناسبة إن لزم.'
                : "Reply warmly and concisely (2-4 sentences) to the customer's latest message in English, and suggest up to 3 relevant products if helpful.",
        ]);

        $systemInstruction = $isAr
            ? 'أنت مساعد الجمال الشخصي في متجر أوريليا لمستحضرات التجميل (الأسعار بالشيكل ₪). ساعدي العميلات في اختيار المكياج والعناية وتنسيق الألوان ومعلومات الشحن المجاني فوق 350 ₪ وكوبون GLOW20 (خصم 20% على العناية بالبشرة) بأسلوب راقٍ ومختصر وغير طبي.'
            : "You are Aurélia Cosmetics' Personal Beauty Assistant (prices in ILS ₪). Help shoppers pick skincare, makeup shades, routines, plus store perks (free shipping over 350 ₪, promo code GLOW20 for 20% off skincare). Keep replies warm, concise, and non-medical.";

        $schema = [
            'type' => 'object',
            'properties' => [
                'reply' => ['type' => 'string'],
                'suggestedProducts' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'productId' => ['type' => 'string'],
                            'reason' => ['type' => 'string'],
                        ],
                        'required' => ['productId', 'reason'],
                    ],
                ],
            ],
            'required' => ['reply', 'suggestedProducts'],
        ];

        $result = $this->callGeminiJson($apiKey, $systemInstruction, $promptText, $schema, $isAr, 'Beauty assistant');
        if (!$result['ok']) {
            return $result['response'];
        }

        $parsed = $result['data'];
        return response()->json([
            'reply' => (string) ($parsed['reply'] ?? ''),
            'products' => $this->hydrateAiProducts($catalog['map'], $parsed['suggestedProducts'] ?? [], 3),
        ]);
    }
}
