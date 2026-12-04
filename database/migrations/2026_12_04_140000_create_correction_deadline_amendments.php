<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') throw new RuntimeException('Calendar deadline evidence requires MySQL.');
        Schema::create('leave_correction_deadline_amendments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('deadline_id')->constrained('leave_correction_deadlines', indexName:'lcda_deadline_fk')->restrictOnDelete();
            $table->foreignId('calendar_version_id')->constrained('leave_calendar_versions', indexName:'lcda_version_fk')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users', indexName:'lcda_actor_fk')->restrictOnDelete();
            $table->dateTime('old_due_at');
            $table->dateTime('calculated_due_at');
            $table->dateTime('new_due_at');
            $table->date('old_reminder_on')->nullable();
            $table->date('new_reminder_on');
            $table->json('snapshot');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['deadline_id','calendar_version_id'], 'lcda_once');
        });
        DB::statement('ALTER TABLE leave_correction_deadline_amendments ADD CONSTRAINT lcda_not_shortened CHECK (new_due_at >= old_due_at AND new_due_at >= calculated_due_at)');
        DB::unprepared("CREATE TRIGGER lcda_no_update BEFORE UPDATE ON leave_correction_deadline_amendments FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Deadline amendment history is immutable'");
        DB::unprepared("CREATE TRIGGER lcda_no_delete BEFORE DELETE ON leave_correction_deadline_amendments FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Deadline amendment history is immutable'");
    }

    public function down(): void
    {
        throw new RuntimeException('Calendar correction deadline history is forward-only.');
    }
};
