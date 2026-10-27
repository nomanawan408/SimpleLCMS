<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add Discrimination and Civil Litigation to the practice_area enum.
     * Existing rows keep their values; nothing is dropped or reordered.
     */
    private const ENUM_VALUES = [
        'conveyancing', 'family_law', 'litigation', 'employment', 'wills_probate',
        'corporate', 'immigration', 'criminal', 'personal_injury',
        'discrimination', 'civil_litigation', 'custom',
    ];

    public function up(): void
    {
        $driver = DB::getDriverName();
        $enum = implode("', '", self::ENUM_VALUES);

        if ($driver === 'mysql') {
            // MySQL treats ENUM as a real column type; re-declare the full list.
            // Appending new values at the end is safe for existing rows.
            DB::statement("ALTER TABLE matters MODIFY COLUMN practice_area ENUM('{$enum}') DEFAULT 'litigation'");
        } elseif ($driver === 'pgsql') {
            // PostgreSQL only needs this when the column uses a native enum
            // type (some setups store it as varchar — then nothing to alter).
            $typeExists = DB::select("SELECT 1 FROM pg_type WHERE typname = 'matters_practice_area_enum'");
            if (! empty($typeExists)) {
                foreach (['discrimination', 'civil_litigation'] as $value) {
                    DB::statement("ALTER TYPE matters_practice_area_enum ADD VALUE IF NOT EXISTS '{$value}'");
                }
            }
        } else {
            // SQLite: enums are stored as text/varchar, nothing to alter.
        }
    }

    public function down(): void
    {
        // Vocabulary additions are additive reference data; rollback drops nothing
        // so existing matters using the new values are not orphaned.
    }
};
