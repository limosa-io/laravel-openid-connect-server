<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Laravel\Passport\Passport;

return new class extends Migration {
    public function up(): void
    {
        $token = Passport::token();
        $schema = $token->getConnection()->getSchemaBuilder();
        $table = $token->getTable();

        if (!$schema->hasTable($table)) {
            throw new RuntimeException("Run the Passport migrations for {$table} before adding OpenID claims.");
        }

        if (!$schema->hasColumn($table, 'claims')) {
            $schema->table($table, function (Blueprint $table) {
                $table->json('claims')->nullable();
            });
        }
    }

    public function down(): void
    {
        // A later rollback cannot tell who created this column. Preserve its data.
    }
};
