<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('leave_adjustment_batches', function (Blueprint $table): void {
            $table->id();
            $table->string('mode', 12);
            $table->unsignedSmallInteger('leave_year');
            $table->string('bucket', 12);
            $table->unsignedSmallInteger('source_year')->nullable();
            $table->integer('signed_units');
            $table->text('reason');
            $table->string('evidence_reference', 120);
            $table->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->uuid('submission_key')->unique();
            $table->char('payload_hash', 64);
            $table->uuid('decision_key')->nullable()->unique();
            $table->string('status', 12);
            $table->text('decision_reason')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->json('excluded');
            $table->timestamps();
        });
        Schema::table('leave_balance_adjustments', function (Blueprint $table): void {
            $table->foreignId('batch_id')->nullable()->constrained('leave_adjustment_batches')->restrictOnDelete();
            $table->unique(['batch_id', 'employee_id'], 'leave_adjustment_batch_employee_unique');
        });
    }

    public function down(): void
    {
        Schema::table('leave_balance_adjustments', function (Blueprint $table): void {
            $table->dropUnique('leave_adjustment_batch_employee_unique');
            $table->dropConstrainedForeignId('batch_id');
        });
        Schema::dropIfExists('leave_adjustment_batches');
    }
};
