<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RoundlyConsulting\Certificates\Acme\AcmeAccount;
use RoundlyConsulting\Certificates\Acme\AcmeClient;
use RoundlyConsulting\Certificates\Acme\Jws;
use RoundlyConsulting\Certificates\Exceptions\AcmeException;

beforeEach(fn () => Storage::fake('local'));

function hardenedAcmeClient(): AcmeClient
{
    return new AcmeClient(
        jws: new Jws,
        account: new AcmeAccount(disk: 'local', keyPath: 'acme/account.pem', keyType: 'EC'),
        directoryUrl: 'https://acme.test/directory',
    );
}

it('refuses a directory reply that is no directory, and fetches it again next time', function (): void {
    Http::fakeSequence('https://acme.test/directory')
        ->push('<html>captive portal</html>', 200)
        ->push(['newNonce' => 'https://acme.test/nonce'], 200);

    $client = hardenedAcmeClient();

    expect(fn () => $client->directory())->toThrow(AcmeException::class)
        ->and($client->directory())->toBe(['newNonce' => 'https://acme.test/nonce']);
});

it('spends a fetched nonce once', function (): void {
    $nonces = 0;
    Http::fake([
        'https://acme.test/directory' => Http::response([
            'newNonce' => 'https://acme.test/nonce',
            'newAccount' => 'https://acme.test/acct',
            'newOrder' => 'https://acme.test/order',
        ]),
        'https://acme.test/nonce' => function () use (&$nonces) {
            $nonces++;

            return Http::response('', 200, ['Replay-Nonce' => "nonce-{$nonces}"]);
        },
        // Replies without a Replay-Nonce: the next signed request needs a fresh one.
        'https://acme.test/acct' => Http::response(['status' => 'valid'], 201, ['Location' => 'https://acme.test/acct/1']),
        'https://acme.test/order' => Http::response([
            'status' => 'pending',
            'authorizations' => [],
            'finalize' => 'https://acme.test/finalize/1',
        ], 201, ['Location' => 'https://acme.test/order/1']),
    ]);

    $client = hardenedAcmeClient();
    $client->registerAccount();
    $client->newOrder(['example.com']);

    $sent = collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => $request->method() === 'POST')
        ->map(function (Request $request): string {
            /** @var array{protected: string} $jws */
            $jws = json_decode($request->body(), true);
            /** @var array{nonce: string} $protected */
            $protected = json_decode((string) base64_decode(strtr($jws['protected'], '-_', '+/')), true);

            return $protected['nonce'];
        })
        ->values()
        ->all();

    expect($sent)->toBe(['nonce-1', 'nonce-2']);
});
