<?php declare(strict_types=1);

use SanderMuller\PhpstanPreset\Preset;

return Preset::package()
    ->withIgnoredError(identifier: 'method.notFound', paths: ['tests/'])
    ->withIgnoredError(identifier: 'method.nonObject', paths: ['tests/'])
    // JSON-RPC response toArray() returns mixed-keyed; tests assert on
    // nested error fields where the shape is known by inspection.
    ->withIgnoredError(identifier: 'offsetAccess.nonOffsetAccessible', paths: ['tests/'])
    // Laravel\Mcp\Response::json() is marked @internal but is the
    // canonical Tool return helper.
    ->withIgnoredError(identifier: 'staticMethod.internal', paths: ['tests/*', 'workbench/*'])
    // X402CallTool replicates parent CallTool's `Container::call([$tool, 'handle'])`
    // — PHPStan strict-rules wants a Closure shape, but the array form is what the
    // parent uses and what laravel/mcp's container autowires.
    ->withIgnoredError(identifier: 'argument.type', paths: ['src/Server/Methods/X402CallTool.php'])
    // CursorPaginator's $items param is Collection<int, mixed>, the trait's
    // advertisePrices() takes Collection<int, Primitive>, and each list
    // handler passes Collection<int, Tool|Resource|Prompt>. PHP generics
    // are invariant in both directions — the laravel/mcp parent List
    // handlers have the same call shape. Same interop-noise exemption as
    // X402CallTool above.
    ->withIgnoredError(identifier: 'argument.type', paths: ['src/Server/Concerns/AdvertisesX402Price.php'])
    ->withIgnoredError(identifier: 'argument.type', paths: ['src/Server/Methods/X402ListTools.php', 'src/Server/Methods/X402ListResources.php', 'src/Server/Methods/X402ListPrompts.php'])
    // The helpers share one file so that Pest can load them for any subset of tests.
    ->withIgnoredError(identifier: 'symplify.multipleClassLikeInFile', paths: ['tests/Support/X402TestHelpers.php'])
    // laravel/mcp 1.4 moved this method to ResourceInvoker. The call is live on
    // 1.2 and 1.3 only.
    ->withIgnoredError(identifier: 'method.notFound', message: '#^Call to an undefined method X402\\\\Laravel\\\\Mcp\\\\Server\\\\Methods\\\\X402ReadResource\\:\\:invokeResource\\(\\)\\.$#', paths: ['src/Server/Methods/X402ReadResource.php'], reportUnmatched: false)
    // laravel/mcp 1.0 widened `Server::$tools` to allow ToolSearch groups
    // (`array<int|string, Tool|class-string<Tool>|array<...>>`). Test
    // servers declare the narrow list shape, which is correct for every
    // supported minor but not *identical* to the 1.0 parent PHPDoc.
    ->withIgnoredError(identifier: 'property.phpDocType', paths: ['tests/*', 'workbench/*'], reportUnmatched: false)
    ->build();
