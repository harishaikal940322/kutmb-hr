<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_calendar_supersessions', function (Blueprint $table): void {
            $table->foreignId('source_version_id')->primary()->constrained('leave_calendar_versions')->restrictOnDelete();
            $table->foreignId('replacement_version_id')->unique()->constrained('leave_calendar_versions')->restrictOnDelete();
            $table->foreignId('activated_by')->constrained('users')->restrictOnDelete();
            $table->string('reference', 100);
            $table->string('preview_token', 64);
            $table->timestamp('created_at')->useCurrent();
        });
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE leave_calendar_supersessions ADD CONSTRAINT lcs_distinct CHECK (source_version_id <> replacement_version_id)');
            DB::unprepared("CREATE TRIGGER lcs_no_update BEFORE UPDATE ON leave_calendar_supersessions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Calendar supersession is append-only'");
            DB::unprepared("CREATE TRIGGER lcs_no_delete BEFORE DELETE ON leave_calendar_supersessions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Calendar supersession is append-only'");
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Forward-only migration: preserve calendar supersession history.');
    }
};
