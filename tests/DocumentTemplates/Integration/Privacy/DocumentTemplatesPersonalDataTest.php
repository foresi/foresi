<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\DocumentTemplates\Integration\Privacy;

use Foresi\Attachment\Application\AttachmentFiles;
use Foresi\Attachment\Application\Attachments;
use Foresi\Attachment\Domain\Attachment;
use Foresi\DocumentTemplates\Application\Api\AddSignerInput;
use Foresi\DocumentTemplates\Application\Api\AttachSignedCopyInput;
use Foresi\DocumentTemplates\Application\Api\CreateDocumentInput;
use Foresi\DocumentTemplates\Application\Api\GenerateDocumentInput;
use Foresi\DocumentTemplates\Domain\Document;
use Foresi\DocumentTemplates\Domain\DocumentLink;
use Foresi\DocumentTemplates\Domain\Signer;
use Foresi\DocumentTemplates\Integration\Privacy\DocumentTemplatesPersonalData;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Domain\Id;
use Foresi\Tests\DocumentTemplates\Support\DocumentsTestCase;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;

/**
 * The documents a person's request finds: linked to their contact, signed by
 * them, created by their user, or mentioning them in the title or the
 * filled-in values, with their PDFs; and the person's own signers.
 */
final class DocumentTemplatesPersonalDataTest extends DocumentsTestCase
{
    private string $janaId;
    private string $namesakeId;
    private Membership $janaUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->janaId = Id::generate();
        $this->contacts->add($this->janaId, 'Jana Nováková');
        $this->namesakeId = Id::generate();
        $this->contacts->add($this->namesakeId, 'Jana Nováková');
        $this->janaUser = $this->person('jana.novakova@example.com', Role::Member);
        $this->em->flush();
    }

    public function testItFindsTheDocumentsAndSignersByEachReason(): void
    {
        $linked = $this->draft(null, $this->janaId);
        $signed = $this->draft();
        $signer = $this->addSigner($signed, 'Jana Nováková', null, $this->janaId);
        $this->addSigner($signed, 'Petr Example', 'petr.example@example.com');
        $this->signIn($this->janaUser);
        $created = $this->draft();
        $this->signIn($this->owner);
        $addressed = $this->draft();
        $addressedSigner = $this->addSigner($addressed, 'J. Nováková', 'Jana.Novakova@Example.com');
        $titled = $this->titled('NDA with JANA Nováková');
        $filled = $this->draft(null, $this->namesakeId);
        $this->documents()->generate(new GenerateDocumentInput($filled->id()));
        $other = $this->draft();
        $this->addSigner($other, 'Petr Example', 'petr.example@example.com');
        $this->em->persist(new DocumentLink($other, 'deal', $this->janaId));
        $this->em->flush();

        $found = $this->source()->find($this->jana());

        self::assertCount(8, $found);
        self::assertCount(6, $found->of(DocumentTemplatesPersonalData::DOCUMENT));
        self::assertSame(FoundBy::Contact, $this->reason($found, DocumentTemplatesPersonalData::DOCUMENT, $linked->id()));
        self::assertSame(FoundBy::Contact, $this->reason($found, DocumentTemplatesPersonalData::DOCUMENT, $signed->id()));
        self::assertSame(FoundBy::User, $this->reason($found, DocumentTemplatesPersonalData::DOCUMENT, $created->id()));
        self::assertSame(FoundBy::EmailAddress, $this->reason($found, DocumentTemplatesPersonalData::DOCUMENT, $addressed->id()));
        self::assertSame(FoundBy::Mention, $this->reason($found, DocumentTemplatesPersonalData::DOCUMENT, $titled->id()));
        self::assertSame(FoundBy::Mention, $this->reason($found, DocumentTemplatesPersonalData::DOCUMENT, $filled->id()));
        self::assertEquals([
            new FoundRecord(DocumentTemplatesPersonalData::SIGNER, $signer->id(), FoundBy::Contact),
            new FoundRecord(DocumentTemplatesPersonalData::SIGNER, $addressedSigner->id(), FoundBy::EmailAddress),
        ], $found->of(DocumentTemplatesPersonalData::SIGNER));
    }

    public function testItFindsANameInTheFilledInValuesAsJsonEscapesIt(): void
    {
        $written = $this->filled('Šárka Wolfová');
        $lowercase = $this->filled('šárka wolfová');
        $this->filled('Šárka Nováková');

        self::assertEquals([
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $written->id(), FoundBy::Mention),
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $lowercase->id(), FoundBy::Mention),
        ], $this->source()->find(new DataSubject([Id::generate()], [], [], ['Šárka Wolfová']))->all());
    }

    public function testItFindsNothingOfAnotherPerson(): void
    {
        $document = $this->draft(null, $this->janaId);
        $this->addSigner($document, 'Jana Nováková', 'jana.novakova@example.com', $this->janaId);
        $this->documents()->generate(new GenerateDocumentInput($document->id()));

        self::assertTrue($this->source()->find(new DataSubject([Id::generate()], [Id::generate()], ['nobody@example.com'], ['Nobody Example']))->isEmpty());
        self::assertTrue($this->source()->find(new DataSubject([Id::generate()], []))->isEmpty());
    }

    public function testItExportsTheDocumentsWithTheirFilesAndTheSigners(): void
    {
        $lost = $this->draft(null, $this->janaId);
        $this->documents()->generate(new GenerateDocumentInput($lost->id()));
        $lostPdf = $this->attachment($lost);
        unlink(self::getContainer()->get(AttachmentFiles::class)->locate($lostPdf->id(), $lostPdf->storageKey()));
        $document = $this->draft(null, $this->janaId);
        $signer = $this->addSigner($document, 'Jana Nováková', 'jana.novakova@example.com', $this->janaId);
        $this->addSigner($document, 'Petr Example', 'petr.example@example.com');
        $this->documents()->generate(new GenerateDocumentInput($document->id()));
        $this->documents()->attachSignedCopy(new AttachSignedCopyInput($document->id(), 'signed.pdf', base64_encode(self::PDF)));
        $other = $this->draft();
        $this->documents()->generate(new GenerateDocumentInput($other->id()));
        $export = new InMemoryPersonalDataExport();

        $this->source()->export($this->jana(), new FoundRecords(
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $document->id(), FoundBy::Contact),
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $lost->id(), FoundBy::Contact),
            new FoundRecord(DocumentTemplatesPersonalData::SIGNER, $signer->id(), FoundBy::Contact),
        ), $export);

        $values = $export->valuesOf(DocumentTemplatesPersonalData::DOCUMENT, $document->id());
        self::assertNotNull($values);
        self::assertSame('NDA with Example Client', $values['title']);
        self::assertSame(['client' => ['name' => 'Jana Nováková']], array_intersect_key((array) $values['resolved_values'], ['client' => true]));
        self::assertCount(2, $export->records[DocumentTemplatesPersonalData::DOCUMENT]);
        self::assertCount(1, $export->records[DocumentTemplatesPersonalData::SIGNER]);
        $signerValues = $export->valuesOf(DocumentTemplatesPersonalData::SIGNER, $signer->id());
        self::assertSame('jana.novakova@example.com', $signerValues['email'] ?? null);
        self::assertSame($document->id(), $signerValues['document_id'] ?? null);
        $files = array_map(static fn (array $file): array => [$file['record'], $file['id'], $file['name'], (string) file_get_contents($file['path'])], $export->files);
        self::assertCount(2, $files);
        $fresh = $this->reload($document);
        self::assertSame([DocumentTemplatesPersonalData::DOCUMENT, $fresh->pdfAttachmentId()], \array_slice($files[0], 0, 2));
        self::assertStringEndsWith('.pdf', $files[0][2]);
        self::assertStringStartsWith('%PDF-1.7', $files[0][3]);
        self::assertSame([DocumentTemplatesPersonalData::DOCUMENT, $fresh->signedAttachmentId(), 'signed.pdf', self::PDF], $files[1]);
    }

    public function testErasureComesLater(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Erasure of personal data comes in a later release.');

        $this->source()->erase($this->jana(), new FoundRecords(), new ErasureContext(Id::generate(), $this->clock->now()));
    }

    private function source(): DocumentTemplatesPersonalData
    {
        $container = self::getContainer();

        return new DocumentTemplatesPersonalData($this->em, $container->get(RecordValues::class), $container->get(Attachments::class), $container->get(AttachmentFiles::class));
    }

    private function jana(): DataSubject
    {
        return new DataSubject([$this->janaId], [$this->janaUser->user()->id()], ['jana.novakova@example.com'], ['Jana Nováková']);
    }

    private function addSigner(Document $document, string $name, ?string $email, ?string $partyPersonId = null): Signer
    {
        return $this->documents()->addSigner(new AddSignerInput($document->id(), $name, 'theirs', 1, $email, $partyPersonId));
    }

    private function titled(string $title): Document
    {
        $version = $this->template();

        return $this->documents()->create(new CreateDocumentInput($this->store()->template($version->templateId())?->typeId() ?? '', $version->templateId(), $title, [['kind' => 'contact', 'id' => $this->contactId]]));
    }

    /** A generated document whose client, a contact of this name, is in its filled-in values. */
    private function filled(string $client): Document
    {
        $contactId = Id::generate();
        $this->contacts->add($contactId, $client);
        $document = $this->draft(null, $contactId);
        $this->documents()->generate(new GenerateDocumentInput($document->id()));

        return $document;
    }

    private function attachment(Document $document): Attachment
    {
        $attachments = self::getContainer()->get(Attachments::class)->of(Document::ATTACHMENT_KIND, $document->id());
        self::assertCount(1, $attachments);

        return $attachments[0];
    }

    private function reason(FoundRecords $found, string $record, string $id): ?FoundBy
    {
        foreach ($found->of($record) as $one) {
            if ($one->id === $id) {
                return $one->by;
            }
        }

        return null;
    }
}
