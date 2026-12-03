<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_request_range_intents', function (Blueprint $table): void {
            $table->foreignId('revision_id')->primary()->constrained('leave_request_revisions')->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('session_mode', 4);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['starts_on', 'ends_on'], 'lrri_range_idx');
        });
        Schema::create('leave_calendar_amendment_lineage', function (Blueprint $table): void {
            $table->foreignId('draft_version_id')->primary()->constrained('leave_calendar_versions')->restrictOnDelete();
            $table->foreignId('source_version_id')->constrained('leave_calendar_versions')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE leave_request_range_intents ADD CONSTRAINT lrri_valid CHECK (starts_on <= ends_on AND session_mode IN ('FULL','AM','PM') AND (session_mode = 'FULL' OR starts_on = ends_on))");
            DB::statement('ALTER TABLE leave_calendar_amendment_lineage ADD CONSTRAINT lcal_distinct CHECK (draft_version_id <> source_version_id)');
            foreach (['leave_request_range_intents' => 'lrri', 'leave_calendar_amendment_lineage' => 'lcal'] as $table => $prefix) {
                DB::unprepared("CREATE TRIGGER {$prefix}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Calendar reconciliation evidence is append-only'");
                DB::unprepared("CREATE TRIGGER {$prefix}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Calendar reconciliation evidence is append-only'");
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Forward-only migration: preserve original leave intent and calendar lineage.');
    }
};
