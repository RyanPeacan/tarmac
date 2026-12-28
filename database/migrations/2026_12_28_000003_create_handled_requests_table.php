<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cards', function (Blueprint $table) {
            $table->ulid('claim_id')->nullable();
        });

        Schema::create('handled_requests', function (Blueprint $table) {
            $table->id();
            $table->char('key', 64)->unique();
            $table->char('arguments', 64);
            $table->foreignId('card_id')->constrained()->cascadeOnDelete();
            $table->ulid('claim_id')->nullable();
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('handled_requests');
        Schema::table('cards', function (Blueprint $table) {
            $table->dropColumn('claim_id');
        });
    }
};
