<?php

namespace Tests\Feature;

use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MediaAndAssignmentsTest extends TestCase
{
    use RefreshDatabase;

    private function loginAs(string $email): string
    {
        return (string) $this->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => 'password123',
        ])->json('token');
    }

    private function samplePdfBase64(string $marker = 'TEST-PDF'): string
    {
        $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n% {$marker}\n%%EOF";
        return 'data:application/pdf;base64,' . base64_encode($pdf);
    }

    private function samplePngBase64(): string
    {
        return 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
    }

    public function test_student_can_download_course_material_pdf_with_branch_and_grade_isolation(): void
    {
        Storage::fake('local');
        $this->seed(InitialErpSeeder::class);

        $supervisorToken = $this->loginAs('supervisor@madar.edu');
        $studentToken = $this->loginAs('student@madar.edu');
        $guardianToken = $this->loginAs('guardian@madar.edu');

        $uploadRes = $this->withToken($supervisorToken)->postJson('/api/v1/courses/1/materials', [
            'title' => 'ملخص التفاضل',
            'file_name' => 'calculus-summary.pdf',
            'pdf_base64' => $this->samplePdfBase64('COURSE-MAT'),
        ])->assertStatus(201);

        $materialId = (int) $uploadRes->json('id');

        // Student in same branch & grade downloads PDF
        $dl = $this->withToken($studentToken)
            ->get("/api/v1/portal/courses/1/materials/{$materialId}/download");
        $dl->assertStatus(200);
        $this->assertStringContainsString('application/pdf', (string) $dl->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-1.4', $dl->streamedContent());

        // Guardian cannot download student course material
        $this->withToken($guardianToken)
            ->getJson("/api/v1/portal/courses/1/materials/{$materialId}/download")
            ->assertStatus(403);

        // Student in another branch cannot download it
        $branch2Id = (int) DB::table('branches')->where('code', 'OMD-02')->value('id');
        $otherStudentId = DB::table('students')->insertGetId([
            'branch_id' => $branch2Id,
            'guardian_id' => 1,
            'academic_code' => 'STU-26-2002',
            'full_name' => 'طالب فرع أم درمان',
            'father_name_extracted' => 'ولي أمر',
            'grade_level' => 'الثالث الثانوي',
            'sibling_match_status' => 'new_guardian',
            'sibling_discount_percent' => 0,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('users')->insert([
            'email' => 'student2@madar.edu',
            'name' => 'طالب فرع أم درمان',
            'branch_id' => $branch2Id,
            'student_id' => $otherStudentId,
            'role' => 'student',
            'password' => Hash::make('password123'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $otherStudentToken = $this->loginAs('student2@madar.edu');
        $this->withToken($otherStudentToken)
            ->getJson("/api/v1/portal/courses/1/materials/{$materialId}/download")
            ->assertStatus(403);
    }

    public function test_assignment_attachment_student_submission_and_teacher_download_with_branch_isolation(): void
    {
        Storage::fake('local');
        $this->seed(InitialErpSeeder::class);

        $supervisorToken = $this->loginAs('supervisor@madar.edu');
        $studentToken = $this->loginAs('student@madar.edu');

        // Reject invalid magic bytes
        $this->withToken($supervisorToken)->postJson('/api/v1/courses/1/assignments', [
            'title' => 'واجب مرفوض',
            'due_date' => '2026-12-10',
            'attachment_base64' => base64_encode('not-a-valid-pdf-or-image'),
            'attachment_name' => 'bad.exe',
        ])->assertStatus(422);

        // Teacher creates assignment with valid PNG attachment
        $assignRes = $this->withToken($supervisorToken)->postJson('/api/v1/courses/1/assignments', [
            'title' => 'واجب التكامل المحدد',
            'description' => 'حل التمارين المرفقة',
            'due_date' => '2026-12-12',
            'max_score' => 20,
            'attachment_base64' => $this->samplePngBase64(),
            'attachment_name' => 'worksheet.png',
        ])->assertStatus(201)
            ->assertJsonPath('has_attachment', true)
            ->assertJsonPath('attachment_name', 'worksheet.png');

        $assignmentId = (int) $assignRes->json('id');

        // Staff index includes attachment metadata and submission_count = 0
        $this->withToken($supervisorToken)->getJson('/api/v1/courses')
            ->assertStatus(200)
            ->assertJsonPath('data.0.assignments.0.has_attachment', true)
            ->assertJsonPath('data.0.assignments.0.attachment_name', 'worksheet.png')
            ->assertJsonPath('data.0.assignments.0.submission_count', 0);

        // Staff downloads assignment attachment
        $staffAtt = $this->withToken($supervisorToken)
            ->get("/api/v1/courses/1/assignments/{$assignmentId}/attachment");
        $staffAtt->assertStatus(200);
        $this->assertStringContainsString('image/png', (string) $staffAtt->headers->get('Content-Type'));
        $this->assertStringStartsWith("\x89PNG", $staffAtt->streamedContent());

        // Student downloads assignment attachment
        $studentAtt = $this->withToken($studentToken)
            ->get("/api/v1/portal/assignments/{$assignmentId}/attachment");
        $studentAtt->assertStatus(200);
        $this->assertStringContainsString('image/png', (string) $studentAtt->headers->get('Content-Type'));

        // Student submits solution PDF + notes
        $subRes = $this->withToken($studentToken)->postJson("/api/v1/portal/assignments/{$assignmentId}/submit", [
            'notes' => 'تم حل جميع المسائل في الملف المرفق.',
            'file_base64' => $this->samplePdfBase64('STUDENT-SOLUTION'),
            'file_name' => 'yasmin-solution.pdf',
        ])->assertStatus(201)
            ->assertJsonPath('file_name', 'yasmin-solution.pdf');

        $submissionId = (int) $subRes->json('id');

        // Student portal overview shows my_submission & submission_count = 1
        $this->withToken($studentToken)->getJson('/api/v1/portal/overview')
            ->assertStatus(200)
            ->assertJsonPath('courses.0.assignments.0.has_attachment', true)
            ->assertJsonPath('courses.0.assignments.0.submission_count', 1)
            ->assertJsonPath('courses.0.assignments.0.my_submission.file_name', 'yasmin-solution.pdf');

        // Re-submitting updates existing submission cleanly
        $this->withToken($studentToken)->postJson("/api/v1/portal/assignments/{$assignmentId}/submit", [
            'notes' => 'تحديث الملاحظات بعد المراجعة.',
        ])->assertStatus(200)
            ->assertJsonPath('notes', 'تحديث الملاحظات بعد المراجعة.');

        // Teacher lists submissions
        $this->withToken($supervisorToken)->getJson("/api/v1/courses/1/assignments/{$assignmentId}/submissions")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.academic_code', 'STU-26-1001')
            ->assertJsonPath('data.0.has_file', true)
            ->assertJsonPath('data.0.file_name', 'yasmin-solution.pdf');

        // Teacher downloads student submission file
        $subDl = $this->withToken($supervisorToken)
            ->get("/api/v1/courses/1/assignments/{$assignmentId}/submissions/{$submissionId}/download");
        $subDl->assertStatus(200);
        $this->assertStringContainsString('application/pdf', (string) $subDl->headers->get('Content-Type'));
        $this->assertStringContainsString('STUDENT-SOLUTION', $subDl->streamedContent());

        // Cross-branch isolation: Branch 2 teacher cannot view or download Branch 1 submissions
        $branch2Id = (int) DB::table('branches')->where('code', 'OMD-02')->value('id');
        DB::table('users')->insert([
            'email' => 'teacher2@madar.edu',
            'name' => 'معلم فرع أم درمان',
            'branch_id' => $branch2Id,
            'role' => 'teacher',
            'password' => Hash::make('password123'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $teacher2Token = $this->loginAs('teacher2@madar.edu');

        $this->withToken($teacher2Token)
            ->getJson("/api/v1/courses/1/assignments/{$assignmentId}/submissions")
            ->assertStatus(403);
        $this->withToken($teacher2Token)
            ->getJson("/api/v1/courses/1/assignments/{$assignmentId}/submissions/{$submissionId}/download")
            ->assertStatus(403);
    }
}
