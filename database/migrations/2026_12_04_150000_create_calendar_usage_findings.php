<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') throw new RuntimeException('Calendar usage findings require MySQL.');
        Schema::create('leave_calendar_usage_findings', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('action_id')->constrained('leave_calendar_review_actions', indexName:'lcuf_action_fk')->restrictOnDelete();
            $t->foreignId('slot_id')->constrained('leave_active_slots', indexName:'lcuf_slot_fk')->restrictOnDelete();
            $t->foreignId('allocation_id')->constrained('leave_reservation_slot_allocations', indexName:'lcuf_allocation_fk')->restrictOnDelete();
            $t->date('leave_date');
            $t->string('session_code', 2);
            $t->string('finding', 16);
            $t->string('evidence_reference', 120);
            $t->json('source_snapshot');
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['action_id','slot_id'], 'lcuf_once');
        });
        DB::statement("ALTER TABLE leave_calendar_usage_findings ADD CONSTRAINT lcuf_finding CHECK (finding IN ('USED','NOT_USED','UNCONFIRMED') AND session_code IN ('AM','PM') AND evidence_reference <> '')");
        DB::unprepared("CREATE TRIGGER lcuf_no_update BEFORE UPDATE ON leave_calendar_usage_findings FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Calendar usage findings are immutable'");
        DB::unprepared("CREATE TRIGGER lcuf_no_delete BEFORE DELETE ON leave_calendar_usage_findings FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Calendar usage findings are immutable'");
    }
    public function down(): void
    {
        throw new RuntimeException('Calendar usage findings are forward-only.');
    }
};
