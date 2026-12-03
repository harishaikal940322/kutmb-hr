<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        if(DB::getDriverName()!=='mysql') throw new RuntimeException('Positive settlement ledger protection requires MySQL.');
        DB::unprepared(<<<'SQL'
CREATE TRIGGER leave_exit_positive_ledger_guard BEFORE INSERT ON leave_ledger_entries FOR EACH ROW
BEGIN
DECLARE target_employee BIGINT UNSIGNED DEFAULT NULL;
IF NEW.annual_account_id IS NOT NULL THEN
SELECT employee_id INTO target_employee FROM leave_annual_accounts WHERE id=NEW.annual_account_id;
ELSE
SELECT employee_id INTO target_employee FROM leave_tabung_accounts WHERE id=NEW.tabung_account_id;
END IF;
IF EXISTS (SELECT 1 FROM employee_exit_positive_payments p LEFT JOIN employee_exit_positive_payment_decisions d ON d.payment_id=p.id
    WHERE p.employee_id=target_employee AND (d.payment_id IS NULL OR d.decision='APPROVED')) THEN
    IF NOT EXISTS (SELECT 1 FROM employee_exit_positive_payments p
        LEFT JOIN employee_exit_positive_payment_decisions d ON d.payment_id=p.id
        JOIN leave_balance_operations op ON op.id=NEW.balance_operation_id
        WHERE p.employee_id=target_employee AND d.payment_id IS NULL
        AND op.employee_id=target_employee AND op.actor_id=NEW.actor_id AND op.actor_id<>p.prepared_by
        AND BINARY op.operation_type=BINARY 'EXIT_POSITIVE' AND BINARY op.operation_key=BINARY CONCAT('exit-positive:',p.id)
        AND NEW.kind IN ('exit_prorata_reduction','exit_tabung_offset_out','exit_tabung_offset_in','exit_payout_annual','exit_payout_tabung'))
    OR EXISTS (SELECT 1 FROM employee_exit_positive_payments p JOIN employee_exit_positive_payment_decisions d ON d.payment_id=p.id
        WHERE p.employee_id=target_employee AND d.decision='APPROVED') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Exit positive settlement protects ledger; HR reconciliation required';
    END IF;
END IF;
END
SQL);
    }
    public function down(): void { throw new RuntimeException('Exit settlement ledger protection is forward-only.'); }
};
