<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('dispute_reply_reads', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reply_id')->constrained('order_dispute_event_replies')->cascadeOnDelete();
            $table->timestamp('read_at');

            $table->primary(['user_id', 'reply_id']);
        });

        DB::table('system_configs')->insertOrIgnore([
            'config_key' => 'order_dispute.unread_reply_baseline_id',
            'config_value' => (string) (DB::table('order_dispute_event_replies')->max('id') ?? 0),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dispute_reply_reads');
        DB::table('system_configs')->where('config_key', 'order_dispute.unread_reply_baseline_id')->delete();
    }
};
