<?php

declare(strict_types=1);

use X402\Laravel\Mcp\Attributes\X402Price;
use X402\Laravel\Mcp\Server\ChallengeFactory;

it('offers the USDC contract of the network in the price', function (string $network, string $caip2, string $address, string $name): void {
    $offer = resolve(ChallengeFactory::class)->build(new X402Price('0.01', network: $network), 'mcp://tool/test', 'Test');

    expect($offer->network)->toBe($caip2)
        ->and($offer->asset)->toBe($address)
        ->and($offer->amount)->toBe('10000')
        ->and($offer->extra)->toBe(['name' => $name, 'version' => '2']);
})->with([
    'base' => ['base', 'eip155:8453', '0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913', 'USD Coin'],
    'base-sepolia' => ['base-sepolia', 'eip155:84532', '0x036CbD53842c5426634e7929541eC2318f3dCF7e', 'USDC'],
    'polygon as CAIP-2' => ['eip155:137', 'eip155:137', '0x3c499c542cEF5E3811e1192ce70d8cC03d5c3359', 'USD Coin'],
]);

it('offers the token in the price', function (): void {
    config()->set('x402.assets.TEST', [
        'address' => '0x00000000000000000000000000000000000000aa',
        'decimals' => 18,
        'eip712' => ['name' => 'Test Token', 'version' => '1'],
    ]);

    $offer = resolve(ChallengeFactory::class)->build(new X402Price('0.01', 'TEST'), 'mcp://tool/test', 'Test');

    expect($offer->asset)->toBe('0x00000000000000000000000000000000000000aa')
        ->and($offer->amount)->toBe('10000000000000000')
        ->and($offer->extra)->toBe(['name' => 'Test Token', 'version' => '1']);
});

it('refuses a token that is not in the config', function (): void {
    resolve(ChallengeFactory::class)->build(new X402Price('0.01', 'NOPE'), 'mcp://tool/test', 'Test');
})->throws(RuntimeException::class, 'Unknown x402 asset symbol "NOPE"');

it('refuses to build an offer that pays nobody', function (?string $recipient, ?string $payTo): void {
    config()->set('x402.recipient', $recipient);

    resolve(ChallengeFactory::class)->build(new X402Price('0.01', payTo: $payTo), 'mcp://tool/test', 'Test');
})->with([
    'no recipient' => [null, null],
    'empty recipient' => ['', null],
    'empty payTo on the price' => ['0x000000000000000000000000000000000000beef', ''],
])->throws(RuntimeException::class, 'x402.recipient is not configured.');

it('does not need a default recipient when the price has its own', function (): void {
    config()->set('x402.recipient');

    $offer = resolve(ChallengeFactory::class)->build(new X402Price('0.01', payTo: '0x00000000000000000000000000000000000000aa'), 'mcp://tool/test', 'Test');

    expect($offer->payTo)->toBe('0x00000000000000000000000000000000000000aa');
});
