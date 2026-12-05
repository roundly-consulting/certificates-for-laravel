<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/**
 * The SQL a migration would run on MySQL, without a MySQL server (pretend mode).
 *
 * @return list<string>
 */
function certificatesMysqlSql(string $migration): array
{
    config()->set('database.connections.mysql_pretend', [
        'driver' => 'mysql',
        'host' => '127.0.0.1',
        'database' => 'pretend',
        'username' => 'pretend',
        'password' => '',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix' => '',
    ]);
    $previous = config('database.default');
    config()->set('database.default', 'mysql_pretend');

    try {
        $up = require __DIR__.'/../../database/migrations/'.$migration;

        return array_map(
            fn (array $query): string => (string) $query['query'],
            DB::connection('mysql_pretend')->pretend(fn () => $up->up()),
        );
    } finally {
        config()->set('database.default', $previous);
        DB::purge('mysql_pretend');
    }
}

it('stores certificate dates past 2038 on MySQL', function (): void {
    $create = implode("\n", certificatesMysqlSql('0001_01_01_000000_create_certificates_table.php'));

    foreach (['issued_at', 'expires_at', 'last_renewed_at'] as $column) {
        expect($create)->toContain("`{$column}` datetime null");
    }
});

it('widens the dates of an existing MySQL install', function (): void {
    $alter = implode("\n", certificatesMysqlSql('0001_01_01_000200_widen_certificate_dates.php'));

    foreach (['issued_at', 'expires_at', 'last_renewed_at'] as $column) {
        expect($alter)->toContain("modify `{$column}` datetime null");
    }
});
