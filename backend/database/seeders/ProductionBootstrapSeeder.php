<?php

namespace Database\Seeders;

use App\Services\PermissionCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Clean production-ready onboarding seeder for initializing a brand-new school.
 * Seeds ONLY roles, clean institution settings (setup_completed = false), and 1 super_admin account.
 */
class ProductionBootstrapSeeder extends Seeder
{
    public function run(): void
    {
        PermissionCatalog::ensureDefaultsSeeded();
        PermissionCatalog::clearCache();

        DB::table('institution_settings')->update([
            'institution_name' => 'المؤسسة التعليمية',
            'logo_url' => null,
            'exam_header_subtitle' => null,
            'setup_completed' => false,
            'updated_at' => now(),
        ]);

        DB::table('users')->updateOrInsert(
            ['email' => 'admin@madar.edu'],
            [
                'name' => 'المدير العام للمؤسسة',
                'password' => Hash::make('password123'),
                'role' => 'super_admin',
                'branch_id' => null,
                'guardian_id' => null,
                'student_id' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
        app(\App\Services\StaffRoles::class)->syncFromPrimaryRole(true);
    }
}
