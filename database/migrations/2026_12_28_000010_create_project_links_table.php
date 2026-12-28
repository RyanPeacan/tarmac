<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('app', 50);
            $table->string('machine_id', 191);
            $table->string('machine');
            $table->string('app_project_id', 191);
            $table->boolean('is_placed_by_hand')->default(false);
            $table->timestamps();

            $table->unique(['app', 'machine_id', 'app_project_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_links');
    }
};
