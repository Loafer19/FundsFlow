<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Personal transaction webhook (Apple Pay via iOS Shortcuts, Google Wallet via MacroDroid / Tasker).
        // Only the SHA-256 of the token is stored; the plain token is shown once when it is created.
        Schema::create('wallet_webhooks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->string('token_prefix', 16);
            $table->boolean('enabled')->default(true);
            $table->foreignId('default_account_tag_id')->nullable()->constrained('tags')->nullOnDelete();
            $table->boolean('auto_match_tags')->default(true);
            $table->timestamp('last_received_at')->nullable();
            $table->unsignedInteger('received_count')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_webhooks');
    }
};
