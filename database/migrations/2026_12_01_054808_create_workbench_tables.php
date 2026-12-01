<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('codex_env')->nullable()->unique();
            $t->timestamps();
        });
        Schema::create('notes', function (Blueprint $t) {
            $t->id();
            $t->text('body');
            $t->json('files');
            $t->json('draft')->nullable();
            $t->text('reply');
            $t->string('state')->default('draft');
            $t->timestamps();
        });
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained();
            $t->foreignId('note_id')->nullable()->constrained('notes');
            $t->string('title');
            $t->text('criteria')->nullable();
            $t->date('scheduled')->nullable()->index();
            $t->string('status')->default('todo');
            $t->unsignedInteger('revision')->default(0);
            $t->string('codex_id')->nullable()->unique();
            $t->string('codex_status')->nullable();
            $t->string('codex_updated')->nullable();
            $t->timestamps();
        });
        Schema::create('events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained();
            $t->foreignId('task_id')->nullable()->constrained();
            $t->string('label');
            $t->string('source')->default('manual');
            $t->string('previous')->nullable();
            $t->unsignedInteger('revision')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['events', 'tasks', 'notes', 'projects'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
