<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('employee_exit_positive_payments',function(Blueprint $t): void {
            $t->id(); $t->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $t->foreignId('report_id')->constrained('employee_exit_final_reports')->restrictOnDelete();
            $t->uuid('operation_key')->unique(); $t->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $t->date('paid_on'); $t->string('payment_reference',120); $t->unsignedBigInteger('annual_units'); $t->unsignedBigInteger('tabung_units');
            $t->text('note'); $t->char('snapshot_hash',64); $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('employee_exit_positive_payment_decisions',function(Blueprint $t): void {
            $t->foreignId('payment_id')->primary()->constrained('employee_exit_positive_payments', indexName:'eeppd_payment_fk')->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users',indexName:'eeppd_actor_fk')->restrictOnDelete();
            $t->string('decision',12); $t->string('reference',120);
            $t->foreignId('balance_operation_id')->nullable()->unique('eeppd_operation_uq')->constrained('leave_balance_operations',indexName:'eeppd_operation_fk')->restrictOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });
        if(DB::getDriverName()==='mysql') {
            DB::statement("ALTER TABLE employee_exit_positive_payment_decisions ADD CONSTRAINT eeppd_shape CHECK ((decision='APPROVED' AND balance_operation_id IS NOT NULL) OR (decision='REJECTED' AND balance_operation_id IS NULL))");
            foreach(['employee_exit_positive_payments'=>'eepp','employee_exit_positive_payment_decisions'=>'eeppd'] as $table=>$prefix) {
                DB::unprepared("CREATE TRIGGER {$prefix}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Positive exit payment history is append-only'");
                DB::unprepared("CREATE TRIGGER {$prefix}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Positive exit payment history is append-only'");
            }
        }
    }
    public function down(): void { throw new RuntimeException('Exit payment history is forward-only.'); }
};
