# laravel-x402-mcp

[![Latest Version on Packagist](https://img.shields.io/packagist/v/sandermuller/laravel-x402-mcp.svg?style=flat-square)](https://packagist.org/packages/sandermuller/laravel-x402-mcp)
[![GitHub Tests Action Status](https://github.com/SanderMuller/laravel-x402-mcp/actions/workflows/run-tests.yml/badge.svg?branch=main)](https://github.com/SanderMuller/laravel-x402-mcp/actions/workflows/run-tests.yml)
[![Total Downloads](https://img.shields.io/packagist/dt/sandermuller/laravel-x402-mcp.svg?style=flat-square)](https://packagist.org/packages/sandermuller/laravel-x402-mcp)
[![License](https://img.shields.io/packagist/l/sandermuller/laravel-x402-mcp.svg?style=flat-square)](LICENSE)

Gate [`laravel/mcp`](https://github.com/laravel/mcp) tools behind x402 stablecoin payments. Conformant with the x402 v2 MCP transport spec (`specs/transports-v2/mcp.md`).

Bridge between [`sandermuller/laravel-x402`](https://github.com/sandermuller/laravel-x402) (^0.9) and `laravel/mcp` (^1.2.1), on PHP 8.4+ and Laravel 12 or 13. Annotate paid tools with the `#[X402Price]` attribute. Agents include the signed payment payload in `params._meta["x402/payment"]` (JSON-RPC level — not an HTTP header). The advertised price travels back on `tools/list` / `resources/list` / `prompts/list` via `_meta["x402/price"]`.

## Install

```bash
composer require sandermuller/laravel-x402-mcp
```

The bridge inherits its facilitator wiring, recipient address, and asset config from `laravel-x402`. Run that package's installer first:

```bash
php artisan x402:install
```

This sets `X402_RECIPIENT` and (optionally) `X402_PRIVATE_KEY` in `.env` and publishes the `config/x402.php` file. Verify with `php artisan x402:verify-config`. Without a recipient, every call to a paid tool, resource or prompt fails, unless its price has `payTo`.

## Usage

### 1. Annotate a paid tool

```php
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use X402\Laravel\Mcp\Attributes\X402Price;

#[X402Price(amount: '0.01', asset: 'USDC', network: 'base')]
final class FetchPremiumData extends Tool
{
    public function description(): string
    {
        return 'Premium dataset. Costs $0.01 USDC on Base.';
    }

    public function handle(Request $request): Response
    {
        // Runs after the payment is verified. The buyer pays only when this succeeds.
        return Response::json(['data' => '...']);
    }
}
```

`payTo` overrides the global `x402.recipient` for a specific tool:

```php
#[X402Price(amount: '5.00', asset: 'USDC', network: 'base', payTo: '0xa11ce...')]
```

`asset` is a symbol from `x402.asset` or `x402.assets`. A call to a tool with an unknown symbol fails. USDC uses the contract of the network in the price, so `network: 'base-sepolia'` needs no extra config. Any other token needs its own entry for each network.

### 2. Wire the gating method handlers on your Server

```php
use Laravel\Mcp\Server;
use X402\Laravel\Mcp\Server\Concerns\WithX402Payment;

final class MyMcpServer extends Server
{
    use WithX402Payment;

    protected array $tools = [
        FetchPremiumData::class,
    ];
}
```

The `WithX402Payment` trait registers six method handlers when the server starts:

- `tools/list` → `X402ListTools` — advertises priced tools as `_meta["x402/price"]` so agents know the price *before* invoking.
- `tools/call` → `X402CallTool` — gates priced tools behind a verified + settled payment; passes free tools through unchanged.
- `resources/list` → `X402ListResources` — advertises priced resources as `_meta["x402/price"]` (templates excluded; they list under `resources/templates/list`).
- `resources/read` → `X402ReadResource` — gates priced `Resource` subclasses. The resource's URI is the challenge resource verbatim (no synthetic prefix).
- `prompts/list` → `X402ListPrompts` — advertises priced prompts as `_meta["x402/price"]`.
- `prompts/get` → `X402GetPrompt` — gates priced `Prompt` subclasses. Synthesises `mcp://prompt/{name}` for the challenge resource.

The trait hooks on `start()`, not `boot()`, so any subclass overriding `boot()` still gets x402 gating without having to know about this trait. If you want to opt *out* of trait defaults — for example to register your own `tools/call` handler — use `addMethod()` inside `boot()`; explicit registrations made there win over the trait. If you also override `start()`, call `parent::start()` so the trait runs.

### Gating resources and prompts

The same `#[X402Price]` attribute applies to `Resource` and `Prompt` subclasses:

```php
use Laravel\Mcp\Server\Resource;
use X402\Laravel\Mcp\Attributes\X402Price;

#[X402Price(amount: '0.05', asset: 'USDC', network: 'base')]
final class PremiumDataset extends Resource
{
    protected string $uri = 'data://premium/v1';

    public function handle(): Response
    {
        return Response::text('...');
    }
}
```

Differences from tool gating:

- **Challenge URI shape.** Tools use `mcp://tool/{name}`. Resources use the request URI verbatim (e.g. `data://premium/v1`) — they're already URI-addressed. Prompts use `mcp://prompt/{name}`.
- **`HasUriTemplate` resources.** A priced template gates *every* concrete URI under it — `parent::invokeResource` is used (not a bare container call), so URI-template variables stay bound to the request inside the resource handler.
- **Error envelope shape.** A 402 challenge for a paid resource or prompt uses the same `result.isError + structuredContent: PaymentRequired + content[0].text` envelope as `tools/call`. `X402ReadResource` and `X402GetPrompt` both implement `Errable` so the envelope serialises as a JSON-RPC `result`, not a JSON-RPC error.

### 3. What `X402CallTool` does

1. Looks up the invoked tool, checks for `#[X402Price]`.
2. If unpriced — passes through to the standard `CallTool`.
3. If priced — reads `params._meta["x402/payment"]` for the signed payload, verifies it via the bound `FacilitatorClient`, then runs the tool.
4. If the tool succeeds — settles the payment and injects `result._meta["x402/payment-response"]` with the settlement receipt.
5. If the payment is missing or refused, returns a tool result with `isError: true` + `structuredContent: PaymentRequired` + `content[0].text` (JSON-stringified).

The replay store from `laravel-x402` is reused — concurrent requests with the same authorization are rejected before hitting the facilitator.

### When the buyer is charged

The payment settles after the tool, resource or prompt succeeds, and before the result goes out. A failed call is not charged, and its result carries no receipt. A call fails when the handler throws, returns or streams a `Response::error(...)`, or returns a result that cannot be encoded as JSON. The results of `resources/read` and `prompts/get` have no `isError` field, so there the missing receipt is the sign of a failed call.

Validation and authorization failures carry their own message. Any other exception is reported through the application's exception handler and replaced with a generic string unless `app.debug` is on.

- **Retry after a failed call.** The server accepts each signed payment once, so the agent must sign a new payment. A retry with the old one gets `replay_attempt`.
- **The settlement is refused.** The agent gets the 402 envelope and not the result, but the handler has already run. Avoid work in a paid handler that you cannot undo.
- **The transaction failed, or the nonce is used.** The buyer may still be charged, because somebody can copy a payment from its transaction and submit it first. The agent gets a result with `isError: true`, `structuredContent.status: "unknown"`, the payer and the nonce, without `accepts`, so it does not pay again by itself. Check the payment on chain. A `replay_attempt` has the same shape.
- **The settlement is pending.** The transaction is sent but not confirmed yet. The agent gets a result with `isError: true`, `structuredContent.status: "pending"` and the transaction, without the paid content and without `accepts`. It must send the same payment again, with the same arguments. When the payment has settled, it gets the answer of the first call, and the handler does not run again. This works for the time in `x402.response_cache.ttl`.
- **The facilitator does not answer the settle call.** The payment can have settled or not. The agent gets the same `status: "pending"` result, without a transaction, and your exception handler gets the error. When the agent sends the same payment again, the server settles it again and delivers the answer of the first call. If the facilitator then refuses the payment, for example because the nonce is used, the agent gets `status: "unknown"`.
- **Streams.** Notifications go out before the payment settles. Do not put paid content in them.
- **Slow handlers.** The payment must still be valid when the handler ends. Set `x402.max_timeout_seconds` higher than the longest run time.
- **Long payments.** A payment that stays valid for more than 30 days is refused, because not every cache can remember its nonce for longer. A higher `x402.max_timeout_seconds` raises the limit.

`#[Cacheable]` on a server (or a resource's `cacheable()`) emits client-facing cache hints. Do not mark a priced resource — or a server that hosts one — as `CacheScope::Public`: a paid result advertised as publicly cacheable can be replayed by intermediaries without payment.

The HTTP-level `PAYMENT-SIGNATURE` / `PAYMENT-RESPONSE` headers used by the x402 HTTP transport are **NOT** used in MCP — payment travels at the JSON-RPC layer, inside the request/response body.

## Idempotency

A transport drop between facilitator-settle and JSON-RPC delivery would otherwise leave the user paid without recourse: the agent retries the same signed authorization, the replay-guard rejects the duplicate nonce with `replay_attempt`, and there's no path back. The bundled `PaidToolResponseCache` closes that gap — the same idea as `laravel-x402` 0.3's `x402.cache` middleware, applied to JSON-RPC `tools/call`, `resources/read`, and `prompts/get`.

How it works:

1. Before claiming the nonce, the handler computes a `CacheScope` (`tools/call|mcp://tool/{name}|sha256(canonical_args)` etc.) and looks up a cached response keyed by `(scope, signature, token)`.
2. On HIT: rebuild the cached `JsonRpcResponse` with the new request's `id` and return it. No facilitator round-trip, no nonce burn.
3. On MISS: claim the nonce, verify, run the primitive, settle, store the result under `(scope, signature, token)`, return.

What's pinned in the key:

- **Scope segments** — method (`tools/call` / `resources/read` / `prompts/get`), challenge resource URI (`mcp://tool/{name}` / concrete resource URI / `mcp://prompt/{name}`), and a `sha256` of the canonical-JSON `params.arguments` for tools and prompts. Two reads of `mcp://x/users/1` and `mcp://x/users/2` under the same priced template never collide; same payload + different tool name falls through to `guardReplay` and gets `replay_attempt`.
- **The buyer's secret** — the settlement publishes the signed authorization and its `signature` on chain. So every 402 has a random token in `extensions`, and it is part of the key. Protocol v2 requires clients to send `extensions` back, and the official x402 clients do.

What's NOT cached:

- **402 challenges** — every retry must reprompt for payment.
- **A payment without the token** — the agent gets the answer once. A retry gets an error with `status: delivered` and no `accepts`, so the agent does not pay twice. A pending payment can still be finished, but somebody who reads it on chain can do that first and get the answer.
- **Streaming responses** (`Generator` returns) — there's no atomic snapshot to replay. If the connection drops after the settlement and before the last frame arrives, the payment stands and a retry gets `replay_attempt`.
- **Failed calls** — they are not charged, so there is no paid result to replay.
- **Sub-second concurrent retries** — the lookup-then-claim ordering does not eliminate retry storms. Two retries within milliseconds can both miss the lookup; one wins `guardReplay`, the other gets `replay_attempt`. Real MCP transports rarely fire sub-second retries (HTTP/2 retry policies and stdio reuse a single in-flight call), so the gap is mostly theoretical. Revisit with a pending-reservation pattern if a production deployment surfaces a real complaint.

Configuration. The cache-store name and TTL are shared with `laravel-x402`'s HTTP middleware (one knob across both transports); the cache prefix is MCP-namespaced so HTTP and JSON-RPC consumers can co-exist on a shared Redis without colliding.

| Key | Default | Effect |
|---|---|---|
| `x402.response_cache.cache_store` | `null` (Laravel default store) | PSR-16-bridged store name |
| `x402.response_cache.ttl` | `3600` | Idempotency window in seconds, and the time an agent has to finish a pending payment |
| `x402_mcp.response_cache.prefix` | `x402:idem:mcp:` | JSON-RPC cache-key prefix |

The store binding is via `laravel-x402`'s `LaravelPsr16Bridge` over Illuminate's cache repository — bind any PSR-16 backend (Redis, file, array). The TTL must comfortably exceed the nonce-store's TTL so a retry that arrives after the nonce expires still hits the response cache. Use a persistent store (Redis) in production; the array driver is process-local and only useful in tests.

## Stdio transport

Stdio MCP servers can also receive `_meta["x402/payment"]` because `_meta` is a JSON-RPC field, not an HTTP envelope. Paid tools work on stdio as well as HTTP.

## Operator commands

```bash
php artisan x402-mcp:list-tools "App\\Mcp\\Servers\\MyMcpServer"
```

Lists every tool, resource, and prompt on the given Server class with a `Type` column, marking gated entries with their amount, asset, network, and `payTo` (or `(default)` when not overridden). Free entries render as `(free)`. Mirrors `x402:list-routes` from `laravel-x402` for the JSON-RPC transport.

## Testing

`laravel-x402` ships a recording fake. Swap it in once at the top of a test and the bridge picks it up automatically:

```php
use X402\Laravel\Facades\X402;

$fake = X402::fake();

// Drive the MCP server however you normally would (HTTP, stdio, in-process).
$this->postJson('/mcp', $jsonRpcCall)->assertOk();

$fake->assertVerified('mcp://tool/fetch-premium-data');
$fake->assertSettled('mcp://tool/fetch-premium-data');
```

`PaymentSettled` / `PaymentRejected` events still fire through `DispatchingFacilitator`, so `Event::fake([PaymentSettled::class])` composes alongside.

## License

MIT.
