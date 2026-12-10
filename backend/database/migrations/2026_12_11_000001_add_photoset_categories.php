<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_photosets', function (Blueprint $table) {
            $table->string('category', 80)->nullable();
            $table->string('subcategory', 80)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('wa_photosets', fn (Blueprint $table) => $table->dropColumn(['category', 'subcategory']));
    }
};
