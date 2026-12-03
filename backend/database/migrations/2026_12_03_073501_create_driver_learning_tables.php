<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coaching_outcomes', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('id')->constrained()->nullOnDelete();
        });

        Schema::table('driving_sessions', function (Blueprint $table) {
            $table->json('setup_snapshot')->nullable()->after('active_coaching_plan');
        });

        Schema::create('driver_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('laps_analyzed')->default(0);
            $table->json('habit_counts')->nullable();
            $table->json('issue_effectiveness')->nullable();
            $table->json('car_fuel_history')->nullable();
            $table->json('best_setups')->nullable();
            $table->timestamp('g61_synced_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_profiles');

        Schema::table('driving_sessions', function (Blueprint $table) {
            $table->dropColumn('setup_snapshot');
        });

        Schema::table('coaching_outcomes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
