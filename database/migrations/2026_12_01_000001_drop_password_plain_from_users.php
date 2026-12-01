<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Passwords were kept in clear beside their hash so an admin could read
     * one back. Hashing exists so that a leaked database is not a leaked
     * password list, and this column cancelled that for every user at once.
     * The admin screen now shows a password once, when it is set, and never
     * stores it.
     *
     * There is no `down()` that restores the values: they are gone on purpose.
     */
    public function up(): void
    {
        if (Schema::hasColumn('users', 'password_plain')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('password_plain');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'password_plain')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('password_plain', 255)->nullable()->after('password');
            });
        }
    }
};
