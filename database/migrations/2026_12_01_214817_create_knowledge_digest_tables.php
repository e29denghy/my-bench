<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('knowledge_projects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->unique()->constrained();
            $table->string('source')->unique();
            $table->string('fingerprint');
            $table->boolean('available')->default(true);
            $table->text('summary');
            $table->json('followups');
        });
        Schema::create('knowledge_topics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('knowledge_project_id')->constrained();
            $table->date('day')->index();
            $table->string('topic');
            $table->text('detail');
            $table->string('file');
            $table->unsignedInteger('line');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('knowledge_topics');
        Schema::dropIfExists('knowledge_projects');
    }
};
