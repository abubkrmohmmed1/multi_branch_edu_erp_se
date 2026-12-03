<?php

namespace Tests\Feature;

use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AcademicAndPortalTest extends TestCase
{
    use RefreshDatabase;

    private function loginAs(string $email): string
    {
        return $this->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => 'password123',
        ])->json('token');
    }

    public function test_attendance_timetable_conflicts_and_exams(): void
    {
        $this->seed(InitialErpSeeder::class);
        $teacherToken = $this->loginAs('teacher@madar.edu');

        $this->withToken($teacherToken)->postJson('/api/v1/attendances', [
            'student_id' => 1,
            'attendance_date' => '2026-11-30',
            'status' => 'absent',
        ])->assertStatus(201)->assertJsonPath('parent_notified', true);

        $this->withToken($teacherToken)->postJson('/api/v1/timetables', [
            'branch_id' => 1,
            'grade_level' => 'الثالث الثانوي',
            'day_of_week' => 'sun',
            'period_number' => 1,
            'subject_name' => 'الرياضيات',
            'teacher_name' => 'أ. ندى العلي',
            'room_name' => 'قاعة 101',
        ])->assertStatus(201);

        // Teacher conflict -> 422
        $this->withToken($teacherToken)->postJson('/api/v1/timetables', [
            'branch_id' => 1,
            'grade_level' => 'الأول المتوسط',
            'day_of_week' => 'sun',
            'period_number' => 1,
            'subject_name' => 'الرياضيات',
            'teacher_name' => 'أ. ندى العلي',
            'room_name' => 'قاعة 102',
        ])->assertStatus(422);

        $examId = $this->withToken($teacherToken)->postJson('/api/v1/exams', [
            'branch_id' => 1,
            'title' => 'اختبار منتصف الفصل الأول',
            'subject_name' => 'الرياضيات',
            'grade_level' => 'الثالث الثانوي',
            'duration_minutes' => 120,
            'max_score' => 100,
        ])->json('id');

        // Add structured questions from templates
        $this->withToken($teacherToken)->postJson("/api/v1/exams/{$examId}/questions", [
            'question_type' => 'mcq',
            'section_title' => 'السؤال الأول: اختر الإجابة الصحيحة',
            'question_text' => 'ما مشتقة د(س) = س^2؟',
            'options' => ['2س', 'س', '2', 'صفر'],
            'correct_answer' => '2س',
            'marks' => 4,
        ])->assertStatus(201);

        // Exam office CANNOT print/download before teacher enables access -> 403
        $officeToken = $this->loginAs('exam_office@madar.edu');
        $this->withToken($officeToken)->getJson("/api/v1/exams/{$examId}/paper")->assertStatus(403);

        // Teacher enables Exam Office print & download access
        $this->withToken($teacherToken)->postJson("/api/v1/exams/{$examId}/toggle-print", [
            'allow_exam_office_print' => true,
        ])->assertStatus(200)->assertJsonPath('allow_exam_office_print', true);

        // Exam office can now inspect and download printable paper with institution header
        $this->withToken($officeToken)->getJson("/api/v1/exams/{$examId}/paper")
            ->assertStatus(200)
            ->assertJsonPath('questions.0.question_type', 'mcq');

        $this->withToken($teacherToken)->postJson("/api/v1/exams/{$examId}/grades", [
            'student_id' => 1,
            'subject_name' => 'الرياضيات',
            'score' => 94,
        ])->assertStatus(201)->assertJsonPath('grade_letter', 'ممتاز');

        $this->withToken($teacherToken)->getJson('/api/v1/students/1/certificate')
            ->assertStatus(200)
            ->assertJsonPath('summary.standing', 'ناجح');
    }

    public function test_courses_assignments_behavior_question_bank_and_portals(): void
    {
        $this->seed(InitialErpSeeder::class);
        $teacherToken = $this->loginAs('teacher@madar.edu');

        $this->withToken($teacherToken)->postJson('/api/v1/courses/1/assignments', [
            'title' => 'واجب النهايات',
            'due_date' => '2026-12-06',
        ])->assertStatus(201);

        $this->withToken($teacherToken)->postJson('/api/v1/behaviors', [
            'student_id' => 1,
            'type' => 'positive',
            'title' => 'مشاركة متميزة',
        ])->assertStatus(201);

        $this->withToken($teacherToken)->postJson('/api/v1/question-bank', [
            'branch_id' => 1,
            'grade_level' => 'الثالث الثانوي',
            'subject_name' => 'الرياضيات',
            'question_text' => 'أوجد مشتقة س^2',
            'question_type' => 'essay',
            'difficulty' => 'easy',
        ])->assertStatus(201);

        $studentToken = $this->loginAs('student@madar.edu');
        $this->withToken($studentToken)->getJson('/api/v1/portal/overview')
            ->assertStatus(200)
            ->assertJsonPath('role', 'student')
            ->assertJsonStructure(['fee_status' => ['status', 'is_cleared', 'label_ar']])
            ->assertJsonCount(1, 'courses');

        $guardianToken = $this->loginAs('guardian@madar.edu');
        $this->withToken($guardianToken)->getJson('/api/v1/portal/overview')
            ->assertStatus(200)
            ->assertJsonPath('role', 'guardian')
            ->assertJsonCount(1, 'behaviors');
    }

    public function test_academic_catalog_grades_and_subjects_lookup(): void
    {
        $this->seed(InitialErpSeeder::class);
        $teacherToken = $this->loginAs('teacher@madar.edu');

        $this->withToken($teacherToken)->postJson('/api/v1/grades', [
            'branch_id' => 1,
            'name' => 'الثاني الثانوي',
            'stage' => 'الثانوية',
        ])->assertStatus(201);

        $this->withToken($teacherToken)->postJson('/api/v1/grades/seed-defaults', [
            'branch_id' => 1,
        ])->assertStatus(201);

        $this->withToken($teacherToken)->postJson('/api/v1/subjects', [
            'branch_id' => 1,
            'grade_level' => 'الثاني الثانوي',
            'subject_name' => 'الكيمياء',
            'teacher_name' => 'أ. ندى إبراهيم العلي',
        ])->assertStatus(201);

        $catalog = $this->withToken($teacherToken)->getJson('/api/v1/academic-catalog')->assertStatus(200);
        $this->assertContains('الكيمياء', $catalog->json('subjects'));
        $this->assertNotEmpty($catalog->json('grades'));
        $this->assertNotEmpty($catalog->json('students'));
        $this->assertNotEmpty($catalog->json('fee_structures'));

        // Cross-branch isolation on catalog lookup
        $this->withToken($teacherToken)->getJson('/api/v1/academic-catalog?branch_id=2')->assertStatus(403);
    }
}
