<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_promotion_cases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('old_assignment_id')->constrained('employee_assignments')->restrictOnDelete();
            $table->foreignId('new_category_id')->constrained('employment_categories')->restrictOnDelete();
            $table->date('effective_on');
            $table->string('old_position', 120);
            $table->string('new_position', 120);
            $table->string('reference', 120);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('assignment_id')->nullable()->unique()->constrained('employee_assignments')->restrictOnDelete();
            $table->foreignId('leave_case_id')->nullable()->unique()->constrained('leave_promotion_cases')->restrictOnDelete();
            $table->string('leave_state', 24)->default('PENDING');
            $table->unique(['employee_id', 'effective_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_promotion_cases');
    }
};
