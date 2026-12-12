<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A tag may carry a default transaction type ("Fuel" on the tag Car): picking the tag on a new
 * transaction selects that type (and shows its fields) unless a type was already chosen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tags', function (Blueprint $table) {
            $table->foreignId('default_transaction_type_id')
                ->nullable()
                ->after('initial_balance')
                ->constrained('transaction_types')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tags', function (Blueprint $table) {
            $table->dropConstrainedForeignId('default_transaction_type_id');
        });
    }
};
