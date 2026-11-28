<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Where a coordinator or polling unit agent was when they last signed in (asked once, after sign-in). */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->decimal('login_lat', 9, 6)->nullable();
            $table->decimal('login_lng', 9, 6)->nullable();
            $table->float('login_accuracy')->nullable();
            $table->timestamp('login_located_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['login_lat', 'login_lng', 'login_accuracy', 'login_located_at']));
    }
};
