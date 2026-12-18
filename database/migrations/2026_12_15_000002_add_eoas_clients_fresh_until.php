<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('eoas_clients', 'fresh_until')) {
            Schema::table('eoas_clients', static function (Blueprint $table): void {
                $table->unsignedBigInteger('fresh_until')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('eoas_clients', 'fresh_until')) {
            Schema::table('eoas_clients', static function (Blueprint $table): void {
                $table->dropColumn('fresh_until');
            });
        }
    }
};
