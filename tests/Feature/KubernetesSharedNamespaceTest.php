<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RoundlyConsulting\Certificates\Facades\Certificates;
use RoundlyConsulting\Certificates\Models\Certificate;

/**
 * Regression (Rust twin chat review F5): the namespace also holds another app's cert-manager
 * Certificate. Sync imported it, and once it was due a renewal added its secret and hosts to this
 * package's Ingress, routing that app's hosts to this app's service.
 */
beforeEach(function (): void {
    config()->set('certificates.default', 'kubernetes');
});

/**
 * A cluster with this package's Ingress (one certificate) and another app's Certificate due soon.
 *
 * @param  list<string>  $writes
 */
function sharedNamespace(array &$writes): void
{
    $soon = CarbonImmutable::now()->addDays(5)->toIso8601ZuluString();

    Http::fake(function (Request $request) use (&$writes, $soon) {
        if ($request->method() !== 'GET') {
            $writes[] = $request->body();

            return Http::response([]);
        }

        if (str_ends_with($request->url(), '/ingresses/app-ingress')) {
            return Http::response([
                'metadata' => ['name' => 'app-ingress', 'resourceVersion' => '1'],
                'spec' => [
                    'tls' => [['hosts' => ['a.example.com'], 'secretName' => 'generated-tls-a-example-com']],
                    'rules' => [['host' => 'a.example.com']],
                ],
            ]);
        }

        if (str_ends_with($request->url(), '/certificates')) {
            return Http::response(['items' => [
                ['metadata' => ['name' => 'generated-tls-a-example-com'], 'spec' => ['dnsNames' => ['a.example.com']]],
                ['metadata' => ['name' => 'other-tls'], 'spec' => ['dnsNames' => ['api.other.com']]],
            ]]);
        }

        return Http::response([
            'status' => ['notAfter' => $soon, 'conditions' => [['type' => 'Ready', 'status' => 'True']]],
        ]);
    });
}

it('manages only the certificates its ingress secures', function (): void {
    $writes = [];
    sharedNamespace($writes);

    expect(Certificates::get()->pluck('name')->all())->toBe(['generated-tls-a-example-com'])
        ->and(Certificates::sync())->toBe(1)
        ->and(Certificate::query()->where('name', 'other-tls')->exists())->toBeFalse();

    Certificates::renewDue();

    foreach ($writes as $body) {
        expect($body)->not->toContain('api.other.com')->not->toContain('other-tls');
    }
});

it('lists nothing before its ingress exists', function (): void {
    Http::fake(['*' => Http::response(['code' => 404], 404)]);

    expect(Certificates::get())->toHaveCount(0);
});
