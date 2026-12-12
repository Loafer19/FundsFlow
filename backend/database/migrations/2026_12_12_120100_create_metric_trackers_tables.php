<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Readings & snapshots ("My cards" → Metric tracker): numbers the user logs by hand, apart from payments.
 * A meter (electricity kWh, car km) counts what was used between two readings; a snapshot (investments,
 * savings) is a value at a date. A tracker linked to a category tag gets a cost per unit (meter mode).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('metric_trackers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 100);
            $table->string('unit', 24);
            $table->string('mode', 16)->default('meter');
            $table->foreignId('tag_id')->nullable()->constrained('tags')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('metric_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tracker_id')->constrained('metric_trackers')->cascadeOnDelete();
            $table->decimal('value', 15, 4);
            $table->date('recorded_at');
            $table->string('note', 255)->nullable();
            $table->timestamps();
            $table->index(['tracker_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('metric_readings');
        Schema::dropIfExists('metric_trackers');
    }
};
