<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "My cards" also hold the built-in Analytics widgets (forecast, insights, top_spending_tags,
 * recurring, largest_expenses, account_balances): kind needs more than 16 characters.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dashboard_cards', function (Blueprint $table) {
            $table->string('kind', 32)->change();
        });
    }

    public function down(): void
    {
        // Built-in rows do not fit the old column (top_spending_tags is 17 characters).
        DB::table('dashboard_cards')->whereNotIn('kind', ['stat', 'chart', 'pie'])->delete();

        Schema::table('dashboard_cards', function (Blueprint $table) {
            $table->string('kind', 16)->change();
        });
    }
};
