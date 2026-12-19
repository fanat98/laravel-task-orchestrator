<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_runs', function (Blueprint $table): void {
            $table->string('queue')->nullable();
            $table->string('queue_connection')->nullable();
            $table->index(['queue', 'queue_connection', 'status', 'timeout_at'], 'task_runs_queue_activity');
        });
    }

    public function down(): void
    {
        Schema::table('task_runs', function (Blueprint $table): void {
            $table->dropIndex('task_runs_queue_activity');
            $table->dropColumn(['queue', 'queue_connection']);
        });
    }
};
