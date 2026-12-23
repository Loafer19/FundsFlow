<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saved assistant chat: every web chat item (full JSON, so cards and charts survive a reload) and
 * every Telegram turn as text. Safe to run on fresh and existing databases (skips an existing table).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('agent_messages')) {
            return;
        }

        Schema::create('agent_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 16)->default('web');
            $table->string('role', 16)->default('assistant');
            $table->string('kind', 24)->default('text');
            // The chat item id (web) and the user item id of its turn (edit / regenerate drop the turn).
            $table->string('item_id', 64)->nullable();
            $table->string('turn_id', 64)->nullable();
            // Confirm card nonce, to restore a pending proposal after the session cache expired.
            $table->string('ref', 64)->nullable();
            $table->json('item');
            // Pending proposal payload (server only, never sent to the client).
            $table->json('pending')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'id']);
            $table->index(['user_id', 'item_id']);
            $table->index(['user_id', 'ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_messages');
    }
};
