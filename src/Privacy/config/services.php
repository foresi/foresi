<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

use Foresi\Privacy\Application\Erasure\CountryRetention;
use Foresi\Privacy\Application\Erasure\Erasures;
use Foresi\Privacy\Application\Erasure\HistoryRedaction;
use Foresi\Privacy\Application\Erasure\Ledger\ErasureLedger;
use Foresi\Privacy\Application\Erasure\ReplayErasures;
use Foresi\Privacy\Application\Export\ExportGeneration;
use Foresi\Privacy\Application\Export\ExportStore;
use Foresi\Privacy\Application\Export\PurgeExpiredExports;
use Foresi\Privacy\Application\RequestReads;
use Foresi\Privacy\Application\RequestWrites;
use Foresi\Privacy\Application\SelfService\OwnUserRequests;
use Foresi\Privacy\Application\SelfService\RequestFiledNotice;
use Foresi\Privacy\Application\Sources;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Privacy\Contract\Retention;
use Foresi\Privacy\Contract\RetentionRules;
use Foresi\Privacy\Infrastructure\Doctrine\DoctrineHistoryRedaction;
use Foresi\Privacy\Infrastructure\Doctrine\DoctrinePersonalValues;
use Foresi\Privacy\Infrastructure\Doctrine\DoctrineRecordValues;
use Foresi\Privacy\Infrastructure\Export\ZipExportStore;
use Foresi\Privacy\Infrastructure\File\JsonlErasureLedger;
use Foresi\Privacy\Infrastructure\Mail\SystemRequestFiledNotice;
use Foresi\Privacy\Infrastructure\Messenger\GenerateExportHandler;
use Foresi\Shared\Contract\Privacy\PersonalDataSource;
use Foresi\Tests\Privacy\Fixtures\InMemoryErasureLedger;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/*
 * The services of the Privacy module, loaded by Foresi\Privacy\PrivacyBundle.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    // Integration code is registered by the kernel, only when its module is installed (ADR 0033).
    $services->load('Foresi\\Privacy\\', '../')
        ->exclude(['../config/', '../migrations/', '../templates/', '../translations/', '../Integration/', '../PrivacyBundle.php']);

    // The exports of requests, kept 7 days; never below public/. Back it up with the database.
    $container->parameters()->set('app.privacy_exports_dir', 'e2e' === $container->env()
        ? '%kernel.cache_dir%/privacy/exports'
        : '%kernel.share_dir%/privacy/exports');
    // The erasures that ran, applied again after a restore (ADR 0064); the nightly backup carries it.
    $container->parameters()->set('app.privacy_erasure_ledger', 'e2e' === $container->env()
        ? '%kernel.cache_dir%/privacy/erasures.jsonl'
        : '%kernel.share_dir%/privacy/erasures.jsonl');
    $services->alias(ErasureLedger::class, JsonlErasureLedger::class);
    // The owners hear by system mail of a request a person files from their profile.
    $services->alias(RequestFiledNotice::class, SystemRequestFiledNotice::class);

    // The source of every installed module that keeps data about people (ADR 0058).
    $services->set(Sources::class)->arg('$sources', tagged_iterator(PersonalDataSource::TAG));

    // The contract services the sources of other modules call from their Integration/Privacy/.
    $services->set(CountryRetention::class)->arg('$rules', tagged_iterator(RetentionRules::TAG));
    $services->alias(Retention::class, CountryRetention::class)->public();
    $services->alias(RecordValues::class, DoctrineRecordValues::class)->public();
    $services->alias(PersonalValues::class, DoctrinePersonalValues::class)->public();

    if ('test' === $container->env()) {
        // The tests drive the use cases directly.
        foreach ([RequestWrites::class, RequestReads::class, OwnUserRequests::class, Erasures::class, ReplayErasures::class, ExportGeneration::class, PurgeExpiredExports::class] as $service) {
            $services->set($service)->public();
        }
        $services->get(Sources::class)->public();
        // One ledger per kernel, so no test reads another's erasures.
        $services->set(InMemoryErasureLedger::class)->public();
        $services->alias(ErasureLedger::class, InMemoryErasureLedger::class)->public();
        $services->get(GenerateExportHandler::class)->public();
        $services->alias(ExportStore::class, ZipExportStore::class)->public();
        $services->alias(HistoryRedaction::class, DoctrineHistoryRedaction::class)->public();
        // A source only the tests have (tests/Privacy/Fixtures), so Privacy is tested without another module's.
        $services->set(Foresi\Tests\Privacy\Fixtures\FixtureLetterSource::class)->public();
        // Inside the test cache, one directory per ParaTest process (TEST_TOKEN): the tests clear
        // it before and after, and two of them side by side would clear each other's exports.
        $container->parameters()->set('app.privacy_exports_dir', '%kernel.cache_dir%/privacy-exports%env(default::TEST_TOKEN)%');
    }
};
