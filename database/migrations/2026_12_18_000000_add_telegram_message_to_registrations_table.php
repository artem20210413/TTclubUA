<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            // Where the message with the approve/reject buttons was sent, so a decision made in the
            // app can update it. Group chat ids are negative, hence a signed column.
            $table->bigInteger('telegram_chat_id')->nullable()->after('approve');
            $table->unsignedBigInteger('telegram_message_id')->nullable()->after('telegram_chat_id');
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->dropColumn(['telegram_chat_id', 'telegram_message_id']);
        });
    }
};
