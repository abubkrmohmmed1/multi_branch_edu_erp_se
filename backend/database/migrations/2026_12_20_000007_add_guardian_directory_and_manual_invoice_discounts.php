<?php

use App\Services\Admissions\GuardianDirectory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guardians', function (Blueprint $table) {
            $table->dropUnique(['national_id']);
            $table->string('national_id', 32)->nullable()->change();
            $table->string('identity_country', 2)->nullable();
            $table->string('identity_key', 36)->nullable()->index();
            $table->string('contact_email', 150)->nullable();
            $table->string('phone_key', 20)->nullable();
            $table->string('phone_country', 2)->default('SD');
            $table->index(['phone_country', 'phone_key', 'id']);
            $table->unique(['identity_country', 'national_id']);
        });
        if (in_array(DB::connection()->getDriverName(), ['sqlite', 'pgsql'], true)) {
            DB::statement('CREATE INDEX guardians_contact_email_index ON guardians (contact_email) WHERE contact_email IS NOT NULL');
        } else {
            Schema::table('guardians', fn (Blueprint $table) => $table->index('contact_email'));
        }
        Schema::create('guardian_search_keys', function (Blueprint $table) {
            $table->foreignId('guardian_id')->constrained()->cascadeOnDelete();
            $table->string('search_key', 32);
            $table->primary(['search_key', 'guardian_id']);
            $table->index('guardian_id');
        });
        Schema::create('student_guardian_links', function (Blueprint $table) {
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('guardian_id')->constrained()->restrictOnDelete();
            $table->string('relationship', 18);
            $table->boolean('verified')->default(false);
            $table->timestamps();
            $table->primary(['student_id', 'relationship']);
            $table->unique(['student_id', 'guardian_id']);
            $table->index(['guardian_id', 'verified', 'relationship', 'student_id'], 'guardian_sibling_links_idx');
        });
        Schema::create('student_parent_exceptions', function (Blueprint $table) {
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('relationship', 18);
            $table->string('reason_code', 12);
            $table->string('reason', 180);
            $table->unsignedBigInteger('recorded_by');
            $table->primary(['student_id', 'relationship']);
        });
        Schema::create('guardian_directory_lock', function (Blueprint $table) { $table->integer('id')->primary(); });
        DB::table('guardian_directory_lock')->insert(['id' => 1]);
        Schema::create('student_admission_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('actor_id');
            $table->uuid('request_key');
            $table->string('payload_hash', 64);
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->primary(['actor_id', 'request_key']);
        });
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('staff_sibling_stages', 600)->nullable();
            $table->decimal('base_invoice_tax_rate', 6, 2)->nullable();
            $table->string('manual_discount_type', 10)->nullable();
            $table->decimal('manual_discount_value', 12, 2)->nullable();
            $table->string('manual_discount_reason', 180)->nullable();
        });
        DB::table('guardians')->orderBy('id')->chunkById(200, function ($guardians) {
            foreach ($guardians as $guardian) {
                GuardianDirectory::indexRecord($guardian);
            }
        });
        DB::table('students')->whereNotNull('guardian_id')->orderBy('id')->chunkById(250, function ($students) {
            $now = now();
            DB::table('student_guardian_links')->insert($students->map(fn ($student) => [
                'student_id' => $student->id, 'guardian_id' => $student->guardian_id,
                'relationship' => 'legacy', 'verified' => false, 'created_at' => $now, 'updated_at' => $now,
            ])->all());
        });
    }

    public function down(): void
    {
        // Roll back schema only after exporting/reconciling relationships and guardians added without ID.
        if (DB::table('guardians')->whereNull('national_id')->exists()
            || DB::table('guardians')->select('national_id')->groupBy('national_id')->havingRaw('count(*) > 1')->exists()
            || DB::table('student_guardian_links')->where('verified', true)->exists()
            || DB::table('invoices')->whereNotNull('manual_discount_type')->exists()) {
            throw new RuntimeException('This rollback would lose guardian relationships, identities or invoice discount metadata. Restore a reviewed backup instead.');
        }
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn(['staff_sibling_stages', 'base_invoice_tax_rate', 'manual_discount_type', 'manual_discount_value', 'manual_discount_reason']));
        foreach (['student_admission_requests', 'student_parent_exceptions', 'student_guardian_links', 'guardian_search_keys', 'guardian_directory_lock'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('guardians', function (Blueprint $table) {
            $table->dropUnique(['identity_country', 'national_id']);
            $table->dropIndex(['identity_key']);
            $table->dropIndex(['contact_email']);
            $table->dropIndex(['phone_country', 'phone_key', 'id']);
        });
        Schema::table('guardians', function (Blueprint $table) {
            $table->dropColumn(['identity_country', 'identity_key', 'contact_email', 'phone_key', 'phone_country']);
            $table->string('national_id', 32)->nullable(false)->change();
            $table->unique('national_id');
        });
    }
};
