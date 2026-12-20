<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('profiles', function (Blueprint $t) {
            $t->id();
            $t->string('scope', 16);
            $t->string('username', 100);
            $t->unsignedBigInteger('external_id')->nullable();
            $t->string('display_name')->nullable();
            $t->unsignedBigInteger('likes')->nullable();
            $t->json('raw_payload')->nullable();
            $t->string('refresh_status', 16)->nullable();
            $t->string('failure_summary')->nullable();
            foreach (['last_attempt_at', 'last_success_at', 'next_due_at'] as $date) {
                $t->dateTime($date)->nullable();
            }
            $t->unsignedBigInteger('issued_seq')->default(0);
            $t->unsignedBigInteger('accepted_seq')->default(0);
            $t->timestamps();
            $t->unique(['scope', 'username']);
            $t->unique(['scope', 'external_id']);
            $t->index(['scope', 'next_due_at']);
        });
        Schema::create('profile_user', function (Blueprint $t) {
            $t->foreignId('profile_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->primary(['profile_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profile_user');
        Schema::dropIfExists('profiles');
    }
};
