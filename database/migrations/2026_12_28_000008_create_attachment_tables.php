<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('card_id')->constrained()->cascadeOnDelete();
            $table->morphs('uploader');
            $table->string('via')->nullable();
            $table->string('name');
            $table->string('type');
            $table->unsignedBigInteger('size');
            $table->string('path');
            $table->timestamps();
        });

        Schema::create('file_addresses', function (Blueprint $table) {
            $table->id();
            $table->string('secret_hash', 64)->unique();
            $table->morphs('client');
            $table->foreignId('agent_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('card_id')->constrained()->cascadeOnDelete();
            $table->foreignId('attachment_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->timestamp('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_addresses');
        Schema::dropIfExists('attachments');
    }
};
