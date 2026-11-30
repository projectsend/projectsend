<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Whether a client promoted to staff may go on signing in with the
        // directory password. Off by default: on every existing
        // installation staff still never reach the directory, and the
        // directory still never creates a staff account -- this only ever
        // applies to an account somebody with create_users promoted.
        Schema::table('ldap_settings', function (Blueprint $table) {
            $table->boolean('staff_sign_in')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('ldap_settings', function (Blueprint $table) {
            $table->dropColumn('staff_sign_in');
        });
    }
};
