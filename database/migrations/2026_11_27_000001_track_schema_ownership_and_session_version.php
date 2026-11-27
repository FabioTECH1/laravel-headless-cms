<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_schema_tables', function (Blueprint $table) {
            $table->string('table_name')->primary();
            $table->string('content_type_id');
            $table->string('kind');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('session_version')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_schema_tables');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('session_version'));
    }
};
