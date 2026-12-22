<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const COLUMNS = ['created_at', 'last_used_at'];

    private const INDEX = 'eoas_credentials_user_id_index';

    public function up(): void
    {
        foreach (self::COLUMNS as $column) {
            if (!Schema::hasColumn('eoas_credentials', $column)) {
                Schema::table('eoas_credentials', static function (Blueprint $table) use ($column): void {
                    $table->unsignedBigInteger($column)->nullable();
                });
            }
        }
        if (!Schema::hasIndex('eoas_credentials', self::INDEX)) {
            Schema::table('eoas_credentials', static function (Blueprint $table): void {
                $table->index('user_id', self::INDEX);
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('eoas_credentials')) {
            return;
        }
        if (Schema::hasIndex('eoas_credentials', self::INDEX)) {
            Schema::table('eoas_credentials', static function (Blueprint $table): void {
                $table->dropIndex(self::INDEX);
            });
        }
        foreach (self::COLUMNS as $column) {
            if (Schema::hasColumn('eoas_credentials', $column)) {
                Schema::table('eoas_credentials', static function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
