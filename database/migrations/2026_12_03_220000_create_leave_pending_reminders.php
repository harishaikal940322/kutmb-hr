<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_pending_reminder_policies', function (Blueprint $table): void {
            $table->id();
            $table->date('effective_from')->unique();
            $table->string('day_basis', 10);
            $table->unsignedSmallInteger('first_days');
            $table->unsignedSmallInteger('repeat_days')->nullable();
            $table->unsignedSmallInteger('max_notices');
            $table->string('reference', 120);
            $table->foreignId('activated_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('created_at');
        });
        Schema::create('leave_pending_reminder_notices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('policy_id')->constrained('leave_pending_reminder_policies')->restrictOnDelete();
            $table->foreignId('approval_step_id')->constrained('leave_approval_steps')->restrictOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->restrictOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->string('event', 32);
            $table->string('request_reference', 120);
            $table->text('message');
            $table->date('due_on');
            $table->dateTime('created_at');
            $table->dateTime('read_at')->nullable();
            $table->unique(['approval_step_id', 'sequence'], 'lprn_once');
            $table->index(['recipient_id', 'read_at'], 'lprn_unread');
        });
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE leave_pending_reminder_policies ADD CONSTRAINT lprp_valid CHECK (day_basis IN ('CALENDAR','WORKING') AND first_days BETWEEN 1 AND 365 AND max_notices BETWEEN 1 AND 100 AND ((max_notices = 1 AND repeat_days IS NULL) OR (max_notices > 1 AND repeat_days BETWEEN 1 AND 365)))");
            DB::unprepared("CREATE TRIGGER lprp_no_update BEFORE UPDATE ON leave_pending_reminder_policies FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Pending reminder policy is append-only'");
            DB::unprepared("CREATE TRIGGER lprp_no_delete BEFORE DELETE ON leave_pending_reminder_policies FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Pending reminder policy is append-only'");
        }
    }
    public function down(): void
    {
        throw new RuntimeException('Pending reminder policy and delivery history are forward-only.');
    }
};
