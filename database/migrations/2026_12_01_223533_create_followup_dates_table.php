<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('followup_dates', function (Blueprint $table) {
            $table->foreignId('project_id')->constrained();
            $table->string('item_key', 64);
            $table->date('followup_date')->nullable();
            $table->primary(['project_id', 'item_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('followup_dates');
    }
};
