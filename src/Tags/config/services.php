<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

use Foresi\Tags\Application\PurgeTrashedTags;
use Foresi\Tags\Application\RecordTags;
use Foresi\Tags\Application\TagReads;
use Foresi\Tags\Application\TagsStore;
use Foresi\Tags\Application\TagTargets;
use Foresi\Tags\Application\TagWrites;
use Foresi\Tags\Contract\Tags;
use Foresi\Tags\Contract\TagTarget;
use Foresi\Tags\Infrastructure\Doctrine\DoctrineTagsStore;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/*
 * The services of the Tags module, loaded by Foresi\Tags\TagsBundle.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->load('Foresi\\Tags\\', '../')
        ->exclude(['../config/', '../Integration/', '../migrations/', '../templates/', '../translations/', '../TagsBundle.php']);

    $services->alias(TagsStore::class, DoctrineTagsStore::class);
    $services->set(TagTargets::class)->arg('$targets', tagged_iterator(TagTarget::TAG));
    // The contract service other modules call from their Integration/Tags/.
    $services->alias(Tags::class, RecordTags::class)->public();

    if ('test' === $container->env()) {
        // The tests drive the use cases directly.
        foreach ([TagWrites::class, TagReads::class, PurgeTrashedTags::class] as $service) {
            $services->set($service)->public();
        }
        $services->alias(TagsStore::class, DoctrineTagsStore::class)->public();
        // A record kind only the tests have (tests/Tags/Fixtures), so Tags is tested without another module.
        $services->set(Foresi\Tests\Tags\Fixtures\FixtureTagTarget::class)->public();
    }

    if ('e2e' === $container->env()) {
        // A public handle for tests/e2e/seed.php.
        $services->alias('e2e.tag_writes', TagWrites::class)->public();
    }
};
