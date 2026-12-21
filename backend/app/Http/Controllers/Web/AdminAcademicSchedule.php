<?php

namespace App\Http\Controllers\Web;

use App\Services\Academics\AcademicSchedule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

trait AdminAcademicSchedule
{
    public function academicSchedule(Request $request, AcademicSchedule $schedule): Response|RedirectResponse
    {
        if (! $user = $this->resolveAdminUser($request)) {
            return redirect('/admin/login');
        }
        $data = $schedule->adminHome($request, $user);

        return response()->view('admin.academic-schedule', $this->viewData($request, $user, 'academic_schedule', $data))
            ->header('Cache-Control', 'private, no-store');
    }

    public function addAcademicSlot(Request $request, int $section, AcademicSchedule $schedule): RedirectResponse
    {
        $user = $this->resolveAdminUser($request) ?? abort(401);
        $schedule->addSlot($request, $user, $section);

        return redirect()->back()->with('status_msg', 'الحصة اتحفظت في الجدول.');
    }

    public function endAcademicSlot(Request $request, int $slot, AcademicSchedule $schedule): RedirectResponse
    {
        $user = $this->resolveAdminUser($request) ?? abort(401);
        $schedule->endSlot($request, $user, $slot);

        return redirect()->back()->with('status_msg', 'تم إيقاف الحصة من التاريخ المحدد.');
    }
}
