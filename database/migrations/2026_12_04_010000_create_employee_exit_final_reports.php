<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('employee_exit_final_reports', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('case_id')->constrained('employee_exit_cases')->restrictOnDelete();
            $t->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $t->uuid('operation_key')->unique();
            $t->string('attendance_reference',120);
            $t->date('last_attended_on')->nullable();
            $t->unsignedInteger('verified_approved_units');
            $t->json('snapshot');
            $t->char('snapshot_hash',64);
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('employee_exit_report_confirmations', function (Blueprint $t): void {
            $t->foreignId('report_id')->primary()->constrained('employee_exit_final_reports')->restrictOnDelete();
            $t->foreignId('case_id')->unique()->constrained('employee_exit_cases')->restrictOnDelete();
            $t->foreignId('confirmed_by')->constrained('users')->restrictOnDelete();
            $t->string('reference',120);
            $t->timestamp('created_at')->useCurrent();
        });
        if (DB::getDriverName() === 'mysql') {
            foreach (['employee_exit_final_reports'=>'eefr','employee_exit_report_confirmations'=>'eerc'] as $table=>$prefix) {
                DB::unprepared("CREATE TRIGGER {$prefix}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Exit report evidence is append-only'");
                DB::unprepared("CREATE TRIGGER {$prefix}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Exit report evidence is append-only'");
            }
        }
    }
    public function down(): void { throw new RuntimeException('Exit report history is forward-only.'); }
};
