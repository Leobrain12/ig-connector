<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('conversation_id')->constrained()->cascadeOnDelete();
            $table->string('mid', 512)->nullable()->unique();
            $table->string('direction');
            $table->string('source');
            $table->unsignedBigInteger('bitrix_message_id')->nullable();
            $table->text('text')->nullable();
            $table->string('text_hash', 64)->nullable();
            $table->text('attachments')->nullable();
            $table->string('status');
            $table->text('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['conversation_id', 'bitrix_message_id']);
            $table->index(['conversation_id', 'source', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('messages');
    }
};
