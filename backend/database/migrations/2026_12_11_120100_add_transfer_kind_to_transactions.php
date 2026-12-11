<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transfers between account tags: one transaction row with kind = 'transfer', a positive amount, and two tag
 * links whose role says the side ('from' / 'to'). A transfer is neither income nor an expense. The link amount
 * stays null for now (room for splits, fees and exchange later). Recurring rules can be transfers too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('kind', 32)->default('standard')->index()->after('amount');
        });

        Schema::table('tag_transaction', function (Blueprint $table) {
            $table->string('role', 32)->nullable()->index();
            $table->decimal('amount', 15, 2)->nullable();
        });

        Schema::table('recurring_transactions', function (Blueprint $table) {
            $table->string('kind', 32)->default('standard')->after('amount');
        });

        Schema::table('recurring_transaction_tag', function (Blueprint $table) {
            $table->string('role', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('recurring_transaction_tag', function (Blueprint $table) {
            $table->dropColumn('role');
        });

        Schema::table('recurring_transactions', function (Blueprint $table) {
            $table->dropColumn('kind');
        });

        Schema::table('tag_transaction', function (Blueprint $table) {
            $table->dropIndex(['role']);
            $table->dropColumn(['role', 'amount']);
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex(['kind']);
            $table->dropColumn('kind');
        });
    }
};
