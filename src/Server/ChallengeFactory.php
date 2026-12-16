<?php

declare(strict_types=1);

namespace X402\Laravel\Mcp\Server;

use Illuminate\Contracts\Config\Repository;
use RuntimeException;
use X402\Laravel\Mcp\Attributes\X402Price;
use X402\Laravel\Support\AssetRegistry;
use X402\Laravel\Support\ConfigReader;
use X402\Protocol\PaymentRequired;
use X402\Schemes\Evm\NetworkRegistry;
use X402\Support\PriceParser;

/**
 * Single-source builder for the `PaymentRequired` challenge served on a 402.
 * Lifts the asset / eip712 / decimals / recipient / timeout walk that used
 * to be duplicated across the three handler `buildChallenge` methods, so a
 * config-shape change (asset name swap, eip712 version bump) edits once.
 *
 * **Scope.** This factory does NOT prepend `mcp://tool/`, raw URI, or
 * `mcp://prompt/` — those are primitive-specific. Callers pass a
 * pre-formed `$resource` URI and `$description` sentence; the factory
 * reads config and emits the `PaymentRequired` envelope.
 */
final readonly class ChallengeFactory
{
    public function __construct(
        private Repository $config,
        private AssetRegistry $assets,
    ) {}

    public function build(X402Price $price, string $resource, string $description): PaymentRequired
    {
        $network = NetworkRegistry::toCaip2($price->network);
        $asset = $this->assets->forNetwork($price->asset, $network);
        $payTo = $price->payTo ?? ConfigReader::string($this->config, 'x402.recipient');

        if ($payTo === '') {
            throw new RuntimeException('x402.recipient is not configured. Set X402_RECIPIENT in your environment, or payTo on the price.');
        }

        return new PaymentRequired(
            scheme: 'exact',
            network: $network,
            amount: PriceParser::toAtomic($price->amount, $asset->decimals),
            asset: $asset->address,
            payTo: $payTo,
            maxTimeoutSeconds: ConfigReader::int($this->config, 'x402.max_timeout_seconds', 60),
            resource: $resource,
            description: $description,
            extra: [
                'name' => $asset->eip712Name,
                'version' => $asset->eip712Version,
            ],
        );
    }
}
