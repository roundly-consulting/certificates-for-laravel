<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * MySQL's TIMESTAMP ends at 2038-01-19, so a later expiry could not be stored. Existing
     * MySQL installs move the three dates to DATETIME; other engines store both alike, and a
     * fresh install creates DATETIME columns already.
     */
    public function up(): void
    {
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        Schema::table((string) config('certificates.table', 'certificates'), function (Blueprint $table): void {
            $table->dateTime('issued_at')->nullable()->change();
            $table->dateTime('expires_at')->nullable()->change();
            $table->dateTime('last_renewed_at')->nullable()->change();
        });
    }
};
