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
        Schema::table('students', function (Blueprint $table) {
            $table->string('national_id_lookup', 32)->nullable()->index();
            $table->unsignedInteger('profile_version')->default(0);
        });
        // Index historical IDs without rewriting any student documents or merging collisions.
        DB::table('students')->whereNotNull('student_national_id')->select('id', 'student_national_id')->chunkById(300, function ($rows) {
            foreach ($rows as $row) {
                DB::table('students')->where('id', $row->id)->update([
                    'national_id_lookup' => GuardianDirectory::identity($row->student_national_id) ?: null,
                ]);
            }
        });
        Schema::create('guardian_portal_grants', function (Blueprint $table) {
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('guardian_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('granted_by');
            $table->timestamp('created_at');
            $table->primary(['student_id', 'guardian_id']);
            $table->index(['user_id', 'guardian_id', 'student_id']);
        });
        Schema::create('portal_activations', function (Blueprint $table) {
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('recipient', 10);
            $table->foreignId('guardian_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('issued_by');
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('created_at');
            $table->primary(['student_id', 'recipient']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_activations');
        Schema::dropIfExists('guardian_portal_grants');
        Schema::table('students', function (Blueprint $table) {
            $table->dropIndex(['national_id_lookup']);
            $table->dropColumn(['national_id_lookup', 'profile_version']);
        });
    }
};
