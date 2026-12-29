<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('card_links', function (Blueprint $table) {
            $table->string('pull_request_state')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('card_links', function (Blueprint $table) {
            $table->dropColumn('pull_request_state');
        });
    }
};
