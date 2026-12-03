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
            throw new RuntimeException('Calendar reconciliation requires MySQL.');
        }
        $body = DB::table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA', DB::getDatabaseName())
            ->where('TRIGGER_NAME', 'leave_requests_state_transition')->value('ACTION_STATEMENT');
        $old = 'OLD.current_step_order = 1 AND OLD.current_revision = 1 AND OLD.attendance_review_required = 0';
        $new = 'OLD.current_step_order = 1 AND OLD.current_revision >= 1 AND OLD.attendance_review_required = 0';
        if (! is_string($body) || substr_count($body, $old) !== 2) {
            throw new RuntimeException('Inspect installed calendar pending workflow trigger before extending repeated revisions.');
        }
        Schema::create('leave_calendar_notices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('case_id')->constrained('leave_calendar_pending_cases')->restrictOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->restrictOnDelete();
            $table->string('event', 32);
            $table->string('request_reference', 120);
            $table->text('message');
            $table->dateTime('created_at');
            $table->dateTime('read_at')->nullable();
            $table->unique(['case_id', 'recipient_id', 'event'], 'lcan_once');
            $table->index(['recipient_id', 'read_at'], 'lcan_unread');
        });
        DB::unprepared('DROP TRIGGER leave_requests_state_transition');
        try {
            DB::unprepared('CREATE TRIGGER leave_requests_state_transition BEFORE UPDATE ON leave_requests FOR EACH ROW '.str_replace($old, $new, $body));
        } catch (\Throwable $exception) {
            DB::unprepared('CREATE TRIGGER leave_requests_state_transition BEFORE UPDATE ON leave_requests FOR EACH ROW '.$body);
            throw $exception;
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Forward-only calendar reconciliation notices and revision history.');
    }
};
