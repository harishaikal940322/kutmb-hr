<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            throw new RuntimeException('Correction expiry requires the existing MySQL workflow guard.');
        }
        $trigger = DB::table('information_schema.TRIGGERS')
            ->where('TRIGGER_SCHEMA', DB::getDatabaseName())->where('TRIGGER_NAME', 'leave_requests_state_transition')
            ->first(['ACTION_STATEMENT as body']);
        $body = $trigger?->body;
        $needle = "IF transition_valid = FALSE THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The leave request workflow transition is invalid'; END IF;";
        if (! is_string($body) || substr_count($body, $needle) !== 1) {
            throw new RuntimeException('Inspect the current workflow trigger before installing correction expiry.');
        }
        Schema::table('leave_correction_policies', function (Blueprint $table): void {
            $table->foreignId('activated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('activated_at')->nullable();
            $table->string('activation_reference', 120)->nullable();
        });
        Schema::table('leave_correction_deadlines', function (Blueprint $table): void {
            $table->boolean('enforced')->default(false);
            $table->dateTime('review_opened_at')->nullable();
            $table->string('finding', 20)->nullable();
            $table->text('finding_evidence')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->foreignId('recovered_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('close_reason', 100)->nullable();
            $table->index(['enforced', 'closed_at', 'resubmitted_at'], 'lcd_expiry_scan');
        });
        Schema::create('leave_correction_notices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('deadline_id')->constrained('leave_correction_deadlines')->restrictOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->restrictOnDelete();
            $table->string('event', 24);
            $table->string('request_reference', 100);
            $table->text('message');
            $table->dateTime('created_at');
            $table->dateTime('read_at')->nullable();
            $table->unique(['deadline_id', 'recipient_id', 'event'], 'lcn_once');
            $table->index(['recipient_id', 'read_at']);
        });
        // Preserve the installed trigger, including later cancellation/resubmission fixes.
        $branch = <<<'SQL'
IF transition_valid = FALSE AND OLD.leave_type = 'AL' AND OLD.status = 'DRAFT'
AND OLD.current_step_order IS NULL AND NEW.status = 'CANCELLED'
AND NEW.current_step_order IS NULL AND NEW.current_revision = OLD.current_revision
AND NEW.attendance_review_required = OLD.attendance_review_required
AND OLD.attendance_review_required = 0 AND EXISTS (
    SELECT 1 FROM leave_request_revisions r
    JOIN leave_correction_deadlines d ON d.revision_id = r.id
    JOIN leave_workflow_actions a ON a.id = d.return_action_id AND a.revision_id = r.id AND a.action_code = 'RETURN_FOR_CORRECTION'
    JOIN leave_reservations b ON b.id = r.reservation_id AND b.status = 'RELEASED'
    WHERE r.request_id = OLD.id AND r.revision = OLD.current_revision
    AND d.enforced = 1 AND d.resubmitted_at IS NULL AND d.closed_at > d.proposed_due_at
    AND d.close_reason = 'CORRECTION_DEADLINE_EXPIRED'
    AND NOT EXISTS (SELECT 1 FROM leave_reservations hold_row WHERE hold_row.active_request_key = OLD.request_key)
    AND EXISTS (SELECT 1 FROM leave_request_days day_row WHERE day_row.revision_id = r.id)
    AND (NOT EXISTS (SELECT 1 FROM leave_request_days day_row WHERE day_row.revision_id = r.id AND day_row.leave_date <= DATE(d.closed_at))
        OR (d.finding = 'NOT_USED' AND d.reviewed_by IS NOT NULL AND d.recovered_by IS NOT NULL
            AND d.reviewed_at IS NOT NULL AND d.finding_evidence IS NOT NULL
            AND NOT EXISTS (SELECT 1 FROM leave_request_days day_row WHERE day_row.revision_id = r.id AND day_row.leave_date >= DATE(d.reviewed_at))))
) THEN SET transition_valid = TRUE; END IF;
SQL;
        $replacement = str_replace($needle, $branch."\n".$needle, $body);
        // Install only after all supporting schema exists; restore original on DDL failure.
        DB::unprepared('DROP TRIGGER leave_requests_state_transition');
        try {
            DB::unprepared('CREATE TRIGGER leave_requests_state_transition BEFORE UPDATE ON leave_requests FOR EACH ROW '.$replacement);
        } catch (\Throwable $exception) {
            DB::unprepared('CREATE TRIGGER leave_requests_state_transition BEFORE UPDATE ON leave_requests FOR EACH ROW '.$body);
            throw $exception;
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Correction expiry audit and workflow integrity are forward-only.');
    }
};
