<?php

declare(strict_types=1);
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Response;
use Laravel\Mcp\Schema\Implementation;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Support\UriTemplate;
use Laravel\Mcp\Transport\JsonRpcRequest;
use X402\Facilitator\DiscoveryPage;
use X402\Facilitator\DiscoveryQuery;
use X402\Facilitator\FacilitatorClient;
use X402\Facilitator\SettleResult;
use X402\Facilitator\SupportedKinds;
use X402\Facilitator\VerifyResult;
use X402\Laravel\Mcp\Attributes\X402Price;
use X402\Laravel\Mcp\Server\Cache\PaidToolResponseCache;
use X402\Laravel\Mcp\Server\ChallengeFactory;
use X402\Laravel\Mcp\Server\Methods\X402ReadResource;
use X402\Protocol\PaymentRequired;
use X402\Protocol\PaymentSignature;
use X402\Replay\InMemoryNonceStore;

#[X402Price(amount: '0.01', asset: 'USDC', network: 'base')]
final class PaidEchoResource2 extends Resource
{
    protected string $uri = 'mcp://test/paid-2';

    public function description(): string
    {
        return 'Second priced resource — used for cross-URI replay-rejection tests.';
    }

    public function handle(): Response
    {
        return Response::text('paid resource body 2');
    }
}

#[X402Price(amount: '0.05', asset: 'USDC', network: 'base')]
final class PaidTemplatedResource extends Resource implements HasUriTemplate
{
    public function description(): string
    {
        return 'Paid templated resource — pins HasUriTemplate variable binding under x402 gating.';
    }

    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('mcp://test/paid-{id}');
    }

    public function handle(McpRequest $request): Response
    {
        // The variable bound from `parent::invokeResource` must be readable
        // here — proves we did NOT bypass invokeResource into a bare
        // Container::call.
        $idRaw = $request->get('id');
        $id = is_scalar($idRaw) ? (string) $idRaw : '';

        return Response::text("paid templated body for id={$id}");
    }
}

function makeReadResource(?FacilitatorClient $facilitator = null): X402ReadResource
{
    return new X402ReadResource(
        $facilitator ?? new StubFacilitator(),
        new InMemoryNonceStore(),
        responseCache: resolve(PaidToolResponseCache::class),
        challenges: resolve(ChallengeFactory::class),
    );
}

/**
 * @param  array<string, mixed>  $extraParams
 */
function makeReadResourceRequest(string $uri, array $extraParams = []): JsonRpcRequest
{
    return new JsonRpcRequest(
        id: 1,
        method: 'resources/read',
        params: array_merge(['uri' => $uri], $extraParams),
    );
}

/**
 * @param list<resource> $resources
 */
function makeResourceContext(array $resources): ServerContext
{
    return new ServerContext(
        supportedProtocolVersions: ['2025-11-25'],
        serverCapabilities: [],
        implementation: new Implementation('test', '0.0.1'),
        instructions: '',
        maxPaginationLength: 50,
        defaultPaginationLength: 15,
        tools: [],
        resources: $resources,
        prompts: [],
    );
}

// Errable marker is pinned by the Arch test in `tests/Arch/StructureTest.php`
// — runtime assertion would be a tautology since phpstan can see the
// `implements Errable` declaration.

it('returns a 402 challenge with isError + structuredContent when no payment meta is present', function (): void {
    $rpcRequest = makeReadResourceRequest('mcp://test/paid-echo');

    $response = makeReadResource()->handle($rpcRequest, makeResourceContext([new PaidEchoResource()]));

    /** @var array<string, mixed> $result */
    $result = $response->toArray()['result'];
    expect($result['isError'] ?? null)->toBeTrue();

    /** @var array<string, mixed> $structured */
    $structured = $result['structuredContent'];
    expect($structured['x402Version'] ?? null)->toBe(2)
        ->and($structured['error'] ?? null)->toBe('Payment required.')
        ->and($structured['accepts'] ?? null)->toHaveCount(1);

    /** @var array<int, array<string, mixed>> $accepts */
    $accepts = $structured['accepts'];
    expect($accepts[0]['network'] ?? null)->toBe('eip155:8453');

    // Resources put the URI verbatim under top-level `resource.url`.
    /** @var array<string, mixed> $resourceInfo */
    $resourceInfo = $structured['resource'];
    expect($resourceInfo['url'] ?? null)->toBe('mcp://test/paid-echo');
});

it('passes free resources through to the parent ReadResource without consulting the facilitator', function (): void {
    $facilitator = new class implements FacilitatorClient {
        public function verify(PaymentSignature $signature, PaymentRequired $challenge): VerifyResult
        {
            throw new RuntimeException('facilitator must not be called for free resources');
        }

        public function settle(PaymentSignature $signature, PaymentRequired $challenge): SettleResult
        {
            throw new RuntimeException('facilitator must not be called for free resources');
        }

        public function supported(): SupportedKinds
        {
            return new SupportedKinds(kinds: []);
        }

        public function discoverResources(DiscoveryQuery $query = new DiscoveryQuery()): DiscoveryPage
        {
            return new DiscoveryPage(items: [], limit: $query->limit, offset: $query->offset, total: 0);
        }
    };

    $response = makeReadResource($facilitator)->handle(
        makeReadResourceRequest('mcp://test/free-echo'),
        makeResourceContext([new FreeEchoResource()]),
    );

    /** @var array<string, mixed> $result */
    $result = $response->toArray()['result'];
    expect($result['isError'] ?? false)->toBeFalse();
});

it('settles and injects x402/payment-response into result._meta on a valid signature', function (): void {
    $rpcRequest = makeReadResourceRequest('mcp://test/paid-echo', [
        '_meta' => ['x402/payment' => buildPaymentMeta('0x000000000000000000000000000000000000beef')],
    ]);

    $response = makeReadResource()->handle($rpcRequest, makeResourceContext([new PaidEchoResource()]));

    /** @var array<string, mixed> $result */
    $result = $response->toArray()['result'];
    expect($result['isError'] ?? false)->toBeFalse();

    /** @var array<string, mixed> $meta */
    $meta = $result['_meta'];
    expect($meta['x402/payment-response'] ?? null)->toBe(expectedReceipt());
});

it('replays the cached response when the same payment is retried with the same URI (legitimate-retry path)', function (): void {
    $payment = buildPaymentMeta('0x000000000000000000000000000000000000beef');
    $handler = makeReadResource();

    $first = $handler->handle(
        makeReadResourceRequest('mcp://test/paid-echo', ['_meta' => ['x402/payment' => $payment]]),
        makeResourceContext([new PaidEchoResource()]),
    );
    $second = $handler->handle(
        makeReadResourceRequest('mcp://test/paid-echo', ['_meta' => ['x402/payment' => $payment]]),
        makeResourceContext([new PaidEchoResource()]),
    );

    /** @var array<string, mixed> $firstArr */
    $firstArr = $first->toArray()['result'];
    /** @var array<string, mixed> $secondArr */
    $secondArr = $second->toArray()['result'];

    expect($firstArr['isError'] ?? false)->toBeFalse()
        ->and($secondArr['isError'] ?? false)->toBeFalse()
        ->and($secondArr)->toBe($firstArr);
});

it('rejects replay against a different concrete URI (security: same payment cannot satisfy a different resource)', function (): void {
    $payment = buildPaymentMeta('0x000000000000000000000000000000000000beef');
    $handler = makeReadResource();

    $first = $handler->handle(
        makeReadResourceRequest('mcp://test/paid-echo', ['_meta' => ['x402/payment' => $payment]]),
        makeResourceContext([new PaidEchoResource()]),
    );

    // Concrete URI matches a different priced resource — different
    // CacheScope segments → cache MISS → guardReplay rejects with
    // `replay_attempt`. Pins the cross-URI isolation invariant.
    $second = $handler->handle(
        makeReadResourceRequest('mcp://test/paid-2', ['_meta' => ['x402/payment' => $payment]]),
        makeResourceContext([new PaidEchoResource(), new PaidEchoResource2()]),
    );

    /** @var array<string, mixed> $firstArr */
    $firstArr = $first->toArray()['result'];
    /** @var array<string, mixed> $secondArr */
    $secondArr = $second->toArray()['result'];

    expect($firstArr['isError'] ?? false)->toBeFalse()
        ->and($secondArr['isError'] ?? null)->toBeTrue();

    /** @var array<string, mixed> $structured */
    $structured = $secondArr['structuredContent'];
    expect($structured['error'] ?? '')->toContain('replay_attempt');
});

it('returns payment-required when the facilitator verify rejects', function (): void {
    $rpcRequest = makeReadResourceRequest('mcp://test/paid-echo', [
        '_meta' => ['x402/payment' => buildPaymentMeta('0x000000000000000000000000000000000000beef')],
    ]);

    $response = makeReadResource(new StubFacilitator(verifyOk: false))
        ->handle($rpcRequest, makeResourceContext([new PaidEchoResource()]));

    /** @var array<string, mixed> $result */
    $result = $response->toArray()['result'];
    expect($result['isError'] ?? null)->toBeTrue();

    /** @var array<string, mixed> $structured */
    $structured = $result['structuredContent'];
    expect($structured['error'] ?? null)->toBe('rejected');
});

it('returns payment-required when the facilitator settle fails', function (): void {
    $rpcRequest = makeReadResourceRequest('mcp://test/paid-echo', [
        '_meta' => ['x402/payment' => buildPaymentMeta('0x000000000000000000000000000000000000beef')],
    ]);

    $response = makeReadResource(new StubFacilitator(verifyOk: true, settleOk: false))
        ->handle($rpcRequest, makeResourceContext([new PaidEchoResource()]));

    /** @var array<string, mixed> $result */
    $result = $response->toArray()['result'];
    expect($result['isError'] ?? null)->toBeTrue();

    /** @var array<string, mixed> $structured */
    $structured = $result['structuredContent'];
    expect($structured['error'] ?? null)->toBe('failed');
});

it('preserves HasUriTemplate variable binding under x402 gating — uses parent::invokeResource not a bare Container::call', function (): void {
    // Concrete URI matching the template `mcp://test/paid-{id}`. The
    // resource handle reads `$request->get('id')`; if invokeResource is
    // skipped, the variable is never merged into the request and the
    // body would not contain the id.
    $concreteUri = 'mcp://test/paid-42';
    $rpcRequest = makeReadResourceRequest($concreteUri, [
        '_meta' => ['x402/payment' => buildPaymentMeta('0x000000000000000000000000000000000000beef', '50000')],
    ]);

    $response = makeReadResource()->handle(
        $rpcRequest,
        makeResourceContext([new PaidTemplatedResource()]),
    );

    /** @var array<string, mixed> $result */
    $result = $response->toArray()['result'];
    expect($result['isError'] ?? false)->toBeFalse();

    // Receipt still rides the result.
    /** @var array<string, mixed> $meta */
    $meta = $result['_meta'];
    expect($meta['x402/payment-response'] ?? null)->toBe(expectedReceipt());

    // Body proves the id was bound from the URI template.
    /** @var list<array<string, mixed>> $contents */
    $contents = $result['contents'];
    expect($contents[0]['text'] ?? null)->toBe('paid templated body for id=42')
        ->and($contents[0]['uri'] ?? null)->toBe($concreteUri);
});

#[X402Price(amount: '0.01', asset: 'USDC', network: 'base')]
final class PaidSyncThrowsRuntimeResource extends Resource
{
    protected string $uri = 'mcp://test/paid-sync-throws-runtime-resource';

    public function description(): string
    {
        return 'Paid resource that throws a generic RuntimeException synchronously.';
    }

    public function handle(): Response
    {
        throw new RuntimeException('sync generic resource failure');
    }
}

#[X402Price(amount: '0.01', asset: 'USDC', network: 'base')]
final class PaidCountingThrowsResource extends Resource
{
    public static int $calls = 0;

    protected string $uri = 'mcp://test/paid-counting-throws-resource';

    public function description(): string
    {
        return 'Paid resource that counts invocations and always throws.';
    }

    public function handle(): Response
    {
        ++self::$calls;

        throw new RuntimeException('counting resource failure');
    }
}

it('does not cache a failed call — the result is never replayed as a success', function (): void {
    // `ReadResource::serializable` emits `{contents: [...]}` with no
    // `isError` key, so the cache-store guard cannot tell a failed paid read
    // from a successful one by payload shape alone. `PaymentGate` tracks the
    // settlement explicitly; without that, the failed read would be frozen
    // into the idempotency cache and handed to every later retry of that
    // authorization as though it had succeeded.
    //
    // With the failure uncached, the retry falls through to the replay guard
    // and gets a fresh 402 — the same shape a failed paid `tools/call`
    // retry already produced.
    PaidCountingThrowsResource::$calls = 0;

    $payment = buildPaymentMeta('0x000000000000000000000000000000000000beef');
    $handler = makeReadResource();

    // A settled call on the same instance must not mark the failed one as settled.
    $handler->handle(
        makeReadResourceRequest('mcp://test/paid-echo', ['_meta' => ['x402/payment' => buildPaymentMeta('0x000000000000000000000000000000000000beef')]]),
        makeResourceContext([new PaidEchoResource()]),
    );

    $first = $handler->handle(
        makeReadResourceRequest('mcp://test/paid-counting-throws-resource', ['_meta' => ['x402/payment' => $payment]]),
        makeResourceContext([new PaidCountingThrowsResource()]),
    );
    $second = $handler->handle(
        makeReadResourceRequest('mcp://test/paid-counting-throws-resource', ['_meta' => ['x402/payment' => $payment]]),
        makeResourceContext([new PaidCountingThrowsResource()]),
    );

    expect(PaidCountingThrowsResource::$calls)->toBe(1);

    /** @var array<string, mixed> $firstResult */
    $firstResult = $first->toArray()['result'];

    /** @var array<string, mixed> $secondResult */
    $secondResult = $second->toArray()['result'];

    // Not a replay of the stored failure: the replay guard refuses the retry.
    expect($secondResult)->not->toBe($firstResult)
        ->and($secondResult['isError'] ?? null)->toBeTrue()
        ->and($secondResult['structuredContent']['error'] ?? null)->toBe('replay_attempt');
});

it('hides the exception message of a failed call when app.debug is off', function (): void {
    // laravel/mcp 1.0 reports-and-redacts non-auth exceptions outside debug
    // mode. The unified catch must do the same, or a paid call would turn
    // internal exception text into wire output.
    config()->set('app.debug', false);

    $rpcRequest = makeReadResourceRequest('mcp://test/paid-sync-throws-runtime-resource', [
        '_meta' => ['x402/payment' => buildPaymentMeta('0x000000000000000000000000000000000000beef')],
    ]);

    $response = makeReadResource()->handle(
        $rpcRequest,
        makeResourceContext([new PaidSyncThrowsRuntimeResource()]),
    );

    $encoded = $response->toJson();

    expect($encoded)->not->toContain('sync generic resource failure')
        ->and($encoded)->toContain('An internal server error occurred.');
});
