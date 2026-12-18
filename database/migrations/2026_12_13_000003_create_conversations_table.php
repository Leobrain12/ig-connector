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
        Schema::create('conversations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('instagram_account_id')->constrained()->cascadeOnDelete();
            $table->string('igsid');
            $table->string('name')->nullable();
            $table->string('username')->nullable();
            $table->text('avatar_url')->nullable();
            $table->unsignedBigInteger('bitrix_chat_id')->nullable()->index();
            $table->timestamp('last_customer_activity_at')->nullable();
            $table->timestamp('profile_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['instagram_account_id', 'igsid']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('conversations');
    }
};
