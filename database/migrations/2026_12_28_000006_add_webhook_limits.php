<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('webhooks', function (Blueprint $table) {
            $table->unsignedInteger('failures')->default(0);
            $table->timestamp('paused_at')->nullable();
            $table->string('pause_reason')->nullable();
        });

        Schema::table('lists', function (Blueprint $table) {
            $table->unsignedInteger('resend_minutes')->nullable();
        });

        Schema::table('cards', function (Blueprint $table) {
            $table->timestamp('announced_at')->nullable();
            $table->timestamp('webhooks_paused_at')->nullable();
            $table->timestamp('webhooks_resumed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cards', function (Blueprint $table) {
            $table->dropColumn(['announced_at', 'webhooks_paused_at', 'webhooks_resumed_at']);
        });

        Schema::table('lists', function (Blueprint $table) {
            $table->dropColumn('resend_minutes');
        });

        Schema::table('webhooks', function (Blueprint $table) {
            $table->dropColumn(['failures', 'paused_at', 'pause_reason']);
        });
    }
};
