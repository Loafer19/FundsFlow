<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the assistant remembers about a user between chats: confirmed sentences (stated) and
 * weighted guesses (inferred). Safe on fresh and existing databases.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('memories')) {
            return;
        }

        Schema::create('memories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16); // stated | inferred
            $table->string('body', 200);
            $table->string('claim_key', 200);
            $table->decimal('weight', 3, 2)->default(1);
            $table->unsignedTinyInteger('supports')->default(1);
            $table->decimal('penalty', 3, 2)->default(0);
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'kind']);
            $table->index(['user_id', 'claim_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('memories');
    }
};
