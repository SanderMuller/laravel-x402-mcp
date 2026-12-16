<?php

declare(strict_types=1);

namespace X402\Laravel\Mcp\Server\Methods;

use Closure;
use Generator;
use Illuminate\Container\Container;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\Methods\Concerns\InteractsWithResponses;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use X402\Facilitator\FacilitatorClient;
use X402\Laravel\Mcp\Attributes\X402Price;
use X402\Laravel\Mcp\Server\Cache\CacheScope;
use X402\Laravel\Mcp\Server\Cache\PaidToolResponseCache;
use X402\Laravel\Mcp\Server\ChallengeFactory;
use X402\Laravel\Mcp\Server\Concerns\PaymentGate;
use X402\Protocol\PaymentRequired;
use X402\Replay\NonceStoreContract;

/**
 * Drop-in replacement for `Laravel\Mcp\Server\Methods\CallTool` that gates
 * tools annotated with `#[X402Price]` behind an x402 payment, conformant
 * with the x402 v2 MCP transport spec (`specs/transports-v2/mcp.md`).
 *
 * Wire format (v2 spec):
 *
 *   - Client → server: payment payload in `params._meta["x402/payment"]`
 *     (a full PaymentPayload envelope), NOT in any HTTP header. The HTTP
 *     `PAYMENT-SIGNATURE` header is HTTP-transport-only — MCP rides on
 *     JSON-RPC, payment travels at the JSON-RPC level.
 *
 *   - Server → client (payment required): tool result with
 *     `isError: true`, `structuredContent` carrying the PaymentRequired
 *     object, and `content[0].text` carrying the JSON-stringified version
 *     for clients that don't grok structuredContent.
 *
 *   - Server → client (settled): normal tool result with the receipt in
 *     `result._meta["x402/payment-response"]`.
 *
 * The MCP error code for "payment required" is the literal HTTP code 402
 * (per `MCP_PAYMENT_REQUIRED_CODE` in the TS reference), but we do not
 * emit a JSON-RPC error envelope for the payment-required case — we emit
 * a tool result with `isError: true`. JSON-RPC errors stay reserved for
 * actual protocol violations.
 *
 * **Idempotency note:** the nonce is claimed BEFORE the tool runs.
 * Concurrent attack requests with the same authorization are rejected
 * without hitting the facilitator. If the tool or the facilitator's settle
 * fails after the claim, the nonce is burned and the user must
 * regenerate.
 *
 * **Charge order:** like `X402ReadResource` and `X402GetPrompt`, this
 * handler settles after the tool succeeded and before the result goes out
 * (`PaymentGate::settleAfterSuccess`). A tool that throws, or that returns
 * an error, is not charged and its result carries no receipt.
 *
 * **Serializer:** `CallTool` leaves the response handling to
 * `Server\ToolInvoker`, so this class composes `InteractsWithResponses`
 * and declares the serializer itself.
 */
final class X402CallTool extends CallTool
{
    use InteractsWithResponses;
    use PaymentGate;

    public function __construct(
        private readonly FacilitatorClient $facilitator,
        private readonly NonceStoreContract $nonceStore,
        private readonly PaidToolResponseCache $responseCache,
        private readonly ChallengeFactory $challenges,
    ) {}

    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $tool = $this->resolveTool($request, $context);

        if (! $tool instanceof Tool) {
            return parent::handle($request, $context);
        }

        return $this->runPaymentGate(
            $request,
            $tool,
            scopeFor: fn (Tool $t): CacheScope => CacheScope::forToolCall($t->name(), $this->arguments($request)),
            runPrimitive: fn (Tool $t, Closure $settleAfter): Generator|JsonRpcResponse => $this->runTool($request, $t, $settleAfter),
            buildChallenge: fn (X402Price $p, Tool $t): PaymentRequired => $this->challenges->build(
                $p,
                'mcp://tool/' . $t->name(),
                $p->asset . ' payment for MCP tool ' . $t->name(),
            ),
            priceAbsentPassthrough: fn (): Generator|JsonRpcResponse => parent::handle($request, $context),
        );
    }

    /**
     * Mirrors the tool-result serializer of `Server\ToolInvoker`, which the
     * parent does not expose.
     *
     * @return callable(ResponseFactory): array<string, mixed>
     */
    protected function serializable(Tool $tool): callable
    {
        return fn (ResponseFactory $factory): array => $factory->mergeStructuredContent(
            $factory->mergeMeta([
                'content' => $factory->responses()->map(fn (Response $response): array => $response->content()->toTool($tool))->all(),
                'isError' => $factory->responses()->contains(fn (Response $response): bool => $response->isError()),
            ])
        );
    }

    /**
     * @return array<int|string, mixed>
     */
    private function arguments(JsonRpcRequest $request): array
    {
        // Pass the raw decoded array — including any integer keys produced
        // by `json_decode` from numeric-string JSON keys (`{"1":"a"}` →
        // `[1 => "a"]`). Filtering to string keys would alias distinct
        // numeric-keyed bags into the same hash and let a settled call
        // satisfy a retry against a different argument bag.
        $argsRaw = $request->params['arguments'] ?? [];

        return is_array($argsRaw) ? $argsRaw : [];
    }

    /**
     * @param  Closure(callable(ResponseFactory): array<string, mixed>): (callable(ResponseFactory): array<string, mixed>)  $settleAfter
     * @return Generator<mixed, JsonRpcResponse>|JsonRpcResponse
     */
    private function runTool(JsonRpcRequest $request, Tool $tool, Closure $settleAfter): Generator|JsonRpcResponse
    {
        $response = $this->runHandler(fn (): mixed => Container::getInstance()->call([$tool, 'handle']));
        $serializable = $settleAfter($this->serializable($tool));

        if (is_iterable($response)) {
            /** @var iterable<Response|ResponseFactory|string> $response */
            return $this->toJsonRpcStreamedResponse($request, $response, $serializable);
        }

        if ($response instanceof ResponseFactory) {
            $factory = $response;
        } elseif ($response instanceof Response) {
            $factory = new ResponseFactory($response);
        } else {
            // Unexpected return type from $tool->handle() — produce an
            // error result so we never leak `mixed` into the wire.
            $factory = new ResponseFactory(Response::error('Tool returned unexpected response type.'));
        }

        return $this->toJsonRpcResponse($request, $factory, $serializable);
    }

    private function resolveTool(JsonRpcRequest $request, ServerContext $context): ?Tool
    {
        $name = $request->params['name'] ?? null;
        if (! is_string($name)) {
            return null;
        }

        return $context->tools()->first(static fn (Tool $t): bool => $t->name() === $name);
    }
}
