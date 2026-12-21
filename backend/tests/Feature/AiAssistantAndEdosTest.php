<?php

namespace Tests\Feature;

use App\Services\Ai\GeminiProxyService;
use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiAssistantAndEdosTest extends TestCase
{
    use RefreshDatabase;

    private function loginAs(string $email): string
    {
        return $this->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => 'password123',
        ])->json('token');
    }

    private function enableAiViaProvider(int $reqLimit = 10, int $maxChars = 500): void
    {
        config(['services.provider.master_key' => 'provider-secret']);
        $this->withHeader('X-Provider-Key', 'provider-secret')
            ->postJson('/api/v1/provider/features', [
                'addon_features' => ['ai_assistant' => true],
                'ai_monthly_request_limit' => $reqLimit,
                'ai_monthly_token_limit' => 100000,
                'ai_max_input_chars' => $maxChars,
            ])->assertStatus(200);
    }

    public function test_ai_requires_provider_licensing_and_enforces_edos_guards_cache_and_approval(): void
    {
        $this->seed(InitialErpSeeder::class);
        Cache::flush();
        config(['queue.default' => 'sync']);

        $supervisorToken = $this->loginAs('supervisor@madar.edu');
        $studentToken = $this->loginAs('student@madar.edu');

        // Disabled by default -> 403
        $this->withToken($supervisorToken)->postJson('/api/v1/ai/generate', [
            'course_id' => 1,
            'action_type' => 'flashcards',
            'source_text' => str_repeat('شرح درس النهايات والاتصال في التفاضل. ', 2),
        ])->assertStatus(403);

        // Provider enables AI add-on with strict EDoS quotas
        $this->enableAiViaProvider(reqLimit: 5, maxChars: 500);

        // Students can never trigger AI generation -> 403
        $this->withToken($studentToken)->postJson('/api/v1/ai/generate', [
            'course_id' => 1,
            'action_type' => 'flashcards',
            'source_text' => 'النهاية تصف سلوك الدالة عند الاقتراب من نقطة محددة.',
        ])->assertStatus(403);

        // Input longer than maxChars (500) -> 422 before touching Gemini API
        Http::swap(new HttpFactory());
        Http::preventStrayRequests();
        $this->withToken($supervisorToken)->postJson('/api/v1/ai/generate', [
            'course_id' => 1,
            'action_type' => 'flashcards',
            'source_text' => str_repeat('أ', 550),
        ])->assertStatus(422);
        Http::assertNothingSent();

        // Configure Gemini test key & mock response
        Http::swap(new HttpFactory());
        Http::preventStrayRequests();
        config(['services.gemini.api_key' => 'test-gemini-secret-key']);
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'flashcards' => [
                                    ['front_text' => 'ما المقصود بنهاية الدالة؟', 'back_text' => 'القيمة التي تقترب منها الدالة عند اقتراب س من قيمة معينة.'],
                                    ['front_text' => 'متى تكون الدالة متصلة؟', 'back_text' => 'عندما تساوي قيمة الدالة قيمتها النهائية عند النقطة.'],
                                ],
                            ], JSON_UNESCAPED_UNICODE),
                        ]],
                    ],
                ]],
                'usageMetadata' => [
                    'promptTokenCount' => 120,
                    'candidatesTokenCount' => 95,
                ],
            ], 200),
        ]);

        $sourceText = 'درس النهايات والاتصال: تقترب الدالة ق(س) من ل كلما اقتربت س من أ دون اشتراط تساويها.';

        $genRes = $this->withToken($supervisorToken)->postJson('/api/v1/ai/generate', [
            'course_id' => 1,
            'action_type' => 'flashcards',
            'source_text' => $sourceText,
        ])->assertStatus(201)->assertJsonPath('cached', false);

        $genId = $genRes->json('generation.id');

        // Verify Gemini API key was sent ONLY in x-goog-api-key header, never in URL query string
        Http::assertSent(function ($request) {
            return $request->hasHeader('x-goog-api-key', 'test-gemini-secret-key')
                && !str_contains($request->url(), 'test-gemini-secret-key')
                && ($request['generationConfig']['maxOutputTokens'] ?? 0) <= 2048;
        });

        // Student CANNOT see unapproved AI flashcards yet
        $this->withToken($studentToken)->getJson('/api/v1/portal/overview')
            ->assertStatus(200)
            ->assertJsonCount(0, 'courses.0.flashcards');

        // Repeat identical request -> served from Generate-Once DB Cache with 0 new external calls
        $this->withToken($supervisorToken)->postJson('/api/v1/ai/generate', [
            'course_id' => 1,
            'action_type' => 'flashcards',
            'source_text' => $sourceText,
        ])->assertStatus(200)->assertJsonPath('cached', true);

        Http::assertSentCount(1);

        // Teacher approves draft -> flashcards become visible to Student
        $this->withToken($supervisorToken)->postJson("/api/v1/ai/generations/{$genId}/approve")
            ->assertStatus(200)
            ->assertJsonPath('applied_count', 2);

        $this->withToken($studentToken)->getJson('/api/v1/portal/overview')
            ->assertStatus(200)
            ->assertJsonCount(2, 'courses.0.flashcards');

        // Upload a Course PDF and run AI Exam Question generation directly on the PDF
        $pdfBytes = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF";
        $matId = $this->withToken($supervisorToken)->postJson('/api/v1/courses/1/materials', [
            'title' => 'مذكرة التفاضل PDF',
            'file_name' => 'calculus.pdf',
            'pdf_base64' => base64_encode($pdfBytes),
        ])->assertStatus(201)->json('id');

        Http::swap(new HttpFactory());
        Http::preventStrayRequests();
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'questions' => [[
                                'question_type' => 'mcq',
                                'question_text' => 'ما مشتقة س^3؟',
                                'options' => ['3س^2', 'س^2', '3س', 'صفر'],
                                'correct_answer' => '3س^2',
                                'marks' => 2,
                            ]],
                        ], JSON_UNESCAPED_UNICODE),
                    ]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 300, 'candidatesTokenCount' => 70],
            ], 200),
        ]);

        $this->withToken($supervisorToken)->postJson('/api/v1/ai/generate', [
            'course_id' => 1,
            'material_id' => $matId,
            'action_type' => 'exam_questions',
            'question_count' => 1,
        ])->assertStatus(201)->assertJsonPath('generation.material_id', $matId);

        Http::assertSent(function ($request) {
            $parts = $request['contents'][0]['parts'] ?? [];
            return count($parts) === 2 && ($parts[1]['inline_data']['mime_type'] ?? '') === 'application/pdf';
        });
    }

    public function test_ai_monthly_quota_cap_and_circuit_breaker_protect_against_edos(): void
    {
        $this->seed(InitialErpSeeder::class);
        Cache::flush();
        config(['queue.default' => 'sync']);

        // Allow only 1 request per month
        $this->enableAiViaProvider(reqLimit: 1, maxChars: 2000);
        config(['services.gemini.api_key' => 'test-gemini-secret-key']);
        $supervisorToken = $this->loginAs('supervisor@madar.edu');

        // Simulate 3 upstream failures -> refunds failed slot and trips Circuit Breaker
        Http::preventStrayRequests();
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'upstream down'], 500),
        ]);

        for ($i = 1; $i <= 3; $i++) {
            $this->withToken($supervisorToken)->postJson('/api/v1/ai/generate', [
                'course_id' => 1,
                'action_type' => 'divide_lessons',
                'source_text' => "محتوى تجريبي مختلف رقم {$i} لاختبار قاطع الدائرة الكهربائية للذكاء الاصطناعي.",
            ])->assertStatus(502)->assertJsonPath('generation.status', 'failed');
        }

        $this->assertTrue(GeminiProxyService::isCircuitOpen());

        // While circuit is open -> 503 immediately with 0 outbound HTTP calls
        Http::swap(new HttpFactory());
        Http::preventStrayRequests();
        $this->withToken($supervisorToken)->postJson('/api/v1/ai/generate', [
            'course_id' => 1,
            'action_type' => 'divide_lessons',
            'source_text' => 'محتوى رابع يجب منعه فورا لأن قاطع الدائرة مفتوح لحماية الرصيد.',
        ])->assertStatus(503);
        Http::assertNothingSent();

        // Reset circuit & switch to supervisor user (fresh per-user rate limit) to test institution monthly quota 429
        Cache::flush();
        $supervisorToken = $this->loginAs('supervisor@madar.edu');
        Http::swap(new HttpFactory());
        Http::preventStrayRequests();
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => '{"lessons":[{"unit_name":"و1","title":"د1","content_summary":"ملخص","lesson_order":1}]}']]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 50, 'candidatesTokenCount' => 40],
            ], 200),
        ]);

        $this->withToken($supervisorToken)->postJson('/api/v1/ai/generate', [
            'course_id' => 1,
            'action_type' => 'divide_lessons',
            'source_text' => 'النص الأول لاستهلاك الطلب الوحيد المتاح في الحصة الشهرية الحالية.',
        ])->assertStatus(201)->assertJsonPath('generation.status', 'draft');

        $this->withToken($supervisorToken)->postJson('/api/v1/ai/generate', [
            'course_id' => 1,
            'action_type' => 'divide_lessons',
            'source_text' => 'النص الثاني مختلف ويجب حظره لتجاوز الحصة الشهرية للمؤسسة.',
        ])->assertStatus(429);
    }

    public function test_ai_falls_back_to_flash_lite_when_primary_model_returns_503(): void
    {
        $this->seed(InitialErpSeeder::class);
        Cache::flush();
        config(['queue.default' => 'sync']);
        config(['services.gemini.api_key' => 'test-gemini-secret-key']);
        config(['services.gemini.model' => 'gemini-3.8-flash']);
        $this->enableAiViaProvider(reqLimit: 5, maxChars: 2000);

        $supervisorToken = $this->loginAs('supervisor@madar.edu');

        Http::swap(new HttpFactory());
        Http::preventStrayRequests();
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.8-flash:generateContent' => Http::response(['error' => ['code' => 503]], 503),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-flash-lite-latest:generateContent' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => '{"summary":"ملخص احتياطي ناجح","key_points":["نقطة 1"]}']]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 45, 'candidatesTokenCount' => 25],
            ], 200),
        ]);

        $this->withToken($supervisorToken)->postJson('/api/v1/ai/generate', [
            'course_id' => 1,
            'action_type' => 'lesson_summary',
            'source_text' => 'نص تجريبي لاختبار التحويل التلقائي عند انشغال النموذج الأساسي.',
        ])->assertStatus(201)
            ->assertJsonPath('generation.status', 'draft')
            ->assertJsonPath('generation.model_name', 'gemini-flash-lite-latest');
    }

    public function test_ai_reflects_into_exams_question_bank_and_student_limited_lesson_ai(): void
    {
        $this->seed(InitialErpSeeder::class);
        Cache::flush();
        config(['queue.default' => 'sync']);
        config(['services.gemini.api_key' => 'test-gemini-secret-key']);
        $this->enableAiViaProvider(reqLimit: 20, maxChars: 4000);

        $supervisorToken = $this->loginAs('supervisor@madar.edu');
        $studentToken = $this->loginAs('student@madar.edu');
        $guardianToken = $this->loginAs('guardian@madar.edu');

        // Create exam
        $examId = $this->withToken($supervisorToken)->postJson('/api/v1/exams', [
            'branch_id' => 1,
            'title' => 'امتحان النهايات الأول',
            'subject_name' => 'الرياضيات المتقدمة',
            'grade_level' => 'الثالث الثانوي',
        ])->assertStatus(201)->json('id');

        Http::swap(new HttpFactory());
        Http::preventStrayRequests();
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'questions' => [[
                                'question_type' => 'mcq',
                                'question_text' => 'نهاية (س^2 - 1)/(س - 1) عند س->1 تساوي؟',
                                'options' => ['0', '1', '2', 'غير معرفة'],
                                'correct_answer' => '2',
                                'marks' => 3,
                            ]],
                        ], JSON_UNESCAPED_UNICODE),
                    ]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 60],
            ], 200),
        ]);

        $genId = $this->withToken($supervisorToken)->postJson('/api/v1/ai/generate', [
            'course_id' => 1,
            'action_type' => 'exam_questions',
            'source_text' => 'درس النهايات: تحليل الفرق بين مربعين لإيجاد نهاية الدوال الكسرية.',
            'question_count' => 1,
        ])->assertStatus(201)->json('generation.id');

        // Approve into BOTH exam_questions AND question_bank
        $this->withToken($supervisorToken)->postJson("/api/v1/ai/generations/{$genId}/approve", [
            'exam_id' => $examId,
            'save_to_bank' => true,
        ])->assertStatus(200)->assertJsonPath('applied_count', 1);

        $this->withToken($supervisorToken)->getJson("/api/v1/exams/{$examId}/questions")
            ->assertStatus(200)
            ->assertJsonCount(1, 'questions');

        $bankId = $this->withToken($supervisorToken)->getJson('/api/v1/question-bank')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->json('data.0.id');

        // Import from question bank into exam
        $this->withToken($supervisorToken)->postJson("/api/v1/exams/{$examId}/import-from-bank", [
            'question_ids' => [$bankId],
        ])->assertStatus(201)->assertJsonPath('imported_count', 1);

        $this->withToken($supervisorToken)->getJson("/api/v1/exams/{$examId}/questions")
            ->assertStatus(200)
            ->assertJsonCount(2, 'questions');

        // Student Overview exposes organized exams + student_ai_quota
        $this->withToken($studentToken)->getJson('/api/v1/portal/overview')
            ->assertStatus(200)
            ->assertJsonPath('student_ai_quota.enabled', true)
            ->assertJsonPath('student_ai_quota.daily_limit', 5)
            ->assertJsonCount(1, 'exams');

        // Guardian CANNOT call student lesson AI -> 403
        $this->withToken($guardianToken)->postJson('/api/v1/portal/lessons/1/ai-study', [
            'action_type' => 'explain_simple',
        ])->assertStatus(403);

        // Student limited lesson AI (cached repeat uses 0 daily quota, uncached up to 5/day -> 6th hits 429)
        Http::swap(new HttpFactory());
        Http::preventStrayRequests();
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => '{"explanation":"النهاية تصف اقتراب الدالة","example":"مثال س+1","key_takeaway":"التعويض المباشر أولاً"}',
                    ]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 80, 'candidatesTokenCount' => 40],
            ], 200),
        ]);

        // Call 1 (uncached): consumes 1 of 5
        $this->withToken($studentToken)->postJson('/api/v1/portal/lessons/1/ai-study', [
            'action_type' => 'explain_simple',
        ])->assertStatus(200)->assertJsonPath('cached', false)->assertJsonPath('quota.remaining_today', 4);

        // Call 2 (identical -> cached): remaining stays 4
        $this->withToken($studentToken)->postJson('/api/v1/portal/lessons/1/ai-study', [
            'action_type' => 'explain_simple',
        ])->assertStatus(200)->assertJsonPath('cached', true)->assertJsonPath('quota.remaining_today', 4);

        // 4 more unique questions hit daily cap (total 5 uncached)
        for ($i = 1; $i <= 4; $i++) {
            $this->withToken($studentToken)->postJson('/api/v1/portal/lessons/1/ai-study', [
                'action_type' => 'ask_question',
                'question' => "سؤال تدريبي رقم {$i} حول الدرس؟",
            ])->assertStatus(200);
        }

        // 6th uncached request -> 429 Daily limit reached
        $this->withToken($studentToken)->postJson('/api/v1/portal/lessons/1/ai-study', [
            'action_type' => 'ask_question',
            'question' => 'سؤال سادس يتجاوز الحد اليومي المسموح؟',
        ])->assertStatus(429);
    }
}
