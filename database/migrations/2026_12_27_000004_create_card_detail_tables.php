<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agents', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('color');
            $table->text('description')->nullable();
            $table->timestamps();
        });

        // SQLite rebuilds the table for this, which would empty tables that point at cards. Keep it before them.
        Schema::table('cards', function (Blueprint $table) {
            $table->foreignId('claimed_by')->nullable()->constrained('agents')->nullOnDelete();
            $table->timestamp('claim_active_at')->nullable();
        });

        Schema::create('comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('card_id')->constrained()->cascadeOnDelete();
            $table->morphs('author');
            $table->mediumText('body');
            $table->timestamps();
        });

        Schema::create('checklist_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('card_id')->constrained()->cascadeOnDelete();
            $table->text('text');
            $table->boolean('is_done')->default(false);
            $table->timestamps();
        });

        Schema::create('card_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('card_id')->constrained()->cascadeOnDelete();
            $table->text('url');
            $table->string('title')->nullable();
            $table->timestamps();
        });

        Schema::create('labels', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('color');
            $table->timestamps();
        });

        Schema::create('card_label', function (Blueprint $table) {
            $table->foreignId('card_id')->constrained()->cascadeOnDelete();
            $table->foreignId('label_id')->constrained()->cascadeOnDelete();
            $table->primary(['card_id', 'label_id']);
        });

        Schema::create('card_blockers', function (Blueprint $table) {
            $table->foreignId('card_id')->constrained()->cascadeOnDelete();
            $table->foreignId('blocker_id')->constrained('cards')->cascadeOnDelete();
            $table->primary(['card_id', 'blocker_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('card_blockers');
        Schema::dropIfExists('card_label');
        Schema::dropIfExists('labels');
        Schema::dropIfExists('card_links');
        Schema::dropIfExists('checklist_items');
        Schema::dropIfExists('comments');

        Schema::table('cards', function (Blueprint $table) {
            $table->dropConstrainedForeignId('claimed_by');
            $table->dropColumn('claim_active_at');
        });

        Schema::dropIfExists('agents');
    }
};
