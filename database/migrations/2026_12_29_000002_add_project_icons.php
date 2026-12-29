<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->string('icon_path')->nullable();
            $table->string('icon_type')->nullable();
            $table->unsignedInteger('icon_size')->nullable();
        });

        Schema::table('file_addresses', function (Blueprint $table) {
            $table->foreignId('card_id')->nullable()->change();
            $table->foreignId('project_id')->nullable()->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        DB::table('file_addresses')->whereNull('card_id')->delete();

        Schema::table('file_addresses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('project_id');
            $table->foreignId('card_id')->nullable(false)->change();
        });

        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn(['icon_path', 'icon_type', 'icon_size']);
        });
    }
};
