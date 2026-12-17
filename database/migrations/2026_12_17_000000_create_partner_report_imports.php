<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per delivery that was applied to partner_reports. It answers
     * "which file produced these numbers?" and lets the import recognise a
     * delivery it has already applied.
     */
    public function up(): void
    {
        Schema::create('partner_report_imports', function (Blueprint $table) {
            $table->id();
            $table->string('partner');
            $table->char('file_sha256', 64);
            $table->string('file_name');
            $table->date('first_day');
            $table->date('last_day');
            $table->unsignedInteger('days_count');
            $table->unsignedInteger('rows_count');
            $table->timestamp('imported_at');
            $table->index(['partner', 'file_sha256']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_report_imports');
    }
};
