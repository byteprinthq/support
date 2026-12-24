<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What people can ask about. "preset" names one of ours, whose words come in the language of the reader.
        Schema::create('support_subjects', function (Blueprint $table): void {
            $table->id();
            $table->string('preset', 30)->nullable();
            $table->string('name', 80);
            $table->string('help', 300)->default('');
            $table->string('server', 5);
            $table->json('questions');
            $table->boolean('active')->default(true);
            $table->unsignedInteger('place')->default(0);
            $table->timestamps();
        });
        Schema::create('support_tickets', function (Blueprint $table): void {
            $table->id();
            // The only name of a request that ever leaves the panel. Random, so nobody can count through them.
            $table->uuid('uuid')->unique();
            $table->unsignedInteger('user_id')->index();
            $table->unsignedInteger('server_id')->nullable()->index();
            $table->string('server_name', 191)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable()->index();
            $table->string('subject_name', 80);
            $table->string('title', 160);
            $table->json('answers');
            $table->string('state', 10)->index();
            $table->unsignedInteger('assigned_id')->nullable()->index();
            $table->unsignedBigInteger('merged_into')->nullable()->index();
            $table->string('rating', 5)->nullable();
            $table->string('rating_text', 1000)->nullable();
            // Goes up with every change people see, and with every change only the team sees.
            $table->unsignedInteger('rev')->default(1);
            $table->unsignedInteger('team_rev')->default(0);
            $table->unsignedInteger('access_by')->nullable();
            $table->timestamp('access_until')->nullable()->index();
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('last_at')->index();
            $table->timestamp('solved_at')->nullable()->index();
            $table->timestamps();
        });
        Schema::create('support_messages', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('ticket_id')->constrained('support_tickets')->cascadeOnDelete();
            $table->string('kind', 6);
            $table->boolean('inner')->default(false);
            $table->string('side', 6);
            $table->unsignedInteger('user_id')->nullable()->index();
            $table->string('name', 191)->nullable();
            $table->mediumText('text');
            $table->json('data')->nullable();
            $table->timestamp('created_at')->index();
            $table->index(['ticket_id', 'created_at', 'id']);
        });
        Schema::create('support_files', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('message_id')->constrained('support_messages')->cascadeOnDelete();
            $table->unsignedInteger('user_id')->nullable()->index();
            $table->string('name', 191);
            $table->string('kind', 7);
            $table->string('mime', 60);
            $table->unsignedBigInteger('size');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->timestamp('created_at')->index();
        });
        Schema::create('support_guests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ticket_id')->constrained('support_tickets')->cascadeOnDelete();
            $table->unsignedInteger('user_id')->index();
            $table->unique(['ticket_id', 'user_id']);
        });
        Schema::create('support_seen', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ticket_id')->constrained('support_tickets')->cascadeOnDelete();
            $table->unsignedInteger('user_id')->index();
            $table->unsignedBigInteger('message_id');
            $table->unique(['ticket_id', 'user_id']);
        });
        Schema::create('support_members', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('user_id')->unique();
            $table->boolean('answer');
            $table->boolean('assign');
            $table->boolean('manage');
            $table->timestamps();
        });
        Schema::create('support_replies', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80);
            $table->text('text');
            $table->timestamps();
        });
        Schema::create('support_views', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('user_id')->index();
            $table->string('name', 60);
            $table->json('filters');
            $table->timestamps();
        });
        // Something to start with. Whether a server belongs to it: need, may, no.
        foreach (['start' => 'need', 'game' => 'need', 'account' => 'no', 'other' => 'may'] as $preset => $server) {
            DB::table('support_subjects')->insert(['preset' => $preset, 'name' => $preset, 'server' => $server, 'questions' => '[]', 'place' => DB::table('support_subjects')->count(), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        foreach (['views', 'replies', 'members', 'seen', 'guests', 'files', 'messages', 'tickets', 'subjects'] as $table) {
            Schema::dropIfExists("support_$table");
        }
    }
};
