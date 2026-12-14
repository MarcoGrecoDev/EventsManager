<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('evento', 'linked_event_id')) {
            return;
        }

        DB::statement("SET SESSION sql_mode = ''");

        DB::statement("ALTER TABLE `evento` ADD `linked_event_id` INT(11) UNSIGNED NULL DEFAULT NULL");

        DB::statement("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
    }

    public function down(): void
    {
        if (! Schema::hasColumn('evento', 'linked_event_id')) {
            return;
        }

        DB::statement("SET SESSION sql_mode = ''");

        DB::statement("ALTER TABLE `evento` DROP COLUMN `linked_event_id`");

        DB::statement("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
    }
};
