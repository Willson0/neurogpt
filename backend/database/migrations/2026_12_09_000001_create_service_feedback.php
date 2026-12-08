<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wa_feedback_state', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('round');
        });
        DB::table('wa_feedback_state')->insert(['id' => 1, 'round' => 1]);

        Schema::create('wa_feedback', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('round_id');
            $table->bigInteger('user_id');
            $table->string('username', 64)->nullable();
            $table->unsignedTinyInteger('rating');
            $table->text('comment');
            $table->unsignedInteger('reward');
            $table->timestamp('created_at');
            $table->timestamp('revoked_at')->nullable();
            $table->bigInteger('revoked_by')->nullable();
            $table->unique(['round_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_feedback');
        Schema::dropIfExists('wa_feedback_state');
    }
};
