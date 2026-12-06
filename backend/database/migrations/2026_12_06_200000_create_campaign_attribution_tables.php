<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campaign attribution. A landing visit stores the UTM fields, the referrer host and a hashed
 * visitor id (never an IP). Its token travels to the bot as /start c_<token>, and the user who
 * signs up through it gets a user_attributions row with a copy of those fields, so the numbers
 * survive pruning of old visits.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('landing_visits', function (Blueprint $table) {
            $table->id();
            $table->string('token', 24)->unique();
            $table->string('visitor_hash', 64);
            $table->string('utm_source', 100)->nullable();
            $table->string('utm_medium', 100)->nullable();
            $table->string('utm_campaign', 100)->nullable();
            $table->string('utm_content', 100)->nullable();
            $table->string('referrer_host', 100)->nullable();
            $table->string('country', 2)->nullable();
            $table->string('language', 12)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('created_at');
            $table->index(['visitor_hash', 'created_at']);
            $table->index(['utm_campaign', 'utm_content']);
        });

        Schema::create('user_attributions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('landing_visit_id')->nullable()->constrained('landing_visits')->nullOnDelete();
            // How the account was created: telegram (bot /start), email (web form), google, github.
            $table->string('channel', 16);
            $table->string('utm_source', 100)->nullable();
            $table->string('utm_medium', 100)->nullable();
            $table->string('utm_campaign', 100)->nullable();
            $table->string('utm_content', 100)->nullable();
            $table->string('referrer_host', 100)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('created_at');
            $table->index(['utm_campaign', 'utm_content']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_attributions');
        Schema::dropIfExists('landing_visits');
    }
};
