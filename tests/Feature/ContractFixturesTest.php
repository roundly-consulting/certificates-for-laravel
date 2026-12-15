<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RoundlyConsulting\Certificates\Acme\AcmeAccount;
use RoundlyConsulting\Certificates\Acme\Csr;
use RoundlyConsulting\Certificates\Acme\Jws;
use RoundlyConsulting\Certificates\Alerts\CertificateExpiryCheck;
use RoundlyConsulting\Certificates\DataTransferObjects\AcmeChallenge;
use RoundlyConsulting\Certificates\DataTransferObjects\StoredCertificate;
use RoundlyConsulting\Certificates\Enums\CertificateStatus;
use RoundlyConsulting\Certificates\Exceptions\CertificateException;
use RoundlyConsulting\Certificates\Models\Certificate;
use RoundlyConsulting\Certificates\Providers\AcmeProvider;
use RoundlyConsulting\Certificates\Providers\KubernetesProvider;
use RoundlyConsulting\Certificates\Rules\ValidDomain;
use RoundlyConsulting\Certificates\Support\CertificateMapper;
use RoundlyConsulting\Certificates\Support\CertificateName;
use RoundlyConsulting\Crypto\Jose\Jwk;
use RoundlyConsulting\Crypto\Signature\Key\EcKey;
use RoundlyConsulting\Crypto\Signature\Key\RsaKey;

/*
 * The contract fixtures the Rust twin (certificates-for-rust-laravel) copies byte-identical: the
 * registry's SQLite schema, certificate parsing and expiry verdicts, certificate names and
 * hostname verdicts, the ACME wire pieces (JWK, thumbprint, RS256 JWS, the per-directory kid
 * record), the Kubernetes request bodies and status mapping, the status machine, and the expiry
 * check's results. Run with CERTIFICATES_WRITE_CONTRACT=1 to rewrite them; the generated
 * self-signed PEMs are only minted when the fixture has none yet.
 */

function certificatesContractPath(string $name): string
{
    return __DIR__.'/../Fixtures/contract/'.$name;
}

function certificatesContractWriting(): bool
{
    return getenv('CERTIFICATES_WRITE_CONTRACT') === '1';
}

function certificatesContract(string $name, string $actual): void
{
    $path = certificatesContractPath($name);

    if (certificatesContractWriting()) {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function certificatesContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

/**
 * The fixture as committed (or null before it exists), so inputs minted once are reused.
 *
 * @return array<string, mixed>|null
 */
function certificatesContractExisting(string $name): ?array
{
    $path = certificatesContractPath($name);

    if (! is_file($path)) {
        return null;
    }

    /** @var array<string, mixed> $decoded */
    $decoded = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

    return $decoded;
}

function certificatesFixturePem(string $name): string
{
    return (string) file_get_contents(__DIR__.'/../Fixtures/certs/'.$name.'.pem');
}

function certificatesAccountKeyPem(string $type): string
{
    return (string) file_get_contents(__DIR__.'/../Fixtures/keys/acme-account-'.$type.'.pem');
}

function certificatesKubernetes(): KubernetesProvider
{
    return new KubernetesProvider(
        baseUrl: 'https://k8s.test',
        token: 'test-token',
        namespace: 'apps',
        ingressName: 'app-ingress',
        serviceName: 'app-service',
        servicePort: 8080,
        issuer: 'letsencrypt',
        issuerKind: 'ClusterIssuer',
        ingressClass: 'nginx',
        verify: false,
    );
}

it('matches the schema contract fixture', function (): void {
    // The fixture is the SQLite schema the Rust twin compares against; other engines report it differently.
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The schema fixture is the SQLite dump.');
    }

    $tables = [];

    foreach (['certificates'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    certificatesContract('schema.sqlite.json', certificatesContractJson($tables));
});

it('matches the parsing contract fixture', function (): void {
    $existing = certificatesContractExisting('parsing.json');
    $minted = [];

    foreach ($existing['certificates'] ?? [] as $case) {
        $minted[$case['name']] = $case['pem'];
    }

    $csr = new Csr;
    $long = str_repeat('a', 60).'.'.str_repeat('b', 10).'.example.com';

    $inputs = [
        'frozen-leaf' => certificatesFixturePem('leaf'),
        'org-only' => certificatesFixturePem('org-only'),
        'openssl-self-signed' => $minted['openssl-self-signed'] ?? $csr->selfSigned(['self.example', '*.self.example', 'self.example'], 90)[0],
        'openssl-cn-less' => $minted['openssl-cn-less'] ?? $csr->selfSigned([$long], 30)[0],
        'bundle-leaf-first' => certificatesFixturePem('leaf').certificatesFixturePem('org-only'),
    ];

    $mapper = new CertificateMapper;
    $certificates = [];

    foreach ($inputs as $name => $pem) {
        $parsed = $mapper->parse($pem);
        $verdicts = [];

        foreach ([-1, 0, 1] as $offset) {
            $at = $parsed->notAfter->addSeconds($offset);
            Carbon::setTestNow($at);
            $verdicts[$at->toIso8601ZuluString()] = $mapper->parse($pem)->isExpired();
        }

        Carbon::setTestNow();

        $certificates[] = [
            'name' => $name,
            'pem' => $pem,
            'not_before' => $parsed->notBefore->toIso8601ZuluString(),
            'not_after' => $parsed->notAfter->toIso8601ZuluString(),
            'common_name' => $parsed->commonName,
            'subject_alt_names' => $parsed->subjectAltNames,
            'issuer' => $parsed->issuer,
            'serial' => $parsed->serial,
            'fingerprint' => $parsed->fingerprint,
            'self_signed' => $parsed->selfSigned,
            'expired_at' => $verdicts,
        ];
    }

    $unparseable = [];

    foreach (['', 'not a certificate', "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n"] as $input) {
        try {
            $mapper->parse($input);
            $unparseable[] = ['input' => $input, 'error' => null];
        } catch (CertificateException $e) {
            $unparseable[] = ['input' => $input, 'error' => $e->getMessage()];
        }
    }

    // The ACME provider stores the first block as the leaf and the rest as the chain.
    $provider = (new ReflectionClass(AcmeProvider::class))->newInstanceWithoutConstructor();
    $split = static fn (string $pem): array => [
        'leaf' => (fn (string $pem): string => $this->leaf($pem))->call($provider, $pem),
        'chain' => (fn (string $pem): ?string => $this->chain($pem))->call($provider, $pem),
    ];

    $bundles = [];

    foreach ([
        'single' => certificatesFixturePem('leaf'),
        'leaf-and-chain' => certificatesFixturePem('leaf').certificatesFixturePem('org-only'),
        'separated' => trim(certificatesFixturePem('leaf'))."\n\n".trim(certificatesFixturePem('org-only'))."\n".trim(certificatesFixturePem('org-only'))."\n",
        'no-block' => "no certificate here\n",
    ] as $name => $pem) {
        $parts = $split($pem);
        $stored = new StoredCertificate($parts['leaf'], 'key', $parts['chain']);

        $bundles[] = [
            'name' => $name,
            'pem' => $pem,
            'leaf' => $parts['leaf'],
            'chain' => $parts['chain'],
            'full_chain' => $stored->fullChainPem(),
        ];
    }

    $fullChains = [];

    foreach ([['A', null], ['A', ''], ['A', "  \n"], ["A\n\n", "\n\nB\n"], ['A', 'B']] as [$certificate, $chain]) {
        $fullChains[] = [
            'certificate' => $certificate,
            'chain' => $chain,
            'full_chain' => (new StoredCertificate($certificate, 'key', $chain))->fullChainPem(),
        ];
    }

    certificatesContract('parsing.json', certificatesContractJson([
        'certificates' => $certificates,
        'unparseable' => $unparseable,
        'bundles' => $bundles,
        'full_chains' => $fullChains,
    ]));
});

it('matches the names contract fixture', function (): void {
    $domains = [
        'example.com',
        'App.Example.COM',
        '  padded.example.com  ',
        '*.example.com',
        'a.b.example.com',
        'a-b.example.com',
        'xn--bcher-kva.example',
        'under_score.example.com',
        '...dots...',
        str_repeat('label', 12).'.'.str_repeat('x', 63).'.'.str_repeat('y', 63).'.'.str_repeat('z', 63).'.com',
        str_repeat('w', 63).'.'.str_repeat('v', 63).'.'.str_repeat('u', 63).'.'.str_repeat('t', 57).'.io',
    ];

    $names = [];

    foreach ([null, '', 'tls-', 'Custom_Prefix.'] as $prefix) {
        config()->set('certificates.name_prefix', $prefix);
        $folded = [];

        foreach ($domains as $domain) {
            $folded[] = ['domain' => $domain, 'name' => CertificateName::for($domain)];
        }

        $names[] = ['prefix' => $prefix, 'names' => $folded];
    }

    config()->set('certificates.name_prefix', 'generated-tls-');

    $rule = new ValidDomain;
    $strict = new ValidDomain(allowWildcard: false);
    $verdicts = [];

    foreach ([
        'example.com', 'sub.example.com', '*.example.com', '*.com', 'localhost', 'example', 'example.123',
        'example.c0m', '-bad.example.com', 'bad-.example.com', 'ex ample.com', 'https://example.com',
        'example.com/', 'example.com.', 'exa:mple.com', '', '*.*.example.com', 'a..b.com',
        str_repeat('a', 63).'.com', str_repeat('a', 64).'.com', 'UPPER.Example.COM', 'xn--bcher-kva.example',
        'under_score.com', '1.2.3.4', 'čaj.sk', '*.'.str_repeat('a', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 61),
    ] as $domain) {
        $verdicts[] = ['domain' => $domain, 'valid' => $rule->passes($domain), 'valid_without_wildcard' => $strict->passes($domain)];
    }

    $challenges = [];

    foreach ([['example.com', 'tok-1_x'], ['*.example.com', 'AbC'], ['*.*.weird.example', 'z']] as [$domain, $token]) {
        $challenge = new AcmeChallenge(
            type: 'dns-01',
            domain: $domain,
            token: $token,
            keyAuthorization: $token.'.thumbprint',
            authorizationUrl: 'https://acme.test/authz/1',
            challengeUrl: 'https://acme.test/chall/1',
        );

        $challenges[] = [
            'domain' => $domain,
            'token' => $token,
            'key_authorization' => $challenge->keyAuthorization,
            'http_path' => $challenge->httpPath(),
            'dns_record_name' => $challenge->dnsRecordName(),
            'dns_record_value' => $challenge->dnsRecordValue(),
        ];
    }

    certificatesContract('names.json', certificatesContractJson([
        'names' => $names,
        'domains' => $verdicts,
        'challenges' => $challenges,
    ]));
});

it('matches the acme contract fixture', function (): void {
    $keys = [];

    foreach (['rsa', 'ec'] as $type) {
        $pem = certificatesAccountKeyPem($type);
        $key = $type === 'rsa' ? RsaKey::private($pem) : EcKey::private($pem);
        $jwk = Jwk::fromPublicKey($key);

        $keys[] = [
            'type' => $type,
            'pem' => $pem,
            'algorithm' => (new Jws)->algorithm($key),
            'jwk' => json_decode((string) json_encode($jwk), true),
            'thumbprint' => $jwk->thumbprint(),
        ];
    }

    $rsa = RsaKey::private(certificatesAccountKeyPem('rsa'));
    $jws = new Jws;
    $signed = [];

    foreach ([
        'post-as-get' => '',
        'challenge-response' => [],
        'new-account' => ['termsOfServiceAgreed' => true, 'contact' => ['mailto:ops@example.com']],
        'new-order' => ['identifiers' => [['type' => 'dns', 'value' => 'example.com'], ['type' => 'dns', 'value' => '*.example.com']]],
        'finalize' => ['csr' => 'MIIBAA-_x'],
        'unicode' => ['contact' => ['mailto:ján@example.com/x']],
    ] as $name => $payload) {
        $flattened = $jws->signWithKid(['nonce' => 'fixed-nonce', 'url' => 'https://acme.test/order/1'], $payload, $rsa, 'https://acme.test/acct/1');
        $signed[] = ['name' => $name, 'payload' => $payload, 'jws' => $flattened->jsonSerialize()];
    }

    $withJwk = $jws->signWithJwk(
        ['nonce' => 'fixed-nonce', 'url' => 'https://acme.test/new-acct'],
        ['termsOfServiceAgreed' => true],
        $rsa,
        Jwk::fromPublicKey($rsa),
    );

    // The kid is recorded per directory, next to the key, and bound to its thumbprint.
    $account = new AcmeAccount(disk: 'local', keyPath: 'acme/account.pem');
    Storage::fake('local');
    Storage::disk('local')->put('acme/account.pem', certificatesAccountKeyPem('ec'));
    $kids = [];

    foreach (['https://acme-v02.api.letsencrypt.org/directory', 'https://acme-staging-v02.api.letsencrypt.org/directory'] as $index => $directory) {
        $account->setKid($directory, 'https://acme.test/acct/'.($index + 1));
        $path = 'acme/account.pem.'.hash('sha256', $directory).'.kid';

        $kids[] = [
            'directory' => $directory,
            'path' => $path,
            'record' => Storage::disk('local')->get($path),
        ];
    }

    certificatesContract('acme.json', certificatesContractJson([
        'keys' => $keys,
        'signed_with_kid' => $signed,
        'signed_with_jwk' => $withJwk->jsonSerialize(),
        'kids' => $kids,
    ]));
});

it('matches the kubernetes contract fixture', function (): void {
    Carbon::setTestNow(CarbonImmutable::parse('2026-10-02 08:00:00', 'UTC'));

    try {
        // One fake for the whole scenario: each case swaps what it answers and what it records.
        $respond = static fn (Request $request) => Http::response([], 500);
        $sent = [];
        Http::fake(function (Request $request) use (&$respond, &$sent) {
            if ($request->method() !== 'GET') {
                $sent[] = [
                    'method' => $request->method(),
                    'url' => $request->url(),
                    'content_type' => $request->header('Content-Type')[0] ?? null,
                    'body' => json_decode($request->body(), true),
                ];
            }

            return $respond($request);
        });

        $statuses = [];

        foreach ([
            'ready' => [200, ['spec' => ['issuerRef' => ['name' => 'letsencrypt-prod']], 'status' => ['notAfter' => '2030-01-01T00:00:00Z', 'conditions' => [['type' => 'Ready', 'status' => 'True']]]]],
            'ready-lapsed' => [200, ['status' => ['notAfter' => '2026-10-01T00:00:00Z', 'conditions' => [['type' => 'Ready', 'status' => 'True']]]]],
            'issuing' => [200, ['status' => ['conditions' => [['type' => 'Ready', 'status' => 'False'], ['type' => 'Issuing', 'status' => 'True']]]]],
            'issuing-failed' => [200, ['status' => ['conditions' => [['type' => 'Ready', 'status' => 'False'], ['type' => 'Issuing', 'status' => 'False', 'reason' => 'Failed']]]]],
            'last-failure' => [200, ['status' => ['lastFailureTime' => '2026-09-28T10:00:00Z', 'conditions' => [['type' => 'Ready', 'status' => 'False']]]]],
            'not-ready-lapsed' => [200, ['status' => ['notAfter' => '2026-09-01T00:00:00+02:00', 'conditions' => [['type' => 'Ready', 'status' => 'False']]]]],
            'not-ready' => [200, ['status' => ['notAfter' => '2030-01-01T00:00:00Z', 'conditions' => [['type' => 'Ready', 'status' => 'False']]]]],
            'no-status' => [200, ['spec' => ['issuerRef' => ['name' => 123]]]],
            'empty-status' => [200, ['status' => []]],
            'conditions-not-a-list' => [200, ['status' => ['conditions' => 'Ready']]],
            'missing' => [404, ['kind' => 'Status', 'code' => 404]],
        ] as $name => [$code, $body]) {
            $respond = static fn (Request $request) => Http::response($body, $code);
            $report = certificatesKubernetes()->status('generated-tls-a-com', 'a.com');
            $statuses[] = [
                'name' => $name,
                'http_status' => $code,
                'body' => $body,
                'status' => $report->status->value,
                'expires_at' => $report->expiresAt?->toIso8601ZuluString(),
                'issuer' => $report->issuer,
            ];
        }

        // Only what the managed Ingress secures is listed: `other-tls` is another app's.
        $respond = static fn (Request $request) => str_contains($request->url(), '/ingresses/')
            ? Http::response(['metadata' => ['name' => 'app-ingress'], 'spec' => ['tls' => array_map(
                static fn (string $name): array => ['secretName' => $name],
                ['one', 'two', 'three', 'four'],
            )]], 200)
            : Http::response(['items' => [
                ['metadata' => ['name' => 'one'], 'spec' => ['dnsNames' => ['a.com', 'b.com'], 'commonName' => 'cn.com']],
                ['metadata' => ['name' => 'two'], 'spec' => ['commonName' => 'cn.com']],
                ['metadata' => ['name' => 'three'], 'spec' => []],
                ['spec' => ['dnsNames' => ['x.com']]],
                ['metadata' => ['name' => 'four'], 'spec' => ['dnsNames' => []]],
                ['metadata' => ['name' => 'other-tls'], 'spec' => ['dnsNames' => ['api.other.com']]],
            ]], 200);
        $listed = certificatesKubernetes()->get()->map(static fn ($remote): array => ['name' => $remote->name, 'domain' => $remote->domain])->all();

        $ingress = 'https://k8s.test/apis/networking.k8s.io/v1/namespaces/apps/ingresses';
        $existing = [
            'apiVersion' => 'networking.k8s.io/v1',
            'kind' => 'Ingress',
            'metadata' => ['name' => 'app-ingress', 'namespace' => 'apps', 'resourceVersion' => '41'],
            'spec' => [
                'tls' => [['hosts' => ['old.com'], 'secretName' => 'generated-tls-old-com'], ['hosts' => ['a.com'], 'secretName' => 'generated-tls-a-com']],
                'rules' => [['host' => 'a.com', 'http' => ['paths' => [['path' => '/custom']]]]],
            ],
        ];

        $writes = [];

        foreach ([
            'create' => [null, ['a.com', 'www.a.com', 'a.com']],
            'add-hosts' => [$existing, ['a.com', 'b.a.com']],
            'unchanged' => [$existing, ['a.com']],
            'new-entry' => [$existing, ['c.com']],
        ] as $name => [$current, $domains]) {
            $sent = [];
            $respond = static fn (Request $request) => match (true) {
                $request->method() !== 'GET' => Http::response(['ok' => true], 200),
                $current === null => Http::response(['kind' => 'Status', 'code' => 404], 404),
                default => Http::response($current, 200),
            };

            $secret = $name === 'new-entry' ? 'generated-tls-c-com' : 'generated-tls-a-com';
            certificatesKubernetes()->generateMany($secret, $domains);

            $writes[] = ['name' => $name, 'secret' => $secret, 'domains' => $domains, 'current' => $current, 'requests' => $sent];
        }

        certificatesContract('kubernetes.json', certificatesContractJson([
            'now' => '2026-10-02T08:00:00Z',
            'statuses' => $statuses,
            'listed' => $listed,
            'writes' => $writes,
        ]));
    } finally {
        Carbon::setTestNow();
    }
});

it('matches the statuses contract fixture', function (): void {
    $statuses = [];

    foreach (CertificateStatus::cases() as $status) {
        App::setLocale('sk');
        $sk = $status->label();
        App::setLocale('en');

        $statuses[] = [
            'value' => $status->value,
            'label' => $status->label(),
            'label_sk' => $sk,
            'color' => $status->color(),
            'active' => $status->isActive(),
            'terminal' => $status->isTerminal(),
            'transitions' => array_map(static fn (CertificateStatus $to): string => $to->value, $status->allowedTransitions()),
        ];
    }

    certificatesContract('statuses.json', certificatesContractJson(['statuses' => $statuses]));
});

it('matches the alerts contract fixture', function (): void {
    Carbon::setTestNow(CarbonImmutable::parse('2026-10-02 08:00:00', 'UTC'));

    try {
        $rows = [
            'healthy' => [CertificateStatus::Issued, 90],
            'boundary-warning' => [CertificateStatus::Renewed, 30],
            'warning' => [CertificateStatus::Issued, 10],
            'one-day' => [CertificateStatus::Issued, 1],
            'today' => [CertificateStatus::Issued, 0],
            'lapsed' => [CertificateStatus::Issued, -2],
            // Distinct expiries: the registry orders by expires_at alone, and engines break ties differently.
            'expired' => [CertificateStatus::Expired, 40],
            'failed' => [CertificateStatus::Failed, 41],
            'revoked' => [CertificateStatus::Revoked, 42],
            'no-expiry' => [CertificateStatus::Issued, null],
            'pending' => [CertificateStatus::Pending, 5],
            'renewing-lapsed' => [CertificateStatus::Renewing, -1],
        ];

        $ids = [];
        $models = [];

        foreach ($rows as $name => [$status, $days]) {
            $model = Certificate::factory()->create([
                'name' => 'generated-tls-'.$name.'-example-com',
                'domain' => $name.'.example.com',
                'driver' => 'array',
                'status' => $status,
                'expires_at' => $days === null ? null : CarbonImmutable::now()->addDays($days)->addHours(3),
            ]);
            $ids[$model->id] = $name;
            $models[$name] = $model;
        }

        $normalize = static function (array $meta) use (&$normalize, $ids): array {
            if (isset($meta['certificate_id'])) {
                $meta['certificate_id'] = $ids[$meta['certificate_id']] ?? $meta['certificate_id'];
            }

            if (isset($meta['affected'])) {
                $meta['affected'] = array_map($normalize, $meta['affected']);
            }

            return $meta;
        };

        $results = [];

        foreach (['en', 'sk'] as $locale) {
            App::setLocale($locale);

            foreach ($models as $name => $model) {
                $result = (new CertificateExpiryCheck(certificateId: $model->id))->check();
                $results[] = ['locale' => $locale, 'certificate' => $name, 'status' => $result->status->value, 'message' => $result->message, 'meta' => $normalize($result->meta)];
            }

            $missing = (new CertificateExpiryCheck(certificateId: 999999))->check();
            $results[] = ['locale' => $locale, 'certificate' => 'missing', 'status' => $missing->status->value, 'message' => $missing->message, 'meta' => $missing->meta];

            $narrow = (new CertificateExpiryCheck(certificateId: $models['warning']->id, warningDays: 5, criticalDays: 2))->check();
            $results[] = ['locale' => $locale, 'certificate' => 'warning-narrowed', 'status' => $narrow->status->value, 'message' => $narrow->message, 'meta' => $normalize($narrow->meta)];
        }

        $registry = [];

        foreach (['en', 'sk'] as $locale) {
            App::setLocale($locale);
            $result = (new CertificateExpiryCheck)->check();
            $registry[] = ['locale' => $locale, 'status' => $result->status->value, 'message' => $result->message, 'meta' => $normalize($result->meta)];
        }

        foreach (['failed', 'expired', 'lapsed', 'today', 'one-day', 'renewing-lapsed'] as $name) {
            $models[$name]->delete();
        }

        App::setLocale('en');
        $warningOnly = (new CertificateExpiryCheck)->check();
        $registry[] = ['locale' => 'en', 'case' => 'warning-only', 'status' => $warningOnly->status->value, 'message' => $warningOnly->message, 'meta' => $normalize($warningOnly->meta)];

        Certificate::query()->forceDelete();
        $empty = (new CertificateExpiryCheck)->check();
        $registry[] = ['locale' => 'en', 'case' => 'empty', 'status' => $empty->status->value, 'message' => $empty->message, 'meta' => $empty->meta];

        certificatesContract('alerts.json', certificatesContractJson([
            'now' => '2026-10-02T08:00:00Z',
            'certificates' => array_map(
                static fn (array $row): array => ['status' => $row[0]->value, 'expires_in_days' => $row[1], 'plus_hours' => 3],
                $rows,
            ),
            'results' => $results,
            'registry' => $registry,
        ]));
    } finally {
        Carbon::setTestNow();
        App::setLocale('en');
    }
});
