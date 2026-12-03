<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_exit_cases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('exit_type', 20);
            $table->date('notice_received_on')->nullable();
            $table->date('official_end');
            $table->string('reference', 120);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['employee_id', 'official_end'], 'eec_employee_date_once');
        });
        Schema::create('employee_exit_confirmations', function (Blueprint $table): void {
            $table->foreignId('case_id')->primary()->constrained('employee_exit_cases')->restrictOnDelete();
            $table->foreignId('confirmed_by')->constrained('users')->restrictOnDelete();
            $table->string('reference', 120);
            $table->timestamp('created_at')->useCurrent();
        });
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE employee_exit_cases ADD CONSTRAINT eec_shape CHECK (exit_type IN ('RESIGNATION','RETIREMENT','CONTRACT_END') AND ((exit_type = 'RESIGNATION' AND notice_received_on IS NOT NULL AND notice_received_on <= official_end) OR (exit_type <> 'RESIGNATION' AND notice_received_on IS NULL)))");
            foreach (['employee_exit_cases' => 'eec', 'employee_exit_confirmations' => 'eex'] as $table => $prefix) {
                DB::unprepared("CREATE TRIGGER {$prefix}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Exit case evidence is append-only'");
                DB::unprepared("CREATE TRIGGER {$prefix}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Exit case evidence is append-only'");
            }
        }
    }
    public function down(): void
    {
        throw new RuntimeException('Exit case history is forward-only.');
    }
};
