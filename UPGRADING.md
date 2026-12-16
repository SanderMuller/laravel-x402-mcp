# Upgrading

## From 0.4.x to 0.5.0

### New minimum versions

`laravel/mcp` `^1.2.1`, because older versions have known security advisories, and `sandermuller/laravel-x402` `^0.9.1`. If your app also uses `laravel-x402` directly, follow [its upgrade guide](https://github.com/SanderMuller/laravel-x402/blob/main/UPGRADING.md) too.

### The buyer is charged after the call succeeds

0.4 settled the payment before the tool, resource or prompt ran. 0.5 settles after it succeeds, and before the result goes out.

- A failed call is not charged, and its result has no receipt.
- The charge can still fail after your handler ran. Avoid work in a paid handler that you cannot undo.
- The payment must still be valid when the handler ends. Set `x402.max_timeout_seconds` higher than the longest run time.
- Stream notifications go out before the charge. Do not put paid content in them.

### The price decides the token

`#[X402Price(asset: 'USDC', network: 'polygon')]` now asks for USDC on Polygon. 0.4 always used the contract from `x402.asset`, by default USDC on Base.

A symbol that is not in `x402.asset` or `x402.assets` is now an error. Add your own tokens to `x402.assets`.

If you build `ChallengeFactory` yourself, pass the `AssetRegistry` of `laravel-x402` as the second argument, or use `app(ChallengeFactory::class)`.

### The signed amount must be the price

A payment for another amount than the price is refused, also when your facilitator would accept it. Check tests that sign with a fixed amount.

### Agents must send `extensions` back

Every 402 now has a random token in `extensions`. x402 v2 clients send it back with the payment. An agent that does not can still pay, but it gets the result only once.

### Not every unpaid answer has `accepts`

An agent that sees `accepts` can pay again by itself. These answers have `isError: true` and a `structuredContent.status` instead:

| `status` | Meaning | What the agent must do |
|---|---|---|
| `pending` | The transaction is sent but not confirmed, or the facilitator gave no answer | Send the same payment again, with the same arguments |
| `delivered` | The payment is settled and its result was sent | Nothing. The result cannot be sent again |
| `unknown` | The buyer may have been charged. `error` has the reason, such as `replay_attempt` | Check the payment on chain before it pays again |

In 0.4, a pending payment and a replay got a 402. Check code and tests that expect `accepts` there.

### Cached results

Results that 0.4 cached are not found after the upgrade, because the key has changed. An agent that lost its result just before your deploy cannot get it again.
