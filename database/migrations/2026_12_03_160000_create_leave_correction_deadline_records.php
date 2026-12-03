<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_correction_policies', function (Blueprint $table): void {
            $table->id();
            $table->date('effective_from')->unique();
            $table->unsignedSmallInteger('working_days');
            $table->time('cutoff_time');
            $table->unsignedSmallInteger('reminder_days_before');
            $table->string('reference', 120);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
        });
        Schema::create('leave_correction_deadlines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('revision_id')->unique()->constrained('leave_request_revisions')->restrictOnDelete();
            $table->foreignId('return_action_id')->unique()->constrained('leave_workflow_actions')->restrictOnDelete();
            $table->foreignId('policy_id')->nullable()->constrained('leave_correction_policies')->restrictOnDelete();
            $table->unsignedSmallInteger('working_days');
            $table->time('cutoff_time');
            $table->unsignedSmallInteger('reminder_days_before');
            $table->dateTime('returned_at');
            $table->dateTime('proposed_due_at')->nullable();
            $table->date('proposed_reminder_on')->nullable();
            $table->json('working_date_snapshot')->nullable();
            $table->string('review_reason', 120)->nullable();
            $table->dateTime('resubmitted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_correction_deadlines');
        Schema::dropIfExists('leave_correction_policies');
    }
};
