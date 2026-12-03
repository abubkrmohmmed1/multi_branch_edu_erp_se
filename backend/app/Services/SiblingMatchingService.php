<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Automatic Sibling & Guardian Matching Service
 *
 * Matches a newly registered student against existing guardians using:
 * 1. Normalized National ID (الرقم الوطني)
 * 2. Father's name extracted from the student's full name (اسم الأب من اسم الطالب)
 */
class SiblingMatchingService
{
    public function normalizeArabic(string $text): string
    {
        $text = trim($text);
        // Remove Arabic diacritics
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $text) ?? $text;
        // Unify Alef, Teh Marbuta, and Alef Maksura
        $text = str_replace(['أ', 'إ', 'آ'], 'ا', $text);
        $text = str_replace('ة', 'ه', $text);
        $text = str_replace('ى', 'ي', $text);
        return preg_replace('/\s+/u', ' ', $text) ?? $text;
    }

    public function normalizeDigits(string $input): string
    {
        $eastern = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
        $western = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
        return trim(str_replace($eastern, $western, $input));
    }

    public function extractFatherName(string $studentFullName): string
    {
        $parts = preg_split('/\s+/u', trim($studentFullName)) ?: [];
        if (count($parts) < 2) {
            return '';
        }
        return implode(' ', array_slice($parts, 1));
    }

    /**
     * Resolve or create guardian and determine sibling discount eligibility.
     */
    public function matchOrCreateGuardian(
        string $studentFullName,
        string $nationalId,
        string $guardianName,
        ?string $phone = null
    ): array {
        $normalizedNid = $this->normalizeDigits($nationalId);
        $fatherFromStudent = $this->normalizeArabic($this->extractFatherName($studentFullName));

        $existingGuardian = DB::table('guardians')
            ->where('national_id', $normalizedNid)
            ->first();

        if (!$existingGuardian) {
            $guardianId = DB::table('guardians')->insertGetId([
                'national_id' => $normalizedNid,
                'full_name' => trim($guardianName),
                'phone' => $phone,
                'relationship_type' => 'father',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return [
                'guardian_id' => $guardianId,
                'status' => 'new_guardian',
                'discount_percent' => 0.0,
                'siblings_count' => 1,
                'matched_guardian' => trim($guardianName),
                'father_extracted' => $fatherFromStudent,
                'message' => 'تم تسجيل الطالب وإنشاء ملف جديد لولي الأمر بالرقم الوطني.',
            ];
        }

        $normalizedGuardianName = $this->normalizeArabic($existingGuardian->full_name);
        $fatherFirstToken = explode(' ', $fatherFromStudent)[0] ?? '';
        $fatherMatches = $fatherFromStudent !== '' && (
            str_contains($normalizedGuardianName, $fatherFirstToken) ||
            str_contains($fatherFromStudent, $normalizedGuardianName)
        );

        $existingSiblings = DB::table('students')
            ->where('guardian_id', $existingGuardian->id)
            ->count();

        if ($fatherMatches) {
            $configuredDiscount = DB::table('financial_settings')
                ->whereNull('branch_id')
                ->value('default_sibling_discount_percent');
            $rate = $configuredDiscount !== null ? (float) $configuredDiscount : 15.0;
            $discount = $existingSiblings >= 1 ? $rate : 0.0;
            return [
                'guardian_id' => $existingGuardian->id,
                'status' => 'exact_match',
                'discount_percent' => $discount,
                'siblings_count' => $existingSiblings + 1,
                'matched_guardian' => $existingGuardian->full_name,
                'father_extracted' => $fatherFromStudent,
                'message' => "تم ربط الطالب تلقائياً بولي الأمر المسجل وتفعيل خصم الإخوة ({$discount}%).",
            ];
        }

        return [
            'guardian_id' => $existingGuardian->id,
            'status' => 'needs_review',
            'discount_percent' => 0.0,
            'siblings_count' => $existingSiblings + 1,
            'matched_guardian' => $existingGuardian->full_name,
            'father_extracted' => $fatherFromStudent,
            'message' => 'الرقم الوطني مطابق لولي أمر مسجل، لكن اسم الأب في اسم الطالب يختلف. يرجى مراجعة صلة القرابة.',
        ];
    }
}
