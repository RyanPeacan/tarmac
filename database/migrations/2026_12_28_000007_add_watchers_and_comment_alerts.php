<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('card_watchers', function (Blueprint $table) {
            $table->foreignId('card_id')->constrained()->cascadeOnDelete();
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->primary(['card_id', 'agent_id']);
        });

        Schema::table('lists', function (Blueprint $table) {
            $table->boolean('sends_comment_webhooks')->default(false);
        });

        Schema::table('webhooks', function (Blueprint $table) {
            $table->boolean('includes_text')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('webhooks', function (Blueprint $table) {
            $table->dropColumn('includes_text');
        });

        Schema::table('lists', function (Blueprint $table) {
            $table->dropColumn('sends_comment_webhooks');
        });

        Schema::dropIfExists('card_watchers');
    }
};
