<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        Schema::table('mail_provider_settings', function (Blueprint $table): void {
            $table->integer('port')->nullable()->change();
        });

        Schema::table('ldap_settings', function (Blueprint $table): void {
            $table->integer('port')->default(389)->change();
        });
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        Schema::table('mail_provider_settings', function (Blueprint $table): void {
            $table->smallInteger('port')->nullable()->change();
        });

        Schema::table('ldap_settings', function (Blueprint $table): void {
            $table->smallInteger('port')->default(389)->change();
        });
    }
};
