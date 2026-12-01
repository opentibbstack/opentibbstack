<?php

declare(strict_types=1);

use OpenTibbStack\Core\Core;
use OpenTibbStack\Ui\Ui;

it('resolves the core package through the autoloader', function (): void {
    expect(class_exists(Core::class))->toBeTrue()
        ->and((new ReflectionClass(Core::class))->getNamespaceName())->toBe('OpenTibbStack\Core');
});

it('resolves the ui package through the autoloader', function (): void {
    expect(class_exists(Ui::class))->toBeTrue()
        ->and((new ReflectionClass(Ui::class))->getNamespaceName())->toBe('OpenTibbStack\Ui');
});

it('loads both packages from the monorepo packages directory, not a stale copy', function (): void {
    $packages = realpath(__DIR__.'/../../../packages');

    expect($packages)->not->toBeFalse();

    foreach ([Core::class, Ui::class] as $class) {
        $file = (new ReflectionClass($class))->getFileName();

        expect($file)->not->toBeFalse()
            ->and(realpath($file))->toStartWith($packages);
    }
});
