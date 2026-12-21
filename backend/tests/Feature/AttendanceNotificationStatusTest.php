<?php

namespace Tests\Feature;

use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AttendanceNotificationStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_attendance_records_do_not_claim_an_unsent_guardian_notification(): void
    {
        $this->seed(InitialErpSeeder::class);
        $token = $this->postJson('/api/v1/auth/login', [
            'email' => 'supervisor@madar.edu',
            'password' => 'password123',
        ])->assertOk()->json('token');

        Mail::fake();
        Notification::fake();
        Queue::fake();

        $messages = [
            'absent' => 'تم تسجيل الحالة، ولم يُرسل إشعار لولي الأمر.',
            'late' => 'تم تسجيل الحالة، ولم يُرسل إشعار لولي الأمر.',
            'present' => 'تم رصد الحضور بنجاح.',
            'excused' => 'تم رصد الحضور بنجاح.',
        ];

        // Use the same student and date to exercise both creating and updating the record.
        foreach ($messages as $status => $message) {
            $this->withToken($token)->postJson('/api/v1/attendances', [
                'student_id' => 1,
                'attendance_date' => '2026-11-30',
                'status' => $status,
            ])->assertCreated()
                ->assertJsonPath('status', $status)
                ->assertJsonPath('parent_notified', false)
                ->assertJsonPath('message', $message);

            $this->assertDatabaseHas('attendances', [
                'student_id' => 1,
                'attendance_date' => '2026-11-30',
                'status' => $status,
                'parent_notified' => false,
            ]);
        }

        $this->assertDatabaseCount('attendances', 1);
        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
