<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

use Foresi\ReceivedDocuments\Application\DeleteReceivedDocumentDraft;
use Foresi\ReceivedDocuments\Application\EditReceivedDocument;
use Foresi\ReceivedDocuments\Application\Mail\MailFilingQueue;
use Foresi\ReceivedDocuments\Application\Mail\MailIntakes;
use Foresi\ReceivedDocuments\Application\Query\ReceivedDocumentDetails;
use Foresi\ReceivedDocuments\Application\Query\ReceivedDocumentHistory;
use Foresi\ReceivedDocuments\Application\Query\SupplierChoices;
use Foresi\ReceivedDocuments\Application\Reading\AcceptReadValues;
use Foresi\ReceivedDocuments\Application\Reading\ReadDocument;
use Foresi\ReceivedDocuments\Application\RecordReceivedDocument;
use Foresi\ReceivedDocuments\Application\RestoreReceivedDocument;
use Foresi\ReceivedDocuments\Contract\Reading\DocumentReader;
use Foresi\ReceivedDocuments\Infrastructure\Doctrine\DoctrineMailIntakes;
use Foresi\ReceivedDocuments\Infrastructure\Messenger\MessengerMailFilingQueue;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/*
 * The services of the Purchasing module, loaded by Foresi\ReceivedDocuments\ReceivedDocumentsBundle.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    // Integration code is registered by the kernel, only when its module is installed (ADR 0033).
    $services->load('Foresi\\ReceivedDocuments\\', '../')
        ->exclude(['../config/', '../Integration/', '../migrations/', '../ReceivedDocumentsBundle.php']);

    // Readers of received documents plug in from any module (Country, an optional one) through
    // this tag, in reader order by tag priority (set per reader).
    $builder->registerForAutoconfiguration(DocumentReader::class)->addTag(DocumentReader::TAG);
    $services->set(ReadDocument::class)->arg('$readers', tagged_iterator(DocumentReader::TAG));

    $services->alias(MailIntakes::class, DoctrineMailIntakes::class);
    $services->alias(MailFilingQueue::class, MessengerMailFilingQueue::class);

    if ('test' === $container->env()) {
        // Only the screens use them, so without Ui the container drops them; the tests use them directly.
        foreach ([EditReceivedDocument::class, RestoreReceivedDocument::class, ReceivedDocumentDetails::class, SupplierChoices::class, DeleteReceivedDocumentDraft::class, ReceivedDocumentHistory::class, AcceptReadValues::class] as $service) {
            $services->set($service)->public();
        }
    }
    if ('e2e' === $container->env()) {
        // Public handles for tests/e2e/seed.php.
        $services->alias('e2e.record_received_document', RecordReceivedDocument::class)->public();
    }
};
