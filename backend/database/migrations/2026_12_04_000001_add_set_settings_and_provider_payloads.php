<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_photosets', function (Blueprint $table) {
            $table->unsignedBigInteger('model_id')->nullable();
            $table->unsignedInteger('price')->nullable();
        });
        Schema::table('wa_provider_events', function (Blueprint $table) {
            $table->longText('request_body')->nullable();
            $table->longText('response_body')->nullable();
        });
        Schema::table('wa_chat_messages', fn (Blueprint $table) => $table->index('query_log_id'));
    }

    public function down(): void
    {
        Schema::table('wa_chat_messages', fn (Blueprint $table) => $table->dropIndex(['query_log_id']));
        Schema::table('wa_photosets', fn (Blueprint $table) => $table->dropColumn(['model_id', 'price']));
        Schema::table('wa_provider_events', fn (Blueprint $table) => $table->dropColumn(['request_body', 'response_body']));
    }
};
