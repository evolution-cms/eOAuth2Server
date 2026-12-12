<?php

use EvolutionCMS\eOpenAuthServer\Credentials;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration {
    public function up(): void
    {
        Credentials::requireTransactionalStorage();
    }

    public function down(): void
    {
    }
};
