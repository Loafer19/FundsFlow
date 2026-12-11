<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Calculate balance" becomes a tag role: an account tag (a card, cash, a jar) holds money and can be the
 * source or destination of a transfer; every other tag is a category. Tags that had calc_balance on become
 * accounts, except the 9 seeded root expense categories, which stay categories. An account may start from an
 * initial balance.
 */
return new class extends Migration
{
    private const SEEDED_EXPENSE_ROOTS = [
        'Food & dining',
        'Housing',
        'Transport',
        'Shopping',
        'Bills & subscriptions',
        'Entertainment',
        'Health',
        'Personal',
        'Travel',
    ];

    public function up(): void
    {
        Schema::table('tags', function (Blueprint $table) {
            $table->string('role', 32)->default('category')->index()->after('emoji');
            $table->decimal('initial_balance', 15, 2)->nullable()->after('role');
        });

        // The 9 seeded root expense categories had calc_balance on by default: they stay categories.
        // Any other tag with calc_balance on (a card, cash, a jar the user marked) becomes an account.
        DB::table('tags')
            ->where('calc_balance', true)
            ->where(fn ($query) => $query->whereNotNull('parent_id')->orWhereNotIn('title', self::SEEDED_EXPENSE_ROOTS))
            ->update(['role' => 'account']);

        Schema::table('tags', function (Blueprint $table) {
            $table->dropColumn('calc_balance');
        });
    }

    public function down(): void
    {
        Schema::table('tags', function (Blueprint $table) {
            $table->boolean('calc_balance')->default(false);
        });

        DB::table('tags')->where('role', 'account')->update(['calc_balance' => true]);

        Schema::table('tags', function (Blueprint $table) {
            $table->dropIndex(['role']);
            $table->dropColumn(['role', 'initial_balance']);
        });
    }
};
