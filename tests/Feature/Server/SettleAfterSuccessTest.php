<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Schema\Implementation;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use X402\Exceptions\FacilitatorException;
use X402\Facilitator\DiscoveryPage;
use X402\Facilitator\DiscoveryQuery;
use X402\Facilitator\FacilitatorClient;
use X402\Facilitator\SettleResult;
use X402\Facilitator\SupportedKinds;
use X402\Facilitator\VerifyResult;
use X402\Laravel\Mcp\Attributes\X402Price;
use X402\Laravel\Mcp\Server\Cache\PaidToolResponseCache;
use X402\Laravel\Mcp\Server\ChallengeFactory;
use X402\Laravel\Mcp\Server\Methods\X402CallTool;
use X402\Laravel\Mcp\Server\Methods\X402GetPrompt;
use X402\Laravel\Mcp\Server\Methods\X402ReadResource;
use X402\Laravel\Mcp\Support\PaymentRequiredResult;
use X402\Protocol\PaymentRequired;
use X402\Protocol\PaymentSignature;
use X402\Replay\InMemoryNonceStore;
use X402\Replay\NonceStoreContract;

#[X402Price(amount: '0.01', asset: 'USDC', network: 'base')]
final class ScriptedTool extends Tool
{
    /**
     * @param  Closure(): mixed  $script
     */
    public function __construct(private readonly Closure $script) {}

    public function handle(): mixed
    {
        return ($this->script)();
    }
}

#[X402Price(amount: '0.01', asset: 'USDC', network: 'base')]
final class ScriptedResource extends Resource
{
    protected string $uri = 'mcp://test/scripted';

    /**
     * @param  Closure(): mixed  $script
     */
    public function __construct(private readonly Closure $script) {}

    public function handle(): mixed
    {
        return ($this->script)();
    }
}

#[X402Price(amount: '0.01', asset: 'USDC', network: 'base')]
final class ScriptedPrompt extends Prompt
{
    /**
     * @param  Closure(): mixed  $script
     */
    public function __construct(private readonly Closure $script) {}

    public function handle(): mixed
    {
        return ($this->script)();
    }
}

/**
 * Logs its calls, so a test can check the order of verify, handler and settle.
 */
final class LoggingFacilitator implements FacilitatorClient
{
    /** @var list<string> */
    public array $events = [];

    /** @var list<array<string, mixed>|null> */
    public array $extensions = [];

    /** Replaces the normal answer to a settle call. */
    public ?SettleResult $settlement = null;

    public ?Throwable $settleThrows = null;

    public function __construct(private readonly bool $settles = true) {}

    public function verify(PaymentSignature $signature, PaymentRequired $challenge): VerifyResult
    {
        $this->events[] = 'verify';
        $this->extensions[] = $signature->extensions;

        return new VerifyResult(true, null, '0xpayer');
    }

    public function settle(PaymentSignature $signature, PaymentRequired $challenge): SettleResult
    {
        $this->events[] = 'settle';
        $this->extensions[] = $signature->extensions;

        if ($this->settleThrows instanceof Throwable) {
            throw $this->settleThrows;
        }

        return $this->settlement ?? new SettleResult(
            $this->settles,
            $this->settles ? '0xtxhash' : '',
            $challenge->network,
            '0xpayer',
            $this->settles ? null : 'insufficient_funds',
        );
    }

    public function supported(): SupportedKinds
    {
        return new SupportedKinds(kinds: []);
    }

    public function discoverResources(DiscoveryQuery $query = new DiscoveryQuery()): DiscoveryPage
    {
        return new DiscoveryPage(items: [], limit: $query->limit, offset: $query->offset, total: 0);
    }
}

/**
 * @param  Closure(): mixed  $script
 * @param  array<string, mixed>|null  $payment
 * @return Generator<mixed, JsonRpcResponse>|JsonRpcResponse
 */
function callScripted(
    string $method,
    Closure $script,
    FacilitatorClient $facilitator,
    ?array $payment = null,
    NonceStoreContract $nonces = new InMemoryNonceStore(),
): Generator|JsonRpcResponse {
    $cache = resolve(PaidToolResponseCache::class);
    $challenges = resolve(ChallengeFactory::class);

    [$handler, $params] = match ($method) {
        'tools/call' => [
            new X402CallTool($facilitator, $nonces, $cache, $challenges),
            ['name' => 'scripted-tool', 'arguments' => []],
        ],
        'resources/read' => [
            new X402ReadResource($facilitator, $nonces, $cache, $challenges),
            ['uri' => 'mcp://test/scripted'],
        ],
        'prompts/get' => [
            new X402GetPrompt($facilitator, $nonces, $cache, $challenges),
            ['name' => 'scripted-prompt', 'arguments' => []],
        ],
        default => throw new InvalidArgumentException("No gated handler for [{$method}]."),
    };

    $payment ??= buildPaymentMeta('0x000000000000000000000000000000000000beef');

    return $handler->handle(
        new JsonRpcRequest(id: 1, method: $method, params: [...$params, '_meta' => ['x402/payment' => $payment]]),
        new ServerContext(
            supportedProtocolVersions: ['2025-11-25'],
            serverCapabilities: [],
            implementation: new Implementation('test', '0.0.1'),
            instructions: '',
            maxPaginationLength: 50,
            defaultPaginationLength: 15,
            tools: [new ScriptedTool($script)],
            resources: [new ScriptedResource($script)],
            prompts: [new ScriptedPrompt($script)],
        ),
    );
}

/**
 * The last frame of a stream, or the only answer of a normal call.
 *
 * @param  Generator<mixed, JsonRpcResponse>|JsonRpcResponse  $answer
 * @return array<string, mixed>
 */
function finalFrame(Generator|JsonRpcResponse $answer): array
{
    $frames = $answer instanceof Generator ? iterator_to_array($answer, preserve_keys: false) : [$answer];

    return array_last($frames)?->toArray() ?? throw new RuntimeException('The call gave no answer.');
}

function pendingSettlement(): SettleResult
{
    return SettleResult::pending('0xpendingtx', 'eip155:8453', '0xpayer', '0xpendingtx');
}

dataset('gated methods', ['tools/call', 'resources/read', 'prompts/get']);

dataset('paid answers', [
    'a normal answer' => [static fn (): Response => Response::text('paid content')],
    'a stream' => [static function (): Generator {
        yield Response::text('paid content');
    }],
]);

// Somebody who rebuilds the payment from the chain has none, or the one of another challenge.
dataset('extensions of somebody else', [
    'no token' => [[]],
    'another token' => [['php-x402-retry-token' => ['info' => ['token' => str_repeat('f', 32)]]]],
]);

dataset('failed calls', [
    'throws' => [static fn (): never => throw new RuntimeException('handler failed')],
    'refuses access' => [static fn (): never => throw new AuthorizationException('handler failed')],
    'returns an error' => [static fn (): Response => Response::error('handler failed')],
    'returns an error next to content' => [static fn (): ResponseFactory => new ResponseFactory([
        Response::text('partial content'),
        Response::error('handler failed'),
    ])],
    'returns something else' => [static fn (): int => 42],
    'throws in a stream' => [static function (): Generator {
        yield Response::notification('progress', ['percent' => 50]);

        throw new RuntimeException('handler failed');
    }],
    'refuses access in a stream' => [static function (): Generator {
        yield Response::notification('progress', ['percent' => 50]);

        throw new AuthorizationException('handler failed');
    }],
    'streams an error' => [static function (): Generator {
        yield Response::text('partial content');

        yield Response::error('handler failed');
    }],
]);

it('charges after the handler succeeds', function (string $method): void {
    $facilitator = new LoggingFacilitator();

    $answer = callScripted($method, static function () use ($facilitator): Response {
        $facilitator->events[] = 'handler';

        return Response::text('paid content');
    }, $facilitator);

    expect($facilitator->events)->toBe(['verify', 'handler', 'settle'])
        ->and($answer)->toBeInstanceOf(JsonRpcResponse::class)
        ->and(finalFrame($answer))->toHaveKey('result._meta', ['x402/payment-response' => expectedReceipt()]);
})->with('gated methods');

it('charges for a stream after its last response and before the content goes out', function (string $method): void {
    $facilitator = new LoggingFacilitator();

    $answer = callScripted($method, static function () use ($facilitator): Generator {
        yield Response::notification('progress', ['percent' => 50]);

        yield Response::text('paid content');

        $facilitator->events[] = 'handler ended';
    }, $facilitator);

    if (! $answer instanceof Generator) {
        throw new RuntimeException('Expected a stream.');
    }

    $seen = [];

    foreach ($answer as $frame) {
        $facilitator->events[] = 'frame';
        $seen[] = $frame;
    }

    expect($facilitator->events)->toBe(['verify', 'frame', 'handler ended', 'settle', 'frame'])
        ->and($seen[1]->toArray())->toHaveKey('result._meta', ['x402/payment-response' => expectedReceipt()])
        ->and($seen[1]->toJson())->toContain('paid content');
})->with('gated methods');

it('adds the receipt to the metadata of the handler', function (string $method): void {
    $script = static fn (): ResponseFactory => new ResponseFactory(Response::text('paid content'))->withMeta('trace', 'abc');

    expect(finalFrame(callScripted($method, $script, new LoggingFacilitator())))
        ->toHaveKey('result._meta', ['trace' => 'abc', 'x402/payment-response' => expectedReceipt()]);
})->with('gated methods');

it('does not charge for a failed call', function (string $method, Closure $script): void {
    $facilitator = new LoggingFacilitator();

    $frame = finalFrame(callScripted($method, $script, $facilitator));

    expect($facilitator->events)->toBe(['verify'])
        ->and($frame)->toHaveKey('result')
        ->and(json_encode($frame))->not->toContain('x402/payment-response');
})->with('gated methods')->with('failed calls');

it('does not charge when the handler answers with a protocol error', function (string $method): void {
    $facilitator = new LoggingFacilitator();
    $script = static fn (): never => throw new JsonRpcException('not today', -32001);

    expect(fn (): Generator|JsonRpcResponse => callScripted($method, $script, $facilitator))
        ->toThrow(JsonRpcException::class, 'not today')
        ->and($facilitator->events)->toBe(['verify']);
})->with('gated methods');

it('does not charge for an answer that cannot be encoded', function (string $method): void {
    $facilitator = new LoggingFacilitator();
    $script = static fn (): Response => Response::text("\xB1\x31");

    expect(fn (): Generator|JsonRpcResponse => callScripted($method, $script, $facilitator))
        ->toThrow(JsonException::class)
        ->and($facilitator->events)->toBe(['verify']);
})->with('gated methods');

it('keeps the content back when the payment does not settle', function (string $method, Closure $script): void {
    $facilitator = new LoggingFacilitator(settles: false);

    $frame = finalFrame(callScripted($method, $script, $facilitator));

    expect($facilitator->events)->toBe(['verify', 'settle'])
        ->and($frame)->toHaveKey('result.isError', true)
        ->and($frame)->toHaveKey('result.structuredContent.error', 'insufficient_funds')
        ->and(json_encode($frame))->not->toContain('paid content')
        ->and(json_encode($frame))->not->toContain('x402/payment-response');
})->with('gated methods')->with('paid answers');

it('closes a stream with a protocol error when its answer cannot be encoded', function (string $method): void {
    config()->set('app.debug', false);

    $facilitator = new LoggingFacilitator();

    $frame = finalFrame(callScripted($method, static function (): Generator {
        yield Response::text("\xB1\x31");
    }, $facilitator));

    expect($facilitator->events)->toBe(['verify'])
        ->and($frame)->toBe([
            'jsonrpc' => '2.0',
            'id' => 1,
            'error' => ['code' => -32603, 'message' => 'An internal server error occurred.'],
        ]);
})->with('gated methods');

it('refuses a payment whose call failed and accepts a new one', function (string $method): void {
    $facilitator = new LoggingFacilitator();
    $nonces = new InMemoryNonceStore();
    $payment = buildPaymentMeta('0x000000000000000000000000000000000000beef');

    $failing = static fn (): never => throw new RuntimeException('handler failed');
    $working = static fn (): Response => Response::text('paid content');

    callScripted($method, $failing, $facilitator, $payment, $nonces);

    $samePayment = finalFrame(callScripted($method, $working, $facilitator, $payment, $nonces));

    expect(json_encode($samePayment))->toContain('replay_attempt')
        ->and($facilitator->events)->toBe(['verify']);

    $newPayment = finalFrame(callScripted($method, $working, $facilitator, nonces: $nonces));

    expect(json_encode($newPayment))->toContain('paid content')
        ->and($facilitator->events)->toBe(['verify', 'verify', 'settle']);
})->with('gated methods');

it('does not replay a refused settlement as the answer', function (string $method): void {
    $facilitator = new LoggingFacilitator(settles: false);
    $nonces = new InMemoryNonceStore();
    $payment = buildPaymentMeta('0x000000000000000000000000000000000000beef');
    $script = static fn (): Response => Response::text('paid content');

    callScripted($method, $script, $facilitator, $payment, $nonces);

    $retry = finalFrame(callScripted($method, $script, $facilitator, $payment, $nonces));

    expect($retry)->toHaveKey('result.structuredContent.error', 'replay_attempt');
})->with('gated methods');

it('refuses a payment that is not for the offer', function (string $method, array $accepted, string $value, string $reason): void {
    $facilitator = new LoggingFacilitator();
    $payment = buildPaymentMeta('0x000000000000000000000000000000000000beef', $value);
    $offer = [
        'scheme' => 'exact',
        'network' => 'eip155:8453',
        'amount' => '10000',
        'asset' => config()->string('x402.asset.address'),
        'payTo' => '0x000000000000000000000000000000000000beef',
        'maxTimeoutSeconds' => 60,
    ];
    $script = static fn (): Response => Response::text('paid content');

    $frame = finalFrame(callScripted($method, $script, $facilitator, [...$payment, 'accepted' => [...$offer, ...$accepted]]));

    expect($facilitator->events)
        ->toBeEmpty()
        ->and($frame)->toHaveKey('result.isError', true)
        ->and($frame)->toHaveKey('result.structuredContent.accepts.0.amount', '10000')
        ->and(json_encode($frame))->toContain('(' . $reason . ')')
        ->and(json_encode($frame))->not->toContain('paid content');
})->with('gated methods')->with([
    'another amount' => [['amount' => '1'], '10000', 'invalid_payment_requirements'],
    'another asset' => [['asset' => '0x00000000000000000000000000000000000000aa'], '10000', 'invalid_payment_requirements'],
    'another recipient' => [['payTo' => '0x00000000000000000000000000000000000000aa'], '10000', 'invalid_payment_requirements'],
    'signed for less' => [[], '9999', 'invalid_exact_evm_payload_authorization_value_mismatch'],
]);

it('refuses a payment that stays valid for longer than a cache can remember it', function (string $method, int $validFor): void {
    $facilitator = new LoggingFacilitator();
    $payment = buildPaymentMeta('0x000000000000000000000000000000000000beef');
    $payment['payload']['authorization']['validBefore'] = $validFor === PHP_INT_MAX ? PHP_INT_MAX : Date::now()->getTimestamp() + $validFor;

    $frame = finalFrame(callScripted($method, static fn (): Response => Response::text('paid content'), $facilitator, $payment));

    expect($facilitator->events)
        ->toBeEmpty()
        ->and($frame)->toHaveKey('result.isError', true)
        ->toHaveKey('result.structuredContent.accepts')
        ->and(json_encode($frame))->toContain('stays valid for too long', 'invalid_payload')
        ->and(json_encode($frame))->not->toContain('paid content');
})->with('gated methods')->with([
    'just over 30 days' => [30 * 86400 + 5],
    'as long as possible' => [PHP_INT_MAX],
]);

it('accepts a payment that stays valid for long enough', function (string $method, int $maxTimeout, int $validFor): void {
    config()->set('x402.max_timeout_seconds', $maxTimeout);

    $payment = buildPaymentMeta('0x000000000000000000000000000000000000beef');
    $payment['payload']['authorization']['validBefore'] = Date::now()->getTimestamp() + $validFor;

    expect(json_encode(finalFrame(callScripted($method, static fn (): Response => Response::text('paid content'), new LoggingFacilitator(), $payment))))
        ->toContain('paid content');
})->with('gated methods')->with([
    'just under 30 days' => [60, 30 * 86400 - 60],
    'the longer timeout of the offer' => [40 * 86400, 40 * 86400],
]);

it('accepts the offer in another letter case', function (string $method): void {
    $facilitator = new LoggingFacilitator();
    $payment = [...buildPaymentMeta('0x000000000000000000000000000000000000beef'), 'accepted' => [
        'scheme' => 'exact',
        'network' => 'eip155:8453',
        'amount' => '10000',
        'asset' => strtolower(config()->string('x402.asset.address')),
        'payTo' => '0x000000000000000000000000000000000000BEEF',
        'maxTimeoutSeconds' => 60,
    ]];

    callScripted($method, static fn (): Response => Response::text('paid content'), $facilitator, $payment);

    expect($facilitator->events)->toBe(['verify', 'settle']);
})->with('gated methods');

it('replays the same JSON for a result with objects', function (): void {
    $payment = buildPaymentMeta('0x000000000000000000000000000000000000beef');
    $script = static fn (): ResponseFactory => Response::structured([
        'empty' => (object) [],
        'list' => [],
        'keys' => (object) ['0' => 'a', '1' => 'b'],
        'nested' => [(object) ['date' => CarbonImmutable::parse('2026-01-01')]],
        'price' => 1.0,
    ]);

    $first = callScripted('tools/call', $script, new LoggingFacilitator(), $payment);
    $second = callScripted('tools/call', $script, new LoggingFacilitator(), $payment);

    expect(json_encode(finalFrame($second)))->toBe(json_encode(finalFrame($first)))
        ->toContain('"empty":{}', '"list":[]', '"keys":{"0":"a","1":"b"}');
});

it('asks for the same payment again while the settlement is pending', function (string $method, Closure $script): void {
    $facilitator = new LoggingFacilitator();
    $facilitator->settlement = pendingSettlement();

    $frame = finalFrame(callScripted($method, $script, $facilitator));

    /** @var array<string, mixed> $result */
    $result = $frame['result'];

    expect($result)->toHaveKey('isError', true)
        ->toHaveKey('structuredContent.status', 'pending')
        ->toHaveKey('structuredContent.transaction', '0xpendingtx')
        ->toHaveKey('_meta', ['x402/payment-response' => [
            'success' => false,
            'transaction' => '0xpendingtx',
            'network' => 'eip155:8453',
            'payer' => '0xpayer',
            'tracker' => '0xpendingtx',
            'errorReason' => 'settlement_pending',
        ]])
        ->and(PaymentRequiredResult::matches($result))->toBeFalse()
        ->and(json_encode($frame))->not->toContain('accepts')
        ->and(json_encode($frame))->not->toContain('paid content');
})->with('gated methods')->with('paid answers');

it('delivers the first answer when a pending payment settles', function (string $method): void {
    $runs = 0;
    $script = static function () use (&$runs): Response {
        $runs++;

        return Response::text('paid content');
    };
    $facilitator = new LoggingFacilitator();
    $nonces = new InMemoryNonceStore();
    $payment = buildPaymentMeta('0x000000000000000000000000000000000000beef');

    $facilitator->settlement = pendingSettlement();
    callScripted($method, $script, $facilitator, $payment, $nonces);
    $stillPending = finalFrame(callScripted($method, $script, $facilitator, $payment, $nonces));

    $facilitator->settlement = null;
    $settled = finalFrame(callScripted($method, $script, $facilitator, $payment, $nonces));
    $retry = finalFrame(callScripted($method, $script, $facilitator, $payment, $nonces));

    expect($stillPending)->toHaveKey('result.structuredContent.status', 'pending')
        ->and($settled)->toHaveKey('result._meta', ['x402/payment-response' => expectedReceipt()])
        ->and(json_encode($settled))->toContain('paid content')
        ->and($retry)->toBe($settled)
        ->and($runs)->toBe(1)
        ->and($facilitator->events)->toBe(['verify', 'settle', 'settle', 'settle']);
})->with('gated methods');

it('delivers a pending stream as one answer', function (string $method): void {
    $script = static function (): Generator {
        yield Response::notification('progress', ['percent' => 50]);

        yield Response::text('paid content');
    };
    $facilitator = new LoggingFacilitator();
    $payment = buildPaymentMeta('0x000000000000000000000000000000000000beef');

    $facilitator->settlement = pendingSettlement();
    finalFrame(callScripted($method, $script, $facilitator, $payment));

    $facilitator->settlement = null;
    $answer = callScripted($method, $script, $facilitator, $payment);

    expect($answer)->toBeInstanceOf(JsonRpcResponse::class)
        ->and(finalFrame($answer))->toHaveKey('result._meta', ['x402/payment-response' => expectedReceipt()])
        ->and(json_encode(finalFrame($answer)))->toContain('paid content');
})->with('gated methods');

it('finishes a pending payment that expired in the meantime', function (string $method): void {
    $facilitator = new LoggingFacilitator();
    $payment = buildPaymentMeta('0x000000000000000000000000000000000000beef');
    $script = static fn (): Response => Response::text('paid content');

    $facilitator->settlement = pendingSettlement();
    callScripted($method, $script, $facilitator, $payment);

    $payment['payload']['authorization']['validBefore'] = 1;
    $facilitator->settlement = null;
    callScripted($method, $script, $facilitator, $payment);

    expect(json_encode(finalFrame(callScripted($method, $script, $facilitator, $payment))))->toContain('paid content');
})->with('gated methods');

it('stays pending when the facilitator refuses the second attempt for another reason', function (string $method): void {
    $facilitator = new LoggingFacilitator();
    $payment = buildPaymentMeta('0x000000000000000000000000000000000000beef');
    $script = static fn (): Response => Response::text('paid content');

    $facilitator->settlement = pendingSettlement();
    callScripted($method, $script, $facilitator, $payment);

    $facilitator->settlement = new SettleResult(false, '', 'eip155:8453', '0xpayer', 'nonce_already_used');

    expect(finalFrame(callScripted($method, $script, $facilitator, $payment)))
        ->toHaveKey('result.structuredContent.status', 'pending')
        ->toHaveKey('result.structuredContent.transaction', '0xpendingtx');
})->with('gated methods');

it('asks for the same payment again when the facilitator gives no answer', function (string $method, Closure $script): void {
    Exceptions::fake();

    $facilitator = new LoggingFacilitator();
    $facilitator->settleThrows = new FacilitatorException('facilitator is down');

    $frame = finalFrame(callScripted($method, $script, $facilitator));

    expect($frame)->toHaveKey('result.isError', true)
        ->toHaveKey('result.structuredContent.status', 'pending')
        ->and(json_encode($frame))->toContain('Send the same payment again')
        ->not->toContain('accepts')
        ->not->toContain('paid content')
        ->not->toContain('facilitator is down');

    Exceptions::assertReported(FacilitatorException::class);
})->with('gated methods')->with('paid answers');

it('delivers the first answer when the facilitator answers again', function (string $method): void {
    $runs = 0;
    $script = static function () use (&$runs): Response {
        $runs++;

        return Response::text('paid content');
    };
    $facilitator = new LoggingFacilitator();
    $nonces = new InMemoryNonceStore();
    $payment = buildPaymentMeta('0x000000000000000000000000000000000000beef');

    $facilitator->settleThrows = new FacilitatorException('facilitator is down');
    callScripted($method, $script, $facilitator, $payment, $nonces);
    $stillDown = finalFrame(callScripted($method, $script, $facilitator, $payment, $nonces));

    $facilitator->settleThrows = null;
    $settled = finalFrame(callScripted($method, $script, $facilitator, $payment, $nonces));
    $retry = finalFrame(callScripted($method, $script, $facilitator, $payment, $nonces));

    expect($stillDown)->toHaveKey('result.structuredContent.status', 'pending')
        ->and($settled)->toHaveKey('result._meta', ['x402/payment-response' => expectedReceipt()])
        ->and(json_encode($settled))->toContain('paid content')
        ->and($retry)->toBe($settled)
        ->and($runs)->toBe(1)
        ->and($facilitator->events)->toBe(['verify', 'settle', 'settle', 'settle']);
})->with('gated methods');

it('does not ask for a new payment when the facilitator refuses one that it did not answer before', function (string $method): void {
    $facilitator = new LoggingFacilitator();
    $payment = buildPaymentMeta('0x000000000000000000000000000000000000beef');
    $script = static fn (): Response => Response::text('paid content');

    $facilitator->settleThrows = new FacilitatorException('facilitator is down');
    callScripted($method, $script, $facilitator, $payment);

    // The first attempt can have emptied the wallet.
    $facilitator->settleThrows = null;
    $facilitator->settlement = new SettleResult(false, '', 'eip155:8453', '0xpayer', 'insufficient_funds');

    $frame = finalFrame(callScripted($method, $script, $facilitator, $payment));

    expect($frame)->toHaveKey('result.structuredContent.status', 'unknown')
        ->toHaveKey('result.structuredContent.error', 'insufficient_funds')
        ->and(json_encode($frame))->not->toContain('accepts')
        ->and(json_encode($frame))->not->toContain('paid content');
})->with('gated methods');

it('keeps the pending transaction when the facilitator gives no answer later', function (string $method): void {
    $facilitator = new LoggingFacilitator();
    $payment = buildPaymentMeta('0x000000000000000000000000000000000000beef');
    $script = static fn (): Response => Response::text('paid content');

    $facilitator->settlement = pendingSettlement();
    callScripted($method, $script, $facilitator, $payment);

    $facilitator->settleThrows = new FacilitatorException('facilitator is down');

    expect(finalFrame(callScripted($method, $script, $facilitator, $payment)))
        ->toHaveKey('result.structuredContent.status', 'pending')
        ->toHaveKey('result.structuredContent.transaction', '0xpendingtx');
})->with('gated methods');

it('gives a paid answer again after the payment expired', function (string $method): void {
    $facilitator = new LoggingFacilitator();
    $nonces = new InMemoryNonceStore();
    $payment = buildPaymentMeta('0x000000000000000000000000000000000000beef');
    $script = static fn (): Response => Response::text('paid content');

    $paid = finalFrame(callScripted($method, $script, $facilitator, $payment, $nonces));
    $payment['payload']['authorization']['validBefore'] = 1;

    expect(finalFrame(callScripted($method, $script, $facilitator, $payment, $nonces)))->toBe($paid)
        ->and($facilitator->events)->toBe(['verify', 'settle']);
})->with('gated methods');

it('does not ask for a new payment when the buyer may have been charged', function (string $method, string $transaction, string $reason): void {
    // Somebody can copy the payment from the transaction and submit it first.
    // The buyer is then charged, and the facilitator reports a failure.
    $facilitator = new LoggingFacilitator();
    $facilitator->settlement = new SettleResult(false, $transaction, 'eip155:8453', '0xpayer', $reason);

    $nonces = new InMemoryNonceStore();
    $payment = buildPaymentMeta('0x000000000000000000000000000000000000beef');
    $script = static fn (): Response => Response::text('paid content');

    $failed = finalFrame(callScripted($method, $script, $facilitator, $payment, $nonces));
    $retry = finalFrame(callScripted($method, $script, $facilitator, $payment, $nonces));

    expect($failed)->toHaveKey('result.isError', true)
        ->toHaveKey('result.structuredContent.status', 'unknown')
        ->toHaveKey('result.structuredContent.error', $reason)
        ->and($retry)->toHaveKey('result.structuredContent.status', 'unknown')
        ->toHaveKey('result.structuredContent.error', 'replay_attempt')
        ->and(json_encode([$failed, $retry]))->toContain('Payer 0xfrom, nonce 0x')
        ->not->toContain('accepts')
        ->and(json_encode([$failed, $retry]))->not->toContain('paid content');
})->with('gated methods')->with([
    'transaction failed' => ['0xfailedtx', 'invalid_exact_evm_transaction_failed'],
    'nonce used' => ['', 'invalid_exact_evm_nonce_already_used'],
]);

it('does not ask for a new payment when the pending transaction failed', function (string $method): void {
    $facilitator = new LoggingFacilitator();
    $payment = buildPaymentMeta('0x000000000000000000000000000000000000beef');
    $script = static fn (): Response => Response::text('paid content');

    $facilitator->settlement = pendingSettlement();
    callScripted($method, $script, $facilitator, $payment);

    $facilitator->settlement = new SettleResult(false, '0xpendingtx', 'eip155:8453', '0xpayer', 'invalid_transaction_state');
    $frame = finalFrame(callScripted($method, $script, $facilitator, $payment));

    expect($frame)->toHaveKey('result.structuredContent.error', 'invalid_transaction_state')
        ->toHaveKey('result.structuredContent.transaction', '0xpendingtx')
        ->and(json_encode($frame))->not->toContain('accepts')
        ->and(json_encode($frame))->not->toContain('paid content');
})->with('gated methods');

it('gives a paid answer again only to the agent that has the retry token', function (string $method, array $extensions): void {
    $facilitator = new LoggingFacilitator();
    $nonces = new InMemoryNonceStore();
    $payment = buildPaymentMeta('0x000000000000000000000000000000000000beef');
    $script = static fn (): Response => Response::text('paid content');

    callScripted($method, $script, $facilitator, $payment, $nonces);
    $other = finalFrame(callScripted($method, $script, $facilitator, [...$payment, 'extensions' => $extensions], $nonces));
    $retry = finalFrame(callScripted($method, $script, $facilitator, $payment, $nonces));

    expect(json_encode($other))->toContain('replay_attempt')->not->toContain('paid content')
        ->and(json_encode($retry))->toContain('paid content')
        ->and($facilitator->events)->toBe(['verify', 'settle']);
})->with('gated methods')->with('extensions of somebody else');

it('finishes a pending payment only for the agent that has the retry token', function (string $method, array $extensions): void {
    $facilitator = new LoggingFacilitator();
    $nonces = new InMemoryNonceStore();
    $payment = buildPaymentMeta('0x000000000000000000000000000000000000beef');
    $script = static fn (): Response => Response::text('paid content');

    $facilitator->settlement = pendingSettlement();
    callScripted($method, $script, $facilitator, $payment, $nonces);

    $facilitator->settlement = null;
    $other = finalFrame(callScripted($method, $script, $facilitator, [...$payment, 'extensions' => $extensions], $nonces));
    $finished = finalFrame(callScripted($method, $script, $facilitator, $payment, $nonces));

    expect(json_encode($other))->toContain('replay_attempt')->not->toContain('paid content')
        ->and(json_encode($finished))->toContain('paid content');
})->with('gated methods')->with('extensions of somebody else');

it('gives the answer once to an agent that does not send the retry token back', function (string $method, bool $isPendingFirst): void {
    $facilitator = new LoggingFacilitator();
    $nonces = new InMemoryNonceStore();
    $payment = array_diff_key(buildPaymentMeta('0x000000000000000000000000000000000000beef'), ['extensions' => true]);
    $script = static fn (): Response => Response::text('paid content');

    if ($isPendingFirst) {
        $facilitator->settlement = pendingSettlement();
        callScripted($method, $script, $facilitator, $payment, $nonces);
        $facilitator->settlement = null;
    }

    $paid = finalFrame(callScripted($method, $script, $facilitator, $payment, $nonces));
    $again = finalFrame(callScripted($method, $script, $facilitator, $payment, $nonces));

    expect(json_encode($paid))->toContain('paid content')
        ->and($again)->toHaveKey('result.isError', true)
        ->toHaveKey('result.structuredContent.status', 'delivered')
        ->toHaveKey('result.structuredContent.transaction', '0xtxhash')
        ->toHaveKey('result._meta', ['x402/payment-response' => expectedReceipt()])
        ->and(json_encode($again))->not->toContain('paid content')
        ->and(json_encode($again))->not->toContain('accepts');
})->with('gated methods')->with(['settled at once' => false, 'pending first' => true]);

it('puts another retry token in every challenge and does not give it to the facilitator', function (string $method): void {
    $script = static fn (): Response => Response::text('paid content');
    $facilitator = new LoggingFacilitator();

    $first = finalFrame(callScripted($method, $script, $facilitator, []));
    $second = finalFrame(callScripted($method, $script, $facilitator, []));
    callScripted($method, $script, $facilitator, buildPaymentMeta('0x000000000000000000000000000000000000beef'));

    $token = 'result.structuredContent.extensions.php-x402-retry-token.info.token';

    expect(data_get($first, $token))->toMatch('/^[0-9a-f]{32}$/')
        ->and(data_get($second, $token))->not->toBe(data_get($first, $token))
        ->and($facilitator->extensions)->toBe([null, null]);
})->with('gated methods');
