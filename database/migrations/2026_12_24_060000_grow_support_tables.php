<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_tickets', function (Blueprint $table): void {
            // 0 low, 1 normal, 2 high, 3 urgent.
            $table->unsignedTinyInteger('priority')->default(1);
            // Out of the way until then. A message of the person brings it back earlier.
            $table->timestamp('later_until')->nullable()->index();
            // Until when the team wants to have answered, counted in support hours. Empty while the person has the word.
            $table->timestamp('due_at')->nullable()->index();
            // The team was told that it waits too long.
            $table->timestamp('late_at')->nullable();
            // The person was reminded that we wait for them.
            $table->timestamp('reminded_at')->nullable();
            $table->index(['state', 'merged_into', 'last_at']);
        });
        Schema::table('support_subjects', function (Blueprint $table): void {
            // Who hears of requests about it. Empty: everybody.
            $table->json('team')->nullable();
            $table->boolean('turn')->default(false);
            $table->unsignedInteger('last_given')->nullable();
            // Hours until the first answer; empty: as for all others.
            $table->unsignedSmallInteger('target_hours')->nullable();
            $table->unsignedTinyInteger('priority')->default(1);
            $table->text('first')->nullable();
        });
        Schema::create('support_tags', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 40)->unique();
        });
        Schema::create('support_ticket_tags', function (Blueprint $table): void {
            $table->foreignId('ticket_id')->constrained('support_tickets')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('support_tags')->cascadeOnDelete();
            $table->primary(['ticket_id', 'tag_id']);
        });
        // Help the owner writes once, offered while somebody asks.
        Schema::create('support_articles', function (Blueprint $table): void {
            $table->id();
            $table->string('title', 120);
            $table->text('text');
            // Other words people use for it.
            $table->string('words', 300)->default('');
            // Only for readers of this language; empty: for all.
            $table->string('language', 10)->default('');
            $table->unsignedBigInteger('subject_id')->nullable()->index();
            $table->boolean('active')->default(true);
            $table->unsignedInteger('place')->default(0);
            $table->unsignedInteger('helped')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['ticket_tags', 'tags', 'articles'] as $table) {
            Schema::dropIfExists("support_$table");
        }
        if (Schema::hasTable('support_tickets')) {
            Schema::table('support_tickets', function (Blueprint $table): void {
                $table->dropIndex(['state', 'merged_into', 'last_at']);
                $table->dropColumn(['priority', 'later_until', 'due_at', 'late_at', 'reminded_at']);
            });
            Schema::table('support_subjects', fn (Blueprint $table) => $table->dropColumn(['team', 'turn', 'last_given', 'target_hours', 'priority', 'first']));
        }
    }
};
