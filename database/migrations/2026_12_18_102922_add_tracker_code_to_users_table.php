<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The phone-app tracking code: only its SHA-256 is kept, the person sees the code once. */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('tracker_code_hash', 64)->nullable()->unique();
            $table->timestamp('tracker_code_created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['tracker_code_hash']);
            $table->dropColumn(['tracker_code_hash', 'tracker_code_created_at']);
        });
    }
};
