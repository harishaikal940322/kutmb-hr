<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_promotion_cases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->date('effective_on');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->foreignId('assignment_id')->nullable()->unique()->constrained('employee_assignments')->restrictOnDelete();
            $table->foreignId('validated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('validated_at')->nullable();
            $table->string('evidence_reference', 120)->nullable();
            $table->json('employment')->nullable();
            $table->json('calculation')->nullable();
            $table->timestamp('calculated_at')->nullable();
            $table->foreignId('cap_confirmation_id')->nullable()->unique()->constrained('leave_tabung_cap_confirmations')->restrictOnDelete();
            $table->foreignId('adjustment_id')->nullable()->unique()->constrained('leave_balance_adjustments')->restrictOnDelete();
            $table->unique(['employee_id', 'effective_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_promotion_cases');
    }
};
