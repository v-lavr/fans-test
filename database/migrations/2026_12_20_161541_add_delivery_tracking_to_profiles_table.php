<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->uuid('dispatch_id')->nullable();
            $table->unsignedSmallInteger('fetch_attempts')->default(0);
            $table->dateTime('retry_at')->nullable();
            $table->index(['scope', 'refresh_status', 'retry_at']);
        });

        DB::table('profiles')->where('refresh_status', 'failed')
            ->whereNotIn('failure_summary', ['HTTP 404', 'HTTP 410'])
            ->update(['retry_at' => now()->addHour()]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropIndex(['scope', 'refresh_status', 'retry_at']);
            $table->dropColumn(['dispatch_id', 'fetch_attempts', 'retry_at']);
        });
    }
};
