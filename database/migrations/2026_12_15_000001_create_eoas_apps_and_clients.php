<?php

use EvolutionCMS\eOpenAuthServer\Credentials;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $mysql = in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true);
        if (!Schema::hasTable('eoas_apps')) {
            Schema::create('eoas_apps', static function (Blueprint $table) use ($mysql): void {
                if ($mysql) {
                    $table->engine = 'InnoDB';
                }
                $table->string('app_key', 64)->primary();
                $table->string('name', 191)->nullable();
                $table->text('callbacks')->nullable();
                $table->text('cimd_hosts')->nullable();
                $table->boolean('enabled');
                $table->unsignedBigInteger('created_at');
            });
        }
        if (!Schema::hasTable('eoas_clients')) {
            Schema::create('eoas_clients', static function (Blueprint $table) use ($mysql): void {
                if ($mysql) {
                    $table->engine = 'InnoDB';
                }
                $table->char('id_hash', 64)->primary();
                $table->string('client_id', 191);
                $table->string('app_key', 64)->index();
                $table->string('kind', 12);
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('name', 191);
                $table->text('redirect_uris');
                $table->text('auth_methods');
                $table->string('secret_hash', 255)->nullable();
                $table->unsignedBigInteger('created_at');
                $table->unsignedBigInteger('last_used_at')->nullable();
                $table->unsignedBigInteger('expires_at')->nullable()->index();
            });
        }

        Credentials::requireTransactionalStorage('eoas_apps', 'eoas_clients');
    }

    public function down(): void
    {
        Schema::dropIfExists('eoas_clients');
        Schema::dropIfExists('eoas_apps');
    }
};
