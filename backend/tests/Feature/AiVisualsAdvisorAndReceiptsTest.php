<?php

namespace Tests\Feature;

use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AiVisualsAdvisorAndReceiptsTest extends TestCase
{
    use RefreshDatabase;

    private function loginAs(string $email): string
    {
        return (string) $this->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => 'password123',
        ])->json('token');
    }

    private function enableAiViaProvider(int $reqLimit = 20): void
    {
        config(['services.provider.master_key' => 'provider-secret']);
        $this->withHeader('X-Provider-Key', 'provider-secret')
            ->postJson('/api/v1/provider/features', [
                'addon_features' => ['ai_assistant' => true],
                'ai_monthly_request_limit' => $reqLimit,
                'ai_monthly_token_limit' => 250000,
                'ai_max_input_chars' => 12000,
            ])->assertStatus(200);
    }

    private function samplePngBase64(): string
    {
        // Minimal valid 1x1 PNG
        return 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
    }

    public function test_visual_diagram_generation_approval_and_student_visibility(): void
    {
        $this->seed(InitialErpSeeder::class);
        Cache::flush();
        config(['queue.default' => 'sync']);
        $this->enableAiViaProvider();

        $supervisorToken = $this->loginAs('supervisor@madar.edu');
        $studentToken = $this->loginAs('student@madar.edu');

        Http::swap(new HttpFactory());
        Http::preventStrayRequests();
        config(['services.gemini.api_key' => 'test-gemini-key']);
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'scene_type' => 'cycle',
                                'title_ar' => 'دورة الماء في الطبيعة',
                                'summary_ar' => 'مخطط يوضح مراحل التبخر والتكثف والهطول.',
                                'nodes' => [
                                    ['id' => 'n1', 'label_ar' => 'التبخر', 'detail_ar' => 'تحول الماء لبخار'],
                                    ['id' => 'n2', 'label_ar' => 'التكثف', 'detail_ar' => 'تكون السحب'],
                                ],
                                'edges' => [
                                    ['from' => 'n1', 'to' => 'n2', 'label_ar' => 'صعود'],
                                ],
                            ], JSON_UNESCAPED_UNICODE),
                        ]],
                    ],
                ]],
                'usageMetadata' => [
                    'promptTokenCount' => 150,
                    'candidatesTokenCount' => 120,
                ],
            ], 200),
        ]);

        $genRes = $this->withToken($supervisorToken)->postJson('/api/v1/ai/generate', [
            'course_id' => 1,
            'action_type' => 'visual_diagram',
            'source_text' => 'تشرح دورة الماء في الطبيعة عمليات التبخر والتكثف والهطول بشكل مستمر.',
        ])->assertStatus(201)->assertJsonPath('cached', false);

        $genId = (int) $genRes->json('generation.id');

        // Student cannot see unapproved visual assets yet
        $this->withToken($studentToken)->getJson('/api/v1/portal/overview')
            ->assertStatus(200)
            ->assertJsonCount(0, 'courses.0.visual_assets');

        // Teacher approves with edited title & caption_ar
        $this->withToken($supervisorToken)->postJson("/api/v1/ai/generations/{$genId}/approve", [
            'title' => 'مخطط دورة الماء المعدل',
            'caption_ar' => 'وصف معتمد من المعلم للطلاب.',
        ])->assertStatus(200)->assertJsonPath('status', 'approved');

        // Staff course visuals endpoint returns it
        $this->withToken($supervisorToken)->getJson('/api/v1/courses/1/visuals')
            ->assertStatus(200)
            ->assertJsonPath('data.0.title', 'مخطط دورة الماء المعدل')
            ->assertJsonPath('data.0.caption_ar', 'وصف معتمد من المعلم للطلاب.')
            ->assertJsonPath('data.0.kind', 'interactive_json');

        // Student portal overview now includes approved visual_assets
        $this->withToken($studentToken)->getJson('/api/v1/portal/overview')
            ->assertStatus(200)
            ->assertJsonCount(1, 'courses.0.visual_assets')
            ->assertJsonPath('courses.0.visual_assets.0.title', 'مخطط دورة الماء المعدل');
    }

    public function test_report_ai_insights_zero_pii_and_caching(): void
    {
        $this->seed(InitialErpSeeder::class);
        Cache::flush();
        $this->enableAiViaProvider();

        $adminToken = $this->loginAs('admin@madar.edu');

        // Ensure an unpaid invoice exists for student "ياسمين خالد المنصور عبد الله"
        $studentId = (int) DB::table('students')->value('id');
        $branchId = (int) DB::table('students')->where('id', $studentId)->value('branch_id');
        DB::table('invoices')->insert([
            'branch_id' => $branchId,
            'student_id' => $studentId,
            'invoice_number' => 'INV-TEST-PII-001',
            'academic_year' => '2026-2027',
            'gross_amount' => 1000,
            'discount_amount' => 0,
            'net_amount' => 1000,
            'paid_amount' => 0,
            'currency_code' => 'SDG',
            'status' => 'unpaid',
            'due_date' => now()->subDays(5)->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Http::swap(new HttpFactory());
        Http::preventStrayRequests();
        config(['services.gemini.api_key' => 'test-gemini-key']);
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'headline_ar' => 'أداء التحصيل يحتاج متابعة مركزة',
                                'health_status' => 'attention',
                                'alerts' => [
                                    ['severity' => 'high', 'title_ar' => 'تأخر التحصيل', 'detail_ar' => 'نسبة التحصيل منخفضة.'],
                                ],
                                'quick_wins_ar' => ['تفعيل تذكير أولياء الأمور بالأقساط'],
                            ], JSON_UNESCAPED_UNICODE),
                        ]],
                    ],
                ]],
                'usageMetadata' => [
                    'promptTokenCount' => 180,
                    'candidatesTokenCount' => 110,
                ],
            ], 200),
        ]);

        // First call -> cache miss
        $res1 = $this->withToken($adminToken)->postJson('/api/v1/reports/ai-insights')
            ->assertStatus(200)
            ->assertJsonPath('cached', false)
            ->assertJsonPath('insights.health_status', 'attention')
            ->assertJsonStructure(['disclaimer_ar', 'insights' => ['headline_ar', 'health_status', 'alerts', 'quick_wins_ar']]);

        // Assert Zero-PII in outbound AI request
        Http::assertSent(function ($request) {
            $body = json_encode($request->data(), JSON_UNESCAPED_UNICODE);
            return !str_contains($body, 'ياسمين خالد المنصور')
                && !str_contains($body, 'د. عبد الرحمن المنصور')
                && !str_contains($body, 'INV-TEST-PII-001')
                && !str_contains($body, 'overdue_invoices');
        });

        $usageAfterFirst = DB::table('ai_monthly_usages')
            ->where('usage_month', now()->format('Y-m'))
            ->where('pool', 'staff')
            ->first();
        $this->assertSame(1, (int) $usageAfterFirst->requests_used);

        // Second identical call -> cache hit, 0 new HTTP requests, 0 new quota deduction
        $this->withToken($adminToken)->postJson('/api/v1/reports/ai-insights')
            ->assertStatus(200)
            ->assertJsonPath('cached', true)
            ->assertJsonPath('insights.headline_ar', $res1->json('insights.headline_ar'));

        Http::assertSentCount(1);
        $usageAfterSecond = DB::table('ai_monthly_usages')
            ->where('usage_month', now()->format('Y-m'))
            ->where('pool', 'staff')
            ->first();
        $this->assertSame(1, (int) $usageAfterSecond->requests_used);
    }

    public function test_payment_notice_receipt_image_upload_and_accountant_preview(): void
    {
        Storage::fake('local');
        $this->seed(InitialErpSeeder::class);

        $guardianToken = $this->loginAs('guardian@madar.edu');
        $admissionsToken = $this->loginAs('admissions@madar.edu');
        $accountantToken = $this->loginAs('accountant@madar.edu');

        $studentId = (int) DB::table('students')->value('id');
        $branchId = (int) DB::table('students')->where('id', $studentId)->value('branch_id');
        $invoiceId = DB::table('invoices')->insertGetId([
            'branch_id' => $branchId,
            'student_id' => $studentId,
            'invoice_number' => 'INV-RCP-001',
            'academic_year' => '2026-2027',
            'gross_amount' => 5000,
            'discount_amount' => 0,
            'net_amount' => 5000,
            'paid_amount' => 0,
            'currency_code' => 'SDG',
            'status' => 'unpaid',
            'due_date' => now()->addDays(10)->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Reject invalid image bytes
        $this->withToken($guardianToken)->postJson('/api/v1/portal/payment-notices', [
            'invoice_id' => $invoiceId,
            'amount' => 1000,
            'reference_no' => 'BNK-BAD-1',
            'receipt_image_base64' => base64_encode('not-a-valid-png-or-jpeg-payload'),
        ])->assertStatus(422);

        // Guardian uploads valid PNG receipt
        $gRes = $this->withToken($guardianToken)->postJson('/api/v1/portal/payment-notices', [
            'invoice_id' => $invoiceId,
            'amount' => 1500,
            'reference_no' => 'BNK-OK-100',
            'receipt_image_base64' => $this->samplePngBase64(),
        ])->assertStatus(201)->assertJsonPath('has_receipt_image', true);

        $guardianNoticeId = (int) $gRes->json('id');

        // Guardian can preview own receipt
        $this->withToken($guardianToken)->get("/api/v1/portal/payment-notices/{$guardianNoticeId}/receipt")
            ->assertStatus(200)
            ->assertHeader('Content-Type', 'image/png');

        // Staff submits notice with receipt image
        $sRes = $this->withToken($admissionsToken)->postJson('/api/v1/payment-notices', [
            'invoice_id' => $invoiceId,
            'amount' => 1000,
            'reference_no' => 'BNK-STF-200',
            'receipt_image_base64' => $this->samplePngBase64(),
        ])->assertStatus(201)->assertJsonPath('has_receipt_image', true);

        $staffNoticeId = (int) $sRes->json('id');

        // Accountant sees has_receipt_image and can preview both receipts
        $this->withToken($accountantToken)->getJson('/api/v1/payment-notices')
            ->assertStatus(200)
            ->assertJsonPath('data.0.has_receipt_image', true);

        $this->withToken($accountantToken)->get("/api/v1/payment-notices/{$guardianNoticeId}/receipt")
            ->assertStatus(200)
            ->assertHeader('Content-Type', 'image/png');

        $this->withToken($accountantToken)->get("/api/v1/payment-notices/{$staffNoticeId}/receipt")
            ->assertStatus(200)
            ->assertHeader('Content-Type', 'image/png');
    }
}
