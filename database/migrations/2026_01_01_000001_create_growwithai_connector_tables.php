<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('gwa_nonces')) {
            Schema::create('gwa_nonces', function (Blueprint $table) {
                $table->string('site_id', 120);
                $table->string('nonce', 160);
                $table->unsignedBigInteger('expires_at')->index();
                $table->unsignedBigInteger('created_at');
                $table->primary(['site_id', 'nonce']);
            });
        }
        if (!Schema::hasTable('gwa_idempotency')) {
            Schema::create('gwa_idempotency', function (Blueprint $table) {
                $table->string('site_id', 120);
                $table->string('idempotency_key', 200);
                $table->unsignedSmallInteger('status_code');
                $table->longText('response_json');
                $table->string('created_at', 40);
                $table->primary(['site_id', 'idempotency_key']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('gwa_idempotency');
        Schema::dropIfExists('gwa_nonces');
    }
};
