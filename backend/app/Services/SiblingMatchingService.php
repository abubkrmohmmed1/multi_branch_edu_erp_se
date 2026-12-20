<?php

namespace App\Services;

use App\Services\Admissions\GuardianDirectory;
use Illuminate\Support\Facades\DB;

/** Compatibility for installed staff clients that still submit one unspecified guardian. */
final class SiblingMatchingService
{
    public function __construct(private GuardianDirectory $directory) {}

    public function matchOrCreateGuardian(string $studentFullName, string $nationalId, string $guardianName, ?string $phone = null): array
    {
        $guardian = $this->directory->create(['name' => $guardianName, 'national_id' => $nationalId, 'phone' => $phone], true);
        $previous = DB::table('students')->where('guardian_id', $guardian->id)->count();
        return [
            'guardian_id' => (int) $guardian->id,
            'status' => $previous > 0 ? 'exact_match' : 'new_guardian',
            'discount_percent' => 0,
            'siblings_count' => $previous + 1, // Legacy client compatibility only; not verified sibling evidence.
            'matched_guardian' => $guardian->full_name,
            'message' => 'تم حفظ ولي الأمر. هذا النموذج القديم لا يثبت صلة القرابة ولا يحدد خصماً.',
        ];
    }
}
