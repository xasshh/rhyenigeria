<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** How the person on an answered call felt (supportive / undecided / unhappy), as the operator records it. */
    public function up(): void
    {
        Schema::table('voice_calls', function (Blueprint $table) {
            $table->string('mood', 16)->nullable()->after('note');
            $table->index(['created_at', 'mood']);
        });
    }

    public function down(): void
    {
        Schema::table('voice_calls', function (Blueprint $table) {
            $table->dropIndex(['created_at', 'mood']);
            $table->dropColumn('mood');
        });
    }
};
