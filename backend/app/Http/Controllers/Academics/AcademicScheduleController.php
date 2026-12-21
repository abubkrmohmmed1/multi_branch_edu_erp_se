<?php

namespace App\Http\Controllers\Academics;

use App\Http\Controllers\Controller;
use App\Services\Academics\AcademicSchedule;
use App\Services\Academics\DailyAttendance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class AcademicScheduleController extends Controller
{
    private function api(Request $request): bool
    {
        return $request->routeIs('api.teacher.schedule.*', 'api.academic-schedule.*', 'api.attendance-duty.*');
    }

    private function actor(Request $request): object
    {
        return ($this->api($request) ? $request->attributes->get('authenticated_user_record')
            : DB::table('users')->find($request->session()->get('admin_user_id'))) ?? abort(401);
    }

    private function view(Request $request, string $template, array $data): Response
    {
        return ($this->api($request) ? response()->json($data) : response()->view($template, $data))->header('Cache-Control', 'private, no-store');
    }

    public function apiAdmin(Request $request, AcademicSchedule $schedule): Response
    {
        return $this->view($request, 'admin.academic-schedule', $schedule->adminHome($request, $this->actor($request)));
    }

    public function apiCreateSlot(Request $request, int $section, AcademicSchedule $schedule): Response
    {
        return response()->json(['id' => $schedule->addSlot($request, $this->actor($request), $section)], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function apiEndSlot(Request $request, int $slot, AcademicSchedule $schedule): Response
    {
        $schedule->endSlot($request, $this->actor($request), $slot);

        return response()->json(['message' => 'تم إيقاف الحصة من التاريخ المحدد.'])->header('Cache-Control', 'private, no-store');
    }

    public function teacher(Request $request, int $section, int $subject, AcademicSchedule $schedule): Response
    {
        if (! $this->api($request) && ! $request->session()->has('admin_user_id')) {
            return redirect('/admin/login');
        }

        return $this->view($request, 'admin.teacher-schedule', $schedule->teacherHome($this->actor($request), $section, $subject));
    }

    public function teacherChoose(Request $request, int $section, int $subject, int $slot, AcademicSchedule $schedule): Response
    {
        if (! $request->session()->has('admin_user_id')) {
            return redirect('/admin/login');
        }
        $date = $request->validate(['date' => 'required|date_format:Y-m-d'])['date'];
        $schedule->lessonSheet($this->actor($request), $slot, $date, $section, $subject);

        return redirect()->route('admin.teacher.schedule.sheet', compact('section', 'subject', 'slot', 'date'));
    }

    public function adminChoose(Request $request, int $section, DailyAttendance $daily): Response
    {
        if (! $request->session()->has('admin_user_id')) {
            return redirect('/admin/login');
        }
        $date = $request->validate(['date' => 'required|date_format:Y-m-d'])['date'];
        $actor = $this->actor($request);
        abort_unless($daily->canOversee($actor), 403);
        $daily->sheet($actor, $section, $date);

        return redirect()->route('admin.academic-schedule.sheet', compact('section', 'date'));
    }

    public function teacherSheet(Request $request, int $section, int $subject, int $slot, string $date, AcademicSchedule $schedule): Response
    {
        if (! $this->api($request) && ! $request->session()->has('admin_user_id')) {
            return redirect('/admin/login');
        }

        return $this->view($request, 'admin.lesson-plan', $schedule->lessonSheet($this->actor($request), $slot, $date, $section, $subject));
    }

    public function teacherRecord(Request $request, int $section, int $subject, int $slot, string $date, AcademicSchedule $schedule): Response
    {
        $schedule->recordLesson($request, $this->actor($request), $slot, $date, $section, $subject);
        if ($this->api($request)) {
            return response()->json(['message' => 'تم حفظ درس الحصة.'])->header('Cache-Control', 'private, no-store');
        }

        return redirect()->route('admin.teacher.schedule.sheet', compact('section', 'subject', 'slot', 'date'))->with('teacher_notice', 'تم حفظ درس الحصة.');
    }

    public function adminSheet(Request $request, int $section, string $date, DailyAttendance $daily): Response
    {
        if (! $this->api($request) && ! $request->session()->has('admin_user_id')) {
            return redirect('/admin/login');
        }
        $actor = $this->actor($request);
        abort_unless($daily->canOversee($actor), 403);

        return $this->view($request, 'admin.lesson-attendance', $daily->sheet($actor, $section, $date) + ['dutyView' => false]);
    }

    public function adminRecord(Request $request, int $section, string $date, DailyAttendance $daily): Response
    {
        $actor = $this->actor($request);
        abort_unless($daily->canOversee($actor), 403);
        if (! $this->api($request)) {
            $this->normalizeWeb($request);
        }

        return $this->finishDaily($request, $daily->record($request, $actor, $section, $date), $section, $date, false);
    }

    public function myDuties(Request $request, DailyAttendance $daily): Response
    {
        if (! $this->api($request) && ! $request->session()->has('admin_user_id')) {
            return redirect('/admin/login');
        }
        $actor = $this->actor($request);
        abort_unless(in_array($actor->role, ['teacher', 'academic_supervisor'], true), 403);

        return $this->view($request, 'admin.my-attendance-duties', ['sections' => $daily->mySections($actor)]);
    }

    public function dutyChoose(Request $request, int $section, DailyAttendance $daily): Response
    {
        if (! $request->session()->has('admin_user_id')) {
            return redirect('/admin/login');
        }
        $actor = $this->actor($request);
        abort_unless(in_array($actor->role, ['teacher', 'academic_supervisor'], true), 403);
        $date = $request->validate(['date' => 'required|date_format:Y-m-d'])['date'];
        $daily->sheet($actor, $section, $date);

        return redirect()->route('admin.attendance-duty.sheet', compact('section', 'date'));
    }

    public function dutySheet(Request $request, int $section, string $date, DailyAttendance $daily): Response
    {
        if (! $this->api($request) && ! $request->session()->has('admin_user_id')) {
            return redirect('/admin/login');
        }
        $actor = $this->actor($request);
        abort_unless(in_array($actor->role, ['teacher', 'academic_supervisor'], true), 403);

        return $this->view($request, 'admin.lesson-attendance', $daily->sheet($actor, $section, $date) + ['dutyView' => true]);
    }

    public function dutyRecord(Request $request, int $section, string $date, DailyAttendance $daily): Response
    {
        $actor = $this->actor($request);
        abort_unless(in_array($actor->role, ['teacher', 'academic_supervisor'], true), 403);
        if (! $this->api($request)) {
            $this->normalizeWeb($request);
        }

        return $this->finishDaily($request, $daily->record($request, $actor, $section, $date), $section, $date, true);
    }

    private function finishDaily(Request $request, int $changed, int $section, string $date, bool $duty): Response
    {
        if ($this->api($request)) {
            return response()->json(['changed' => $changed, 'message' => 'تم حفظ حضور اليوم.'])->header('Cache-Control', 'private, no-store');
        }

        return redirect()->route($duty ? 'admin.attendance-duty.sheet' : 'admin.academic-schedule.sheet', compact('section', 'date'))
            ->with('teacher_notice', 'تم حفظ حضور اليوم. ما اتبعت أي إشعارات.');
    }

    public function assignDuty(Request $request, int $section, DailyAttendance $daily): Response
    {
        $id = $daily->addDuty($request, $this->actor($request), $section);
        if ($this->api($request)) {
            return response()->json(['id' => $id], 201)->header('Cache-Control', 'private, no-store');
        }

        return redirect()->back()->with('status_msg', 'تم تكليف مسؤول حضور الفصل.');
    }

    public function endDuty(Request $request, int $duty, DailyAttendance $daily): Response
    {
        $daily->endDuty($request, $this->actor($request), $duty);
        if ($this->api($request)) {
            return response()->json(['message' => 'تم إنهاء التكليف.'])->header('Cache-Control', 'private, no-store');
        }

        return redirect()->back()->with('status_msg', 'تم إنهاء التكليف.');
    }

    private function normalizeWeb(Request $request): void
    {
        if (! $request->has('statuses')) {
            return;
        }
        $data = $request->validate(['statuses' => 'array|max:300', 'statuses.*' => 'nullable|string'])['statuses'];
        $marks = [];
        foreach ($data as $id => $status) {
            if ($status !== null && $status !== '') {
                $marks[] = ['student_id' => $id, 'status' => $status];
            }
        }
        $request->merge(['marks' => $marks]);
    }
}
