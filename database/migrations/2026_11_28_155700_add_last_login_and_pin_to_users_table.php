<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When each person last signed in (for the command centre's report on them), and a fixed spot
     * coordinators pin from their dashboard (members keep theirs on member_profiles).
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('last_login_at')->nullable();
            $table->decimal('pin_lat', 9, 6)->nullable();
            $table->decimal('pin_lng', 9, 6)->nullable();
            $table->timestamp('pinned_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['last_login_at', 'pin_lat', 'pin_lng', 'pinned_at']));
    }
};
