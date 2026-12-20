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
            $table->uuid('attempt_id')->nullable();
            $table->unsignedBigInteger('revision')->nullable();
            $table->dropColumn(['issued_seq', 'accepted_seq']);
        });

        DB::table('profiles')
            ->whereRaw("JSON_TYPE(raw_payload->'$.revision') = 'INTEGER'")
            ->whereRaw("raw_payload->'$.revision' >= 0")
            ->update(['revision' => DB::raw("raw_payload->>'$.revision'")]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->unsignedBigInteger('issued_seq')->default(0);
            $table->unsignedBigInteger('accepted_seq')->default(0);
            $table->dropColumn(['attempt_id', 'revision']);
        });
    }
};
