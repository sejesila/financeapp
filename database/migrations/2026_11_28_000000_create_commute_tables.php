<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('commute_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            // Expenses in this category count as the cost of cycling.
            $table->foreignId('category_id')->constrained();
            $table->decimal('daily_fare', 10, 2)->default(500);
            $table->unsignedTinyInteger('target_days_per_week')->default(3);
            $table->timestamps();
        });

        Schema::create('commute_rides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->decimal('fare_saved', 10, 2); // snapshot: fare changes don't rewrite history
            $table->timestamps();

            $table->index(['user_id', 'date']); // several rides a day are allowed
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commute_rides');
        Schema::dropIfExists('commute_settings');
    }
};
