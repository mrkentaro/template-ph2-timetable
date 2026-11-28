<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('timetable_entries', function (Blueprint $table) {
            $table->string('grade', 1)->nullable();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE timetable_entries
            ADD CONSTRAINT timetable_entries_grade_check
            CHECK (grade IS NULL OR grade IN ('A', 'B', 'C', 'D', 'F'))
        SQL);
    }

    public function down(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE timetable_entries
            DROP CONSTRAINT IF EXISTS timetable_entries_grade_check
        SQL);

        Schema::table('timetable_entries', function (Blueprint $table) {
            $table->dropColumn('grade');
        });
    }
};
