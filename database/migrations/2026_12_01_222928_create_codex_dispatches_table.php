<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('codex_dispatches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained();
            $table->uuid('approval')->unique();
            $table->unsignedInteger('revision');
            $table->text('workspace');
            $table->text('instructions');
            $table->text('prompt');
            $table->string('state');
            $table->uuid('thread_id')->nullable();
            $table->text('result')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('codex_dispatches');
    }
};
