<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_el_evidence_notices', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('case_id')->constrained('leave_el_evidence_cases')->restrictOnDelete();
            $t->foreignId('recipient_id')->constrained('users')->restrictOnDelete();
            $t->string('event', 40);
            $t->string('request_reference', 100);
            $t->string('message', 255);
            $t->timestamp('created_at')->useCurrent();
            $t->timestamp('read_at')->nullable();
            $t->unique(['case_id', 'recipient_id', 'event'], 'leen_event_once');
            $t->index(['recipient_id', 'read_at'], 'leen_inbox');
        });
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE leave_el_evidence_notices ADD CONSTRAINT leen_event_valid CHECK (event IN ('EL_EVIDENCE_REQUESTED','EL_EVIDENCE_RECEIVED','EL_EVIDENCE_CLOSED'))");
        }
    }

    public function down(): void
    {
        throw new RuntimeException('EL evidence notice history is forward-only.');
    }
};
