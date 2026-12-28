<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lists', function (Blueprint $table) {
            $table->boolean('sends_landing_webhooks')->default(false);
        });

        Schema::create('webhooks', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('address');
            $table->text('secret');
            $table->boolean('has_project_limits')->default(false);
            $table->timestamps();
        });

        Schema::create('list_webhook', function (Blueprint $table) {
            $table->foreignId('list_id')->constrained('lists')->cascadeOnDelete();
            $table->foreignId('webhook_id')->constrained()->cascadeOnDelete();
            $table->primary(['list_id', 'webhook_id']);
        });

        Schema::create('agent_webhook', function (Blueprint $table) {
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->foreignId('webhook_id')->constrained()->cascadeOnDelete();
            $table->primary(['agent_id', 'webhook_id']);
        });

        Schema::create('project_webhook', function (Blueprint $table) {
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('webhook_id')->constrained()->cascadeOnDelete();
            $table->primary(['project_id', 'webhook_id']);
        });

        Schema::create('webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('webhook_id')->constrained()->cascadeOnDelete();
            $table->string('event_id');
            $table->string('event_type');
            $table->foreignId('card_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->mediumText('body');
            $table->string('status');
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->string('error')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('created_at')->index();

            $table->unique(['webhook_id', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('project_webhook');
        Schema::dropIfExists('agent_webhook');
        Schema::dropIfExists('list_webhook');
        Schema::dropIfExists('webhooks');
        Schema::table('lists', function (Blueprint $table) {
            $table->dropColumn('sends_landing_webhooks');
        });
    }
};
