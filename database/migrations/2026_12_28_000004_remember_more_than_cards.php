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
        Schema::table('handled_requests', function (Blueprint $table) {
            $table->dropForeign(['card_id']);
            $table->renameColumn('card_id', 'result_id');
            $table->string('result_type')->nullable();
        });

        DB::table('handled_requests')->update(['result_type' => 'card']);

        Schema::table('handled_requests', function (Blueprint $table) {
            $table->string('result_type')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        DB::table('handled_requests')
            ->where('result_type', '!=', 'card')
            ->orWhereNotIn('result_id', DB::table('cards')->select('id'))
            ->delete();

        Schema::table('handled_requests', function (Blueprint $table) {
            $table->dropColumn('result_type');
            $table->renameColumn('result_id', 'card_id');
        });

        Schema::table('handled_requests', function (Blueprint $table) {
            $table->foreign('card_id')->references('id')->on('cards')->cascadeOnDelete();
        });
    }
};
