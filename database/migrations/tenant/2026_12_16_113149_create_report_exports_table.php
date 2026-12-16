<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per Excel file a user asked for. The file is made in the background and kept a few days, so the row carries
     * its progress and where the file is. `user_id` is a central user id (no foreign key across databases).
     */
    public function up(): void
    {
        Schema::create('report_exports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('title');
            $table->string('file_name');
            $table->string('status', 20)->index();
            $table->string('sheet_name')->nullable();
            $table->unsignedInteger('rows_written')->default(0);
            $table->string('stored_path')->nullable();
            $table->string('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_exports');
    }
};
