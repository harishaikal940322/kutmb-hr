<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        if (DB::getDriverName() !== 'mysql') throw new RuntimeException('Calendar review history requires MySQL.');
        Schema::create('leave_calendar_review_cases', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('calendar_version_id')->constrained('leave_calendar_versions', indexName:'lcrc_version_fk')->restrictOnDelete();
            $t->foreignId('request_id')->constrained('leave_requests', indexName:'lcrc_request_fk')->restrictOnDelete();
            $t->foreignId('revision_id')->constrained('leave_request_revisions', indexName:'lcrc_revision_fk')->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users', indexName:'lcrc_actor_fk')->restrictOnDelete();
            $t->string('kind',32); $t->text('reason'); $t->unsignedInteger('before_units'); $t->unsignedInteger('proposed_units')->nullable();
            $t->json('snapshot'); $t->timestamp('created_at')->useCurrent();
            $t->unique(['calendar_version_id','request_id'], 'lcrc_once');
        });
        Schema::create('leave_calendar_review_actions', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('case_id')->constrained('leave_calendar_review_cases', indexName:'lcra_case_fk')->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users', indexName:'lcra_actor_fk')->restrictOnDelete();
            $t->string('action',32); $t->string('reference',120); $t->text('note'); $t->uuid('operation_key')->unique('lcra_operation_uq');
            $t->string('observed_request_status',40); $t->unsignedInteger('observed_revision'); $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('leave_calendar_review_notices', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('case_id')->constrained('leave_calendar_review_cases', indexName:'lcrn_case_fk')->restrictOnDelete();
            $t->foreignId('recipient_id')->constrained('users', indexName:'lcrn_recipient_fk')->restrictOnDelete();
            $t->string('event',32); $t->string('request_reference',120); $t->text('message');
            $t->dateTime('created_at'); $t->dateTime('read_at')->nullable();
            $t->unique(['case_id','recipient_id','event'], 'lcrn_once'); $t->index(['recipient_id','read_at'],'lcrn_unread');
        });
        foreach (['leave_calendar_review_cases' => 'lcrc', 'leave_calendar_review_actions' => 'lcra'] as $table => $prefix) {
            DB::unprepared("CREATE TRIGGER {$prefix}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Calendar review history is immutable'");
            DB::unprepared("CREATE TRIGGER {$prefix}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Calendar review history is immutable'");
        }
    }
    public function down(): void { throw new RuntimeException('Calendar review history is forward-only.'); }
};
