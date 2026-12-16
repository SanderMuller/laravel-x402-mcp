<?php

declare(strict_types=1);

namespace X402\Laravel\Mcp\Server\Concerns;

use Closure;
use Generator;
use Illuminate\Support\Facades\Date;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Primitive;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use Throwable;
use X402\Errors\ErrorReason;
use X402\Exceptions\InvalidPaymentException;
use X402\Extensions\RetryToken;
use X402\Facilitator\SettleResult;
use X402\Laravel\Mcp\Attributes\X402Price;
use X402\Laravel\Mcp\Server\Cache\CacheScope;
use X402\Protocol\PaymentRequired;
use X402\Protocol\PaymentResponse;
use X402\Protocol\PaymentSignature;
use X402\Protocol\ResourceInfo;
use X402\Schemes\Evm\ExactScheme;
use X402\Support\JsonReader;

/**
 * Shared payment-flow primitives used by all three method handlers
 * (`X402CallTool`, `X402ReadResource`, `X402GetPrompt`).
 *
 * **Why a trait, not a base class.** Each handler extends a different
 * `laravel/mcp` parent (`CallTool`, `ReadResource`, `GetPrompt`); a
 * shared base can't sit between them and the parent. A trait composes
 * with the existing inheritance chain and lets each handler keep its
 * primitive-specific bits (challenge URI synthesis, handler dispatch).
 *
 * **Required host shape.** Hosts using this trait must declare:
 *
 *   - `private readonly \X402\Replay\NonceStoreContract $nonceStore`
 *     — for `guardReplay`.
 *   - `private readonly \X402\Laravel\Mcp\Server\Cache\PaidToolResponseCache $responseCache`
 *     — for the cache lookup + store inside `runPaymentGate`.
 *
 * The trait reaches into `$this->nonceStore` / `$this->responseCache`
 * directly (PHP traits can't statically enforce constructor properties,
 * but the call sites are short and the contracts are one line). All
 * three handlers already match.
 */
trait PaymentGate
{
    private const string META_REQUEST_KEY = 'x402/payment';

    private const string META_RESPONSE_KEY = 'x402/payment-response';

    /**
     * The agent chooses how long its payment stays valid. Caches do not keep
     * every lifetime: memcached reads more than 30 days as a date in 1970, so
     * the nonce would be forgotten at once. `PaymentEnforcer` has the same
     * limit for HTTP routes.
     */
    private const int MAX_NONCE_TTL_SECONDS = 30 * 86400;

    /**
     * Set when the payment of the current call settled. Only a settled
     * answer may enter the idempotency cache, and the payload alone does not
     * show it: `ReadResource` / `GetPrompt` serializers emit no `isError`
     * key for a failed handler.
     */
    private bool $isSettled = false;

    /**
     * Template method shared by all three handlers. Owns the post-resolve
     * gate: cache lookup → shape-verify → guardReplay → verify → run →
     * settle → cache store. Settlement itself is in `settle`.
     *
     * Order is load-bearing:
     *   1. **Cache lookup precedes `guardReplay`.** A legitimate retry of a
     *      previously settled call must hit the cache before the nonce
     *      store rejects the duplicate authorization. It skips the other
     *      checks too: the payment passed them before, and can have expired
     *      since.
     *   2. **The handler runs before `settle`.** A failed call is not
     *      charged, and an unpaid answer does not leave the server.
     *   3. **Cache store skips `Generator` results and unsettled calls.**
     *      Streamed responses have no atomic snapshot; a failed call
     *      deserves a fresh handler run. For a payment without a `RetryToken`
     *      it stores a notice without the answer: everybody can read the rest
     *      of that payment on chain.
     *   4. **Snapshot shape is `['result' => $resultPayload]`**, plus the
     *      last known receipt under `settlement` for a payment that was
     *      pending. That receipt is empty when the facilitator gave no
     *      answer. `PaidToolResponseCache::isValidSnapshot` rejects
     *      anything without a result.
     *
     * Target resolution stays in the handler — only `X402CallTool` has a
     * null-target fallback path; resource and prompt handlers throw
     * before ever calling this method, so the template only handles
     * the **price-not-present** passthrough.
     *
     * @template TPrimitive of Primitive
     * @param  TPrimitive                                                                                $target
     * @param  Closure(TPrimitive): CacheScope                                                           $scopeFor
     * @param  Closure(TPrimitive, Closure(callable(ResponseFactory): array<string, mixed>): (callable(ResponseFactory): array<string, mixed>)): (Generator<mixed, JsonRpcResponse>|JsonRpcResponse) $runPrimitive
     * @param  Closure(X402Price, TPrimitive): PaymentRequired                                           $buildChallenge
     * @param  Closure(): (Generator<mixed, JsonRpcResponse>|JsonRpcResponse)                            $priceAbsentPassthrough
     * @return Generator<mixed, JsonRpcResponse>|JsonRpcResponse
     */
    private function runPaymentGate(
        JsonRpcRequest $request,
        Primitive $target,
        Closure $scopeFor,
        Closure $runPrimitive,
        Closure $buildChallenge,
        Closure $priceAbsentPassthrough,
    ): Generator|JsonRpcResponse {
        $price = X402Price::resolveFor($target);

        if (! $price instanceof X402Price) {
            return $priceAbsentPassthrough();
        }

        // Reset per invocation: handlers are resolved fresh per JSON-RPC
        // message in production, but a reused instance must not carry a
        // previous call's settlement into this one's cache decision.
        $this->isSettled = false;

        $challenge = $buildChallenge($price, $target);
        $paymentMeta = $this->readPaymentMeta($request);

        if ($paymentMeta === null) {
            return $this->paymentRequiredResult($request, $challenge, 'Payment required.');
        }

        try {
            $signature = PaymentSignature::fromArray($paymentMeta);
        } catch (InvalidPaymentException $invalidPaymentException) {
            return $this->paymentRequiredResult(
                $request,
                $challenge,
                $invalidPaymentException->getMessage(),
                $invalidPaymentException->reason?->value,
            );
        }

        $scope = $scopeFor($target);
        $cached = $this->responseCache->lookup($scope, $signature);

        if ($cached !== null) {
            return isset($cached['settlement'])
                ? $this->resumePending($request, $cached, $scope, $signature, $challenge)
                : JsonRpcResponse::result($request->id, JsonReader::arrayOrEmpty($cached, 'result'));
        }

        try {
            $this->guardOffer($signature, $challenge);
            new ExactScheme()->verifyShape($signature, $challenge);
            $this->guardReplay($signature, $challenge);
        } catch (InvalidPaymentException $invalidPaymentException) {
            if ($invalidPaymentException->reason === ErrorReason::ReplayAttempt) {
                return JsonRpcResponse::result($request->id, ($this->paymentRequiredSerializable())(
                    $this->chargeUnknownFactory(ErrorReason::ReplayAttempt->value, $signature),
                ));
            }

            return $this->paymentRequiredResult(
                $request,
                $challenge,
                $invalidPaymentException->getMessage(),
                $invalidPaymentException->reason?->value,
            );
        }

        $verify = $this->facilitator->verify(RetryToken::strip($signature), $challenge);
        if (! $verify->isValid) {
            return $this->paymentRequiredResult(
                $request,
                $challenge,
                $verify->invalidReason ?? ErrorReason::UnexpectedVerifyError->value,
            );
        }

        $response = $runPrimitive(
            $target,
            fn (callable $serializable): callable => $this->settleAfterSuccess($serializable, $scope, $signature, $challenge),
        );

        if ($response instanceof Generator) {
            return $this->endStreamOnFailure($request, $response);
        }

        $resultPayload = JsonReader::arrayOrEmpty($response->toArray(), 'result');

        if ($this->isSettled) {
            $this->responseCache->store($scope, $signature, RetryToken::from($signature) === null
                ? $this->deliveredSnapshot($resultPayload)
                : ['result' => $resultPayload]);
        }

        return $response;
    }

    /**
     * Wrap a primitive's serializer so the payment settles between a
     * successful answer and its delivery. An error answer stays as it is and
     * is not charged.
     *
     * One wrapper serves both paths: `toJsonRpcResponse` calls the serializer
     * once, and `toJsonRpcStreamedResponse` calls it once, for the terminal
     * frame, after the handler's last response.
     *
     * @param  callable(ResponseFactory): array<string, mixed>  $serializable
     * @return callable(ResponseFactory): array<string, mixed>
     */
    private function settleAfterSuccess(
        callable $serializable,
        CacheScope $scope,
        PaymentSignature $signature,
        PaymentRequired $challenge,
    ): callable {
        return function (ResponseFactory $factory) use ($serializable, $scope, $signature, $challenge): array {
            $result = $serializable($factory);

            if ($factory->responses()->contains(static fn (Response $response): bool => $response->isError())) {
                return $result;
            }

            // The transport cannot send an answer that does not encode, so
            // let it throw here, before the charge.
            json_encode($result, JSON_THROW_ON_ERROR);

            return $this->settle($result, $scope, $signature, $challenge);
        };
    }

    /**
     * Settle, and return the result for the agent: the answer with a receipt,
     * or an envelope without the answer, so unpaid content does not go out.
     *
     * @param  array<string, mixed>  $result  The answer of the handler.
     * @param  SettleResult|null  $earlier  Set when the agent sent a pending payment again.
     * @param  bool  $isAnswerLost  Whether an earlier attempt got no answer, so the buyer may have been charged by it.
     * @return array<string, mixed>
     */
    private function settle(
        array $result,
        CacheScope $scope,
        PaymentSignature $signature,
        PaymentRequired $challenge,
        ?SettleResult $earlier = null,
        bool $isAnswerLost = false,
    ): array {
        try {
            $settle = $this->facilitator->settle(RetryToken::strip($signature), $challenge);
        } catch (Throwable $throwable) {
            report($throwable);

            return $this->awaitSettlement($result, $scope, $signature, $earlier);
        }

        // A facilitator can refuse the second attempt, for example because the
        // nonce is used. The transaction of the first one can still confirm.
        if ($earlier instanceof SettleResult && ! $settle->concludes($earlier)) {
            $settle = $earlier;
        }

        if ($settle->isPending()) {
            return $this->awaitSettlement($result, $scope, $signature, $settle);
        }

        if (! $settle->success) {
            $reason = $settle->errorReason ?? ErrorReason::UnexpectedSettleError->value;

            return ($this->paymentRequiredSerializable())($isAnswerLost || $settle->mayHaveCharged()
                ? $this->chargeUnknownFactory($reason, $signature, $settle->transaction)
                : $this->paymentRequiredFactory($challenge, $reason));
        }

        $this->isSettled = true;

        $meta = $result['_meta'] ?? [];

        return [
            ...$result,
            '_meta' => [
                ...(is_array($meta) ? $meta : []),
                self::META_RESPONSE_KEY => $this->buildReceipt($settle),
            ],
        ];
    }

    /**
     * Keep the answer, and ask the agent to send the same payment again.
     *
     * @param  array<string, mixed>  $result  The answer of the handler.
     * @param  SettleResult|null  $pending  Null when the facilitator gave no answer, so no transaction is known.
     * @return array<string, mixed>
     */
    private function awaitSettlement(array $result, CacheScope $scope, PaymentSignature $signature, ?SettleResult $pending): array
    {
        $receipt = $pending instanceof SettleResult ? $this->pendingReceipt($pending) : [];
        $this->responseCache->store($scope, $signature, ['result' => $result, 'settlement' => $receipt]);

        return ($this->paymentRequiredSerializable())($this->pendingFactory($receipt));
    }

    /**
     * The agent sent a payment again whose outcome was open. Deliver the answer
     * of the first call once the payment is settled. The handler does not run
     * again: it could fail now, after the charge.
     *
     * @param  array<string, mixed>  $snapshot
     */
    private function resumePending(
        JsonRpcRequest $request,
        array $snapshot,
        CacheScope $scope,
        PaymentSignature $signature,
        PaymentRequired $challenge,
    ): JsonRpcResponse {
        $receipt = JsonReader::arrayOrEmpty($snapshot, 'settlement');
        $tracker = JsonReader::stringOrNull($receipt, 'tracker') ?? '';

        $earlier = $tracker === '' ? null : SettleResult::pending(
            tracker: $tracker,
            network: JsonReader::stringOrNull($receipt, 'network') ?? '',
            payer: JsonReader::stringOrNull($receipt, 'payer') ?? '',
            transaction: JsonReader::stringOrNull($receipt, 'transaction') ?? '',
        );

        $result = $this->settle(
            JsonReader::arrayOrEmpty($snapshot, 'result'),
            $scope,
            $signature,
            $challenge,
            $earlier,
            isAnswerLost: ! $earlier instanceof SettleResult,
        );

        if ($this->isSettled) {
            $this->responseCache->store($scope, $signature, RetryToken::from($signature) === null
                ? $this->deliveredSnapshot($result)
                : ['result' => $result]);
        }

        return JsonRpcResponse::result($request->id, $result);
    }

    /**
     * What a payment without a `RetryToken` gets after its answer went out.
     * Without this, the buyer would get a 402 and pay a second time.
     *
     * @param  array<string, mixed>  $result  The answer with its receipt.
     * @return array<string, mixed>
     */
    private function deliveredSnapshot(array $result): array
    {
        $receipt = JsonReader::arrayOrEmpty(JsonReader::arrayOrEmpty($result, '_meta'), self::META_RESPONSE_KEY);

        return [
            'result' => ($this->paymentRequiredSerializable())($this->noticeFactory([
                'status' => 'delivered',
                'message' => 'The payment is settled and its result is already sent. A result can be sent again only for a payment that has the `extensions` of its 402.',
                ...array_intersect_key($receipt, ['transaction' => true]),
            ], $receipt)),
        ];
    }

    /**
     * Once a stream has started, the server no longer turns an exception into
     * an answer. The answer is encoded inside the stream, so one that does not
     * encode would end it without a terminal frame.
     *
     * @param  Generator<mixed, JsonRpcResponse>  $frames
     * @return Generator<mixed, JsonRpcResponse>
     */
    private function endStreamOnFailure(JsonRpcRequest $request, Generator $frames): Generator
    {
        try {
            yield from $frames;
        } catch (Throwable $throwable) {
            yield JsonRpcResponse::error($request->id, -32603, $this->toErrorMessage($throwable));
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readPaymentMeta(JsonRpcRequest $request): ?array
    {
        $meta = $request->params['_meta'] ?? null;
        if (! is_array($meta)) {
            return null;
        }

        $payment = $meta[self::META_REQUEST_KEY] ?? null;
        if (! is_array($payment)) {
            return null;
        }

        // Narrow to string-keyed entries to feed `PaymentSignature::fromArray`.
        // Runtime guarantee from `json_decode($s, true)` on an object input,
        // but PHPStan can't infer it from `mixed`.
        $out = [];
        foreach ($payment as $k => $v) {
            if (is_string($k)) {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /**
     * A payment says which offer it accepts. The facilitator gets our offer, so
     * do not depend on it to notice that the agent accepted another one.
     * `PaymentEnforcer` has the same check for HTTP routes.
     */
    private function guardOffer(PaymentSignature $signature, PaymentRequired $offer): void
    {
        $accepted = $signature->accepted;

        if (! $accepted instanceof PaymentRequired) {
            return;
        }

        $isSameOffer = $accepted->amount === $offer->amount
            && strcasecmp($accepted->asset, $offer->asset) === 0
            && strcasecmp($accepted->payTo, $offer->payTo) === 0;

        if (! $isSameOffer) {
            throw InvalidPaymentException::with(
                ErrorReason::InvalidPaymentRequirements,
                'The accepted offer is not an offer for this call: the amount, asset or payTo is different.',
            );
        }
    }

    /**
     * Claim the payment's nonce against the shared store. Throws
     * `InvalidPaymentException(ReplayAttempt)` on a duplicate, and
     * `InvalidPaymentException(InvalidPayload)` when the payment stays valid
     * for longer than the store can remember the nonce.
     *
     * Reads `from` / `nonce` / `validBefore` via
     * `$signature->authorization()` — the upstream `php-x402` 0.4
     * helper that hoists the EIP-3009 authorization-tuple extraction
     * out of inline `JsonReader` walks.
     */
    private function guardReplay(PaymentSignature $signature, PaymentRequired $offer): void
    {
        $auth = $signature->authorization();

        if ($auth === null) {
            // Missing / empty `from` or `nonce` — `verifyShape` will have
            // already rejected this for the EVM exact scheme; keep this
            // as a defensive guard for future schemes that defer to
            // authorization().
            return;
        }

        $ttl = max(60, $auth['validBefore'] - Date::now()->getTimestamp() + 30);

        // A host that offers a longer timeout gets it. The hour is for buyers
        // whose clock is ahead.
        if ($ttl > max(self::MAX_NONCE_TTL_SECONDS, $offer->maxTimeoutSeconds + 3600)) {
            throw InvalidPaymentException::with(
                ErrorReason::InvalidPayload,
                'The payment stays valid for too long. Sign it for the maxTimeoutSeconds of the offer.',
            );
        }

        if (! $this->nonceStore->claim($signature->network, $auth['from'], $auth['nonce'], $ttl)) {
            throw InvalidPaymentException::with(
                ErrorReason::ReplayAttempt,
                'Nonce already used (replay attempt).',
            );
        }
    }

    /**
     * @return array{success: true, transaction: string, network: string, payer: string}
     */
    private function buildReceipt(SettleResult $settle): array
    {
        return [
            'success' => true,
            'transaction' => $settle->transaction,
            'network' => $settle->network,
            'payer' => $settle->payer,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pendingReceipt(SettleResult $settle): array
    {
        return new PaymentResponse(
            success: false,
            transaction: $settle->transaction,
            network: $settle->network,
            payer: $settle->payer,
            tracker: $settle->tracker,
            errorReason: $settle->errorReason,
        )->toArray();
    }

    /**
     * @param  array<string, mixed>  $receipt  Empty when the facilitator gave no answer.
     */
    private function pendingFactory(array $receipt): ResponseFactory
    {
        return $this->noticeFactory([
            'status' => 'pending',
            'message' => sprintf(
                '%s Send the same payment again to get the result. Do not sign a new one.',
                $receipt === [] ? 'It is not known yet whether the payment went through.' : 'The payment is sent but not confirmed yet.',
            ),
            ...array_intersect_key($receipt, ['tracker' => true, 'transaction' => true]),
        ], $receipt);
    }

    /**
     * The server accepted this payment before and no longer knows how it
     * ended, or its settlement failed in a way that can still charge the
     * buyer: somebody can copy a payment from its transaction and submit it
     * first.
     */
    private function chargeUnknownFactory(string $reason, PaymentSignature $signature, string $transaction = ''): ResponseFactory
    {
        $auth = $signature->authorization();

        return $this->noticeFactory([
            'status' => 'unknown',
            'error' => $reason,
            'message' => sprintf(
                'The payment may have been charged. Payer %s, nonce %s: check on chain before you pay again.',
                $auth['from'] ?? 'unknown',
                $auth['nonce'] ?? 'unknown',
            ),
            ...($transaction === '' ? [] : ['transaction' => $transaction]),
        ]);
    }

    /**
     * An answer without the content that must not look like a 402: a client
     * answers `accepts` with a new payment, and the buyer would pay twice.
     * `isError` keeps clients from reading it as the output of the tool.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $receipt
     */
    private function noticeFactory(array $payload, array $receipt = []): ResponseFactory
    {
        $factory = new ResponseFactory(Response::error(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)))
            ->withStructuredContent($payload);

        return $receipt === [] ? $factory : $factory->withMeta(self::META_RESPONSE_KEY, $receipt);
    }

    private function paymentRequiredResult(
        JsonRpcRequest $request,
        PaymentRequired $challenge,
        string $reason,
        ?string $errorReason = null,
    ): JsonRpcResponse {
        return $this->toJsonRpcResponse(
            $request,
            $this->paymentRequiredFactory($challenge, $reason, $errorReason),
            $this->paymentRequiredSerializable(),
        );
    }

    /**
     * Spec v2 §5.1: PaymentRequired body fields are
     * `{x402Version, resource, accepts, error?, extensions?}`. The
     * `errorReason` canonical enum lives on /verify and /settle response
     * shapes ONLY — putting it on the body here would be non-conformant.
     * Fold the canonical reason into the human-readable `error` field.
     *
     * Spec mandates BOTH structuredContent (for x402-aware clients) AND
     * content[0].text (JSON-stringified, for clients that haven't adopted
     * structuredContent yet). `Response::error` sets isError: true.
     *
     * Serialize it with `paymentRequiredSerializable`, so the 402 envelope shape is
     * identical across all three handlers (Tool, Resource, Prompt) —
     * the parent serializers for `ReadResource` and `GetPrompt` produce
     * `{contents: [...]}` and `{description, messages}` and would silently
     * drop `isError` / `structuredContent`.
     */
    private function paymentRequiredFactory(
        PaymentRequired $challenge,
        string $reason,
        ?string $errorReason = null,
    ): ResponseFactory {
        $errorText = $errorReason !== null
            ? sprintf('%s (%s)', $reason, $errorReason)
            : $reason;

        $payload = [
            'x402Version' => 2,
            'error' => $errorText,
            'accepts' => [$challenge->toArrayV2()],
            'extensions' => RetryToken::challengeExtension(),
        ];

        $resourceInfo = $challenge->resourceInfo();
        if ($resourceInfo instanceof ResourceInfo) {
            $payload['resource'] = $resourceInfo->toArray();
        }

        $textBody = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return new ResponseFactory(Response::error($textBody))
            ->withStructuredContent($payload);
    }

    /**
     * Run a primitive's handler and turn a failure into a `Response::error`,
     * which `settleAfterSuccess` does not charge. `JsonRpcException` passes: it
     * is a handler-authored protocol error that must surface as a JSON-RPC
     * error envelope. It ends the call before settlement.
     *
     * A streaming handler needs no such catch: `toJsonRpcStreamedResponse`
     * turns an exception into an error `Response` for the terminal frame.
     *
     * @param  Closure(): mixed  $invoke
     */
    private function runHandler(Closure $invoke): mixed
    {
        try {
            return $invoke();
        } catch (JsonRpcException $jsonRpcException) {
            throw $jsonRpcException;
        } catch (Throwable $throwable) {
            return $this->toErrorResponse($throwable);
        }
    }

    /**
     * Serializable callback for the 402 challenge envelope and the pending
     * answer. Emits
     * `{isError, structuredContent, content[0].text}` regardless of
     * which primitive (Tool / Resource / Prompt) was invoked, so
     * agents see the same error shape across all three gated methods.
     *
     * **Why a custom serializable.** The parent serializables for
     * `ReadResource` and `GetPrompt` produce `{contents: [...]}` and
     * `{description, messages}` respectively — neither surfaces
     * `isError` or `structuredContent` from the factory, so reusing
     * them would silently drop the 402 envelope. `CallTool`'s parent
     * serializable does surface those fields, but using the custom
     * one here keeps the wire format identical across all three
     * handlers (and matches what the spec mandates).
     *
     * @return callable(ResponseFactory): array<string, mixed>
     */
    private function paymentRequiredSerializable(): callable
    {
        return static fn (ResponseFactory $factory): array => $factory->mergeStructuredContent(
            $factory->mergeMeta([
                'content' => $factory->responses()->map(static fn (Response $response): array => [
                    'type' => 'text',
                    'text' => (string) $response->content(),
                ])->all(),
                'isError' => $factory->responses()->contains(static fn (Response $response): bool => $response->isError()),
            ])
        );
    }
}
