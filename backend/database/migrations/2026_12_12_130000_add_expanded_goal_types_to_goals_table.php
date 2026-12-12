<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Expanded goal types. Goals live in the budgets table (type = 'goal'); this adds what kind of goal
 * a row is and its per-kind settings. Purely additive: every existing row stays a classic savings
 * goal (or a limit, where the column is ignored).
 *
 * - goal_type: savings (classic target amount) | runway (months of expenses covered) | streak
 *   (no-spend / spending-cap challenge) | debt (payoff countdown) | savings_rate (monthly % saved).
 * - goal_config: JSON settings of that kind (see App\Enums\GoalType::configDefaults()); null for
 *   classic savings goals and limits.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budgets', function (Blueprint $table) {
            $table->string('goal_type', 16)->default('savings')->after('type');
            $table->json('goal_config')->nullable()->after('goal_type');
        });
    }

    public function down(): void
    {
        Schema::table('budgets', function (Blueprint $table) {
            $table->dropColumn(['goal_type', 'goal_config']);
        });
    }
};
