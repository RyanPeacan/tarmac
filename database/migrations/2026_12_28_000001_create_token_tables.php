<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_clients', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('is_read_only')->default(false);
            $table->boolean('has_project_limits')->default(false);
            $table->timestamps();
        });

        Schema::create('agent_mcp_client', function (Blueprint $table) {
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mcp_client_id')->constrained()->cascadeOnDelete();
            $table->primary(['agent_id', 'mcp_client_id']);
        });

        Schema::create('mcp_client_project', function (Blueprint $table) {
            $table->foreignId('mcp_client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->primary(['mcp_client_id', 'project_id']);
        });

        // Sanctum's table, with the last two columns added.
        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
            $table->string('last_used_ip', 45)->nullable();
            $table->string('hint', 4)->nullable();
        });

        Schema::table('activities', function (Blueprint $table) {
            $table->string('via')->nullable();
        });

        Schema::table('comments', function (Blueprint $table) {
            $table->string('via')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('comments', function (Blueprint $table) {
            $table->dropColumn('via');
        });
        Schema::table('activities', function (Blueprint $table) {
            $table->dropColumn('via');
        });
        Schema::dropIfExists('personal_access_tokens');
        Schema::dropIfExists('mcp_client_project');
        Schema::dropIfExists('agent_mcp_client');
        Schema::dropIfExists('mcp_clients');
    }
};
