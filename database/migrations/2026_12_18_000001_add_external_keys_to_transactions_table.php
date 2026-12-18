<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('finance_ticket', 150)->nullable()->after('reference_code');
            $table->string('internal_memo', 150)->nullable()->after('finance_ticket');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn(['finance_ticket', 'internal_memo']);
        });
    }
};
