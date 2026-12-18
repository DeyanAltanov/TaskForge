<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('conversations')) {
            Schema::create('conversations', function (Blueprint $table) {
                $table->id();
                $table->string('type', 12);
                $table->timestamps();
            });
        }
        if (!Schema::hasColumn('conversations', 'title')) {
            Schema::table('conversations', fn (Blueprint $table) => $table->string('title', 80)->nullable());
        }

        if (!Schema::hasTable('conversation_participants')) {
            Schema::create('conversation_participants', function (Blueprint $table) {
                $table->id();
                $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->timestamp('last_read_at')->nullable();
                $table->timestamps();
                $table->unique(['conversation_id', 'user_id']);
                $table->index(['user_id', 'conversation_id']);
            });
        }

        if (!Schema::hasTable('messages')) {
            Schema::create('messages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
                $table->foreignId('sender_id')->nullable()->constrained('users')->nullOnDelete();
                $table->text('body');
                $table->timestamp('delivered_at')->nullable();
                $table->timestamp('seen_at')->nullable();
                $table->timestamps();
                $table->index(['conversation_id', 'id']);
            });
        }
        if (!Schema::hasColumn('messages', 'image_path')) {
            Schema::table('messages', fn (Blueprint $table) => $table->string('image_path')->nullable());
        }
        if (!Schema::hasColumn('conversation_participants', 'last_read_message_id')) {
            Schema::table('conversation_participants', fn (Blueprint $table) => $table->unsignedBigInteger('last_read_message_id')->nullable());

            // Retain already-read history in an installation that predated message cursors.
            DB::table('conversation_participants')->whereNotNull('last_read_at')
                ->select('id', 'conversation_id', 'last_read_at')
                ->chunkById(250, function ($participants) {
                    foreach ($participants as $participant) {
                        $cursor = DB::table('messages')->where('conversation_id', $participant->conversation_id)
                            ->where('created_at', '<=', $participant->last_read_at)->max('id');
                        DB::table('conversation_participants')->where('id', $participant->id)
                            ->update(['last_read_message_id' => $cursor]);
                    }
                });
        }
    }

    public function down(): void
    {
        // Chat data predating this migration must not be deleted on rollback.
    }
};
