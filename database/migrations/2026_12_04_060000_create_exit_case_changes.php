<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('employee_exit_case_changes',function(Blueprint $t): void {
            $t->id(); $t->foreignId('case_id')->constrained('employee_exit_cases')->restrictOnDelete();
            $t->uuid('operation_key')->unique(); $t->string('action',10); $t->date('new_end')->nullable();
            $t->date('expected_profile_end')->nullable(); $t->date('expected_start'); $t->date('expected_confirmation')->nullable();
            $t->boolean('was_confirmed'); $t->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $t->string('reference',120); $t->text('reason'); $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('employee_exit_case_change_results',function(Blueprint $t): void {
            $t->foreignId('change_id')->primary()->constrained('employee_exit_case_changes')->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete(); $t->string('decision',12);
            $t->string('reference',120); $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('employee_exit_case_retirements',function(Blueprint $t): void {
            $t->foreignId('case_id')->primary()->constrained('employee_exit_cases')->restrictOnDelete();
            $t->foreignId('change_id')->unique()->constrained('employee_exit_case_changes')->restrictOnDelete();
            $t->foreignId('replacement_case_id')->nullable()->unique()->constrained('employee_exit_cases')->restrictOnDelete();
            $t->string('action',10); $t->timestamp('created_at')->useCurrent();
        });
        // Historical rows may share a date after cancellation. The employee row lock
        // and active-case check serialize all app writers. Preserve the lookup index.
        Schema::table('employee_exit_cases',function(Blueprint $t): void { $t->index(['employee_id','official_end'],'eec_employee_date_history'); });
        Schema::table('employee_exit_cases',function(Blueprint $t): void { $t->dropUnique('eec_employee_date_once'); });
        if(DB::getDriverName()==='mysql') foreach(['employee_exit_case_changes'=>'eecc','employee_exit_case_change_results'=>'eecr','employee_exit_case_retirements'=>'eecrt'] as $table=>$prefix) {
            DB::unprepared("CREATE TRIGGER {$prefix}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Exit case change history is append-only'");
            DB::unprepared("CREATE TRIGGER {$prefix}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Exit case change history is append-only'");
        }
    }
    public function down(): void { throw new RuntimeException('Exit case change history is forward-only.'); }
};
