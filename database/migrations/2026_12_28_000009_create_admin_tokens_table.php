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
        Schema::create('admin_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->json('allowed_ips');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        DB::table('personal_access_tokens')->where('tokenable_type', 'admin_token')->delete();
        Schema::dropIfExists('admin_tokens');
    }
};
