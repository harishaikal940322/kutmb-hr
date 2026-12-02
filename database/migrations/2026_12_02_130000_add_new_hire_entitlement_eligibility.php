<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_annual_entitlement_confirmations', function (Blueprint $table): void {
            $table->date('eligibility_effective_on')->nullable();
            $table->unsignedInteger('prorata_annual_units')->nullable();
            $table->index(['leave_year', 'eligibility_effective_on'], 'laec_due_eligibility_idx');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Immutable entitlement eligibility history must be preserved.');
    }
};
