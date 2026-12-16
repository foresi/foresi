<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\DocumentTemplates\Integration\Privacy;

use Foresi\Attachment\Application\AttachmentFiles;
use Foresi\Attachment\Application\Attachments;
use Foresi\Attachment\Domain\Attachment;
use Foresi\Country\CountryBundle;
use Foresi\Country\Integration\Privacy\CzechRepublic\CzechRetentionRules;
use Foresi\DocumentTemplates\Application\Api\AddSignerInput;
use Foresi\DocumentTemplates\Application\Api\AttachSignedCopyInput;
use Foresi\DocumentTemplates\Application\Api\CreateDocumentInput;
use Foresi\DocumentTemplates\Application\Api\GenerateDocumentInput;
use Foresi\DocumentTemplates\Application\Api\MarkSignerSignedInput;
use Foresi\DocumentTemplates\Domain\Document;
use Foresi\DocumentTemplates\Domain\DocumentLink;
use Foresi\DocumentTemplates\Domain\Signer;
use Foresi\DocumentTemplates\Integration\Privacy\DocumentTemplatesPersonalData;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\LegalEntity;
use Foresi\Party\Domain\RegistrationNumber;
use Foresi\Party\Domain\VatStatus;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Privacy\Contract\Retention;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Domain\Id;
use Foresi\Tests\DocumentTemplates\Support\DocumentsTestCase;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;

/**
 * The documents a person's request finds: linked to their contact, signed by
 * them, created by their user, or mentioning them in the title or the
 * filled-in values, with their PDFs; and the person's own signers; and how
 * their erasure retains a signed document and erases the others. The firm is
 * Czech: a signed document is kept ten years from the end of the year it was
 * signed, then erased as an unsigned one is.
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
        $this->em->persist(new LegalEntity('Example Firm', new RegistrationNumber('CZ', '12345679'), null, new Address('Example Street 1', 'Example City', '100 00', 'CZ'), VatStatus::NotRegistered, ''));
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

    public function testErasureKeepsASignedDocumentWithItsSignersAndFilesUnchanged(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The periods are those of the rules of the Country module.');
        }
        $withCopy = $this->draft(null, $this->janaId);
        $signer = $this->addSigner($withCopy, 'Jana Nováková', 'jana.novakova@example.com', $this->janaId);
        $this->documents()->generate(new GenerateDocumentInput($withCopy->id()));
        $this->documents()->attachSignedCopy(new AttachSignedCopyInput($withCopy->id(), 'signed.pdf', base64_encode(self::PDF)));
        $signedByOne = $this->draft(null, $this->janaId);
        $one = $this->addSigner($signedByOne, 'Jana Nováková', 'jana.novakova@example.com', $this->janaId);
        $this->addSigner($signedByOne, 'Petr Example', 'petr.example@example.com');
        $this->documents()->generate(new GenerateDocumentInput($signedByOne->id()));
        $this->documents()->markSigned(new MarkSignerSignedInput($signedByOne->id(), $one->id()));
        $this->em->flush();
        $context = $this->context();

        $outcome = $this->source()->erase($this->jana(), new FoundRecords(
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $withCopy->id(), FoundBy::Contact),
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $signedByOne->id(), FoundBy::Contact),
            new FoundRecord(DocumentTemplatesPersonalData::SIGNER, $signer->id(), FoundBy::Contact),
            new FoundRecord(DocumentTemplatesPersonalData::SIGNER, $one->id(), FoundBy::Contact),
        ), $context);
        $this->em->flush();

        $basis = CzechRetentionRules::LEGAL_BASIS;
        $until = new \DateTimeImmutable('2036-12-31');
        self::assertEquals(new ErasureOutcome(
            RecordErasure::retained(DocumentTemplatesPersonalData::DOCUMENT, $withCopy->id(), $basis, $until),
            RecordErasure::retained(DocumentTemplatesPersonalData::DOCUMENT, $signedByOne->id(), $basis, $until),
            RecordErasure::retained(DocumentTemplatesPersonalData::SIGNER, $signer->id(), $basis, $until),
            RecordErasure::retained(DocumentTemplatesPersonalData::SIGNER, $one->id(), $basis, $until),
        ), $outcome);
        self::assertSame([], $context->workAfterwards());
        $fresh = $this->reload($withCopy);
        self::assertSame(['name' => 'Jana Nováková'], $fresh->resolvedValues()['client'] ?? null);
        self::assertNotNull($fresh->pdfAttachmentId());
        self::assertCount(2, self::getContainer()->get(Attachments::class)->of(Document::ATTACHMENT_KIND, $withCopy->id()));
        self::assertSame('jana.novakova@example.com', $this->em->find(Signer::class, $signer->id())?->email());
        self::assertSame($this->janaId, $this->em->find(Signer::class, $one->id())?->partyPersonId());
    }

    public function testErasureTellsEachDocumentSignedOrNotWhateverTheOneBefore(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The periods are those of the rules of the Country module.');
        }
        $unsigned = $this->draft(null, $this->janaId);
        $signed = $this->draft(null, $this->janaId);
        $this->documents()->generate(new GenerateDocumentInput($signed->id()));
        $this->documents()->attachSignedCopy(new AttachSignedCopyInput($signed->id(), 'signed.pdf', base64_encode(self::PDF)));
        $this->em->flush();
        $this->em->clear();

        $outcome = $this->source()->erase($this->jana(), new FoundRecords(
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $unsigned->id(), FoundBy::Contact),
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $signed->id(), FoundBy::Contact),
        ), $this->context());

        self::assertEquals(new ErasureOutcome(
            RecordErasure::erased(DocumentTemplatesPersonalData::DOCUMENT, $unsigned->id()),
            RecordErasure::retained(DocumentTemplatesPersonalData::DOCUMENT, $signed->id(), CzechRetentionRules::LEGAL_BASIS, new \DateTimeImmutable('2036-12-31')),
        ), $outcome);
    }

    public function testErasureKeepsASignedDocumentFromItsLatestSignatureOrItsCompletion(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The periods are those of the rules of the Country module.');
        }
        $twice = $this->draft(null, $this->janaId);
        $first = $this->addSigner($twice, 'Jana Nováková', 'jana.novakova@example.com', $this->janaId);
        $last = $this->addSigner($twice, 'Petr Example', 'petr.example@example.com');
        $this->documents()->generate(new GenerateDocumentInput($twice->id()));
        $copyOnly = $this->draft(null, $this->janaId);
        $this->documents()->generate(new GenerateDocumentInput($copyOnly->id()));
        $pending = $this->draft(null, $this->janaId);
        $this->addSigner($pending, 'Petr Example', 'petr.example@example.com');
        $this->documents()->generate(new GenerateDocumentInput($pending->id()));
        $this->documents()->markSigned(new MarkSignerSignedInput($twice->id(), $first->id()));
        $this->clock->modify('2027-01-04 10:00:00');
        $this->documents()->markSigned(new MarkSignerSignedInput($twice->id(), $last->id()));
        $this->documents()->attachSignedCopy(new AttachSignedCopyInput($copyOnly->id(), 'signed.pdf', base64_encode(self::PDF)));
        $this->documents()->attachSignedCopy(new AttachSignedCopyInput($pending->id(), 'signed.pdf', base64_encode(self::PDF)));
        $this->em->flush();
        $this->em->clear();

        $outcome = $this->source()->erase($this->jana(), new FoundRecords(
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $twice->id(), FoundBy::Contact),
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $copyOnly->id(), FoundBy::Contact),
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $pending->id(), FoundBy::Contact),
            new FoundRecord(DocumentTemplatesPersonalData::SIGNER, $first->id(), FoundBy::Contact),
        ), $this->context());

        $basis = CzechRetentionRules::LEGAL_BASIS;
        $signed = new \DateTimeImmutable('2037-12-31');
        self::assertEquals(new ErasureOutcome(
            RecordErasure::retained(DocumentTemplatesPersonalData::DOCUMENT, $twice->id(), $basis, $signed),
            RecordErasure::retained(DocumentTemplatesPersonalData::DOCUMENT, $copyOnly->id(), $basis, $signed),
            RecordErasure::retained(DocumentTemplatesPersonalData::DOCUMENT, $pending->id(), $basis, new \DateTimeImmutable('2036-12-31')),
            RecordErasure::retained(DocumentTemplatesPersonalData::SIGNER, $first->id(), $basis, $signed),
        ), $outcome);
    }

    public function testWhenItsPeriodEndsASignedDocumentAboutThePersonIsErasedAsAnUnsignedOneWithItsSignedCopy(): void
    {
        $document = $this->draft(null, $this->janaId);
        $signer = $this->addSigner($document, 'Jana Nováková', 'jana.novakova@example.com', $this->janaId);
        $petr = $this->addSigner($document, 'Petr Example', 'petr.example@example.com');
        $this->documents()->generate(new GenerateDocumentInput($document->id()));
        $this->documents()->markSigned(new MarkSignerSignedInput($document->id(), $signer->id()));
        $this->documents()->markSigned(new MarkSignerSignedInput($document->id(), $petr->id()));
        $this->documents()->attachSignedCopy(new AttachSignedCopyInput($document->id(), 'signed.pdf', base64_encode(self::PDF)));
        $this->em->flush();
        $files = self::getContainer()->get(AttachmentFiles::class);
        $paths = array_map(static fn (Attachment $attachment): string => $files->locate($attachment->id(), $attachment->storageKey()), self::getContainer()->get(Attachments::class)->of(Document::ATTACHMENT_KIND, $document->id()));
        self::assertCount(2, $paths);
        $before = $this->reload($document)->resolvedValues() ?? [];
        $context = $this->ended();

        $outcome = $this->source()->erase(new DataSubject([$this->janaId], []), new FoundRecords(
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $document->id(), FoundBy::Contact),
            new FoundRecord(DocumentTemplatesPersonalData::SIGNER, $signer->id(), FoundBy::Contact),
        ), $context);
        $this->em->flush();

        self::assertEquals(new ErasureOutcome(
            RecordErasure::erased(DocumentTemplatesPersonalData::DOCUMENT, $document->id()),
            RecordErasure::erased(DocumentTemplatesPersonalData::SIGNER, $signer->id()),
        ), $outcome);
        $fresh = $this->reload($document);
        $values = $fresh->resolvedValues() ?? [];
        self::assertSame(['name' => '[erased]'], $values['client'] ?? null, 'The name the signer held finds the group.');
        self::assertSame($before['firm'] ?? null, $values['firm'] ?? null);
        self::assertSame([null, null, null, null], [$fresh->pdfAttachmentId(), $fresh->pdfSha256(), $fresh->signedAttachmentId(), $fresh->signedSha256()]);
        self::assertSame([], self::getContainer()->get(Attachments::class)->allOf(Document::ATTACHMENT_KIND, [$document->id()]));
        self::assertSame([], $this->em->getRepository(DocumentLink::class)->findBy(['document' => $document->id()]));
        $erasedSigner = $this->em->find(Signer::class, $signer->id());
        self::assertNotNull($erasedSigner);
        self::assertSame(['[erased]', null, null], [$erasedSigner->name(), $erasedSigner->email(), $erasedSigner->partyPersonId()]);
        self::assertSame('petr.example@example.com', $this->em->find(Signer::class, $petr->id())?->email());
        self::assertFileExists($paths[0], 'The files go only once the erasure is stored.');
        self::assertFileExists($paths[1]);

        foreach ($context->workAfterwards() as $work) {
            $work();
        }

        self::assertFileDoesNotExist($paths[0]);
        self::assertFileDoesNotExist($paths[1]);
    }

    public function testWhenItsPeriodEndsADocumentOfAnotherLosesOnlyTheNamesItsSignersHeld(): void
    {
        $theirs = $this->draft();
        $signer = $this->addSigner($theirs, 'Jana Nováková', 'jana.novakova@example.com');
        $titled = $this->titled('NDA with Jana Nováková, jana.novakova@example.com');
        $this->documents()->generate(new GenerateDocumentInput($titled->id()));
        $this->em->flush();
        $gone = Id::generate();
        $context = $this->ended();

        $outcome = $this->source()->erase(new DataSubject([$this->janaId], []), new FoundRecords(
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $gone, FoundBy::Contact),
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $titled->id(), FoundBy::Contact),
            new FoundRecord(DocumentTemplatesPersonalData::SIGNER, $gone, FoundBy::Contact),
            new FoundRecord(DocumentTemplatesPersonalData::SIGNER, $signer->id(), FoundBy::Contact),
        ), $context);
        $this->em->flush();

        self::assertEquals(new ErasureOutcome(
            RecordErasure::deleted(DocumentTemplatesPersonalData::DOCUMENT, $gone),
            RecordErasure::erased(DocumentTemplatesPersonalData::DOCUMENT, $titled->id()),
            RecordErasure::deleted(DocumentTemplatesPersonalData::SIGNER, $gone),
            RecordErasure::erased(DocumentTemplatesPersonalData::SIGNER, $signer->id()),
        ), $outcome);
        $fresh = $this->reload($titled);
        self::assertSame('NDA with [erased], [erased]', $fresh->title());
        self::assertNotNull($fresh->pdfAttachmentId(), 'The document stays the firm\'s, with its PDF.');
        self::assertCount(1, $this->em->getRepository(DocumentLink::class)->findBy(['document' => $titled->id()]));
        self::assertSame([], $context->workAfterwards());
    }

    public function testWhenItsPeriodEndsEveryDocumentLinkedToTheContactIsErasedWhole(): void
    {
        $document = $this->draft(null, $this->janaId);
        $this->documents()->generate(new GenerateDocumentInput($document->id()));
        $another = $this->draft(null, $this->janaId);
        $this->documents()->generate(new GenerateDocumentInput($another->id()));
        $unaddressed = $this->addSigner($this->draft(), 'Jana Nováková', null);
        $this->em->flush();
        $context = $this->ended();

        $outcome = $this->source()->erase(new DataSubject([$this->janaId], []), new FoundRecords(
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $document->id(), FoundBy::Contact),
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $another->id(), FoundBy::Contact),
            new FoundRecord(DocumentTemplatesPersonalData::SIGNER, $unaddressed->id(), FoundBy::Contact),
        ), $context);
        $this->em->flush();

        self::assertEquals(new ErasureOutcome(
            RecordErasure::erased(DocumentTemplatesPersonalData::DOCUMENT, $document->id()),
            RecordErasure::erased(DocumentTemplatesPersonalData::DOCUMENT, $another->id()),
            RecordErasure::erased(DocumentTemplatesPersonalData::SIGNER, $unaddressed->id()),
        ), $outcome);
        foreach ([$document, $another] as $one) {
            self::assertNull($this->reload($one)->pdfAttachmentId());
            self::assertSame([], $this->em->getRepository(DocumentLink::class)->findBy(['document' => $one->id()]));
        }
        self::assertSame('[erased]', $this->em->find(Signer::class, $unaddressed->id())?->name());
        self::assertCount(2, $context->workAfterwards());
    }

    public function testWhenItsPeriodEndsForAUserWithoutAContactTheirDocumentsLoseOnlyTheirNames(): void
    {
        $document = $this->draft(null, $this->janaId);
        $this->documents()->generate(new GenerateDocumentInput($document->id()));
        $this->em->flush();
        $context = $this->ended();

        $outcome = $this->source()->erase(new DataSubject([], [$this->janaUser->user()->id()]), new FoundRecords(
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $document->id(), FoundBy::Contact),
        ), $context);
        $this->em->flush();

        self::assertEquals(new ErasureOutcome(RecordErasure::erased(DocumentTemplatesPersonalData::DOCUMENT, $document->id())), $outcome);
        self::assertNotNull($this->reload($document)->pdfAttachmentId());
        self::assertCount(1, $this->em->getRepository(DocumentLink::class)->findBy(['document' => $document->id()]));
        self::assertSame([], $context->workAfterwards());
    }

    public function testErasureErasesAnUnsignedDocumentAboutThePersonAndRemovesItsPdfOnceItIsStored(): void
    {
        $document = $this->draft(null, $this->janaId);
        $signer = $this->addSigner($document, 'Jana Nováková', 'jana.novakova@example.com', $this->janaId);
        $petr = $this->addSigner($document, 'Petr Example', 'petr.example@example.com');
        $this->documents()->generate(new GenerateDocumentInput($document->id()));
        $pdf = $this->attachment($document);
        $path = self::getContainer()->get(AttachmentFiles::class)->locate($pdf->id(), $pdf->storageKey());
        $before = $this->reload($document)->resolvedValues() ?? [];
        $context = $this->context();

        $outcome = $this->source()->erase($this->jana(), new FoundRecords(
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $document->id(), FoundBy::Contact),
            new FoundRecord(DocumentTemplatesPersonalData::SIGNER, $signer->id(), FoundBy::Contact),
        ), $context);
        $this->em->flush();

        self::assertEquals(new ErasureOutcome(
            RecordErasure::erased(DocumentTemplatesPersonalData::DOCUMENT, $document->id()),
            RecordErasure::erased(DocumentTemplatesPersonalData::SIGNER, $signer->id()),
        ), $outcome);
        $fresh = $this->reload($document);
        $values = $fresh->resolvedValues() ?? [];
        self::assertSame(['name' => '[erased]'], $values['client'] ?? null);
        self::assertSame($before['firm'] ?? null, $values['firm'] ?? null);
        self::assertNull($fresh->pdfAttachmentId());
        self::assertSame([], self::getContainer()->get(Attachments::class)->allOf(Document::ATTACHMENT_KIND, [$document->id()]));
        self::assertSame([], $this->em->getRepository(DocumentLink::class)->findBy(['document' => $document->id()]));
        $erasedSigner = $this->em->find(Signer::class, $signer->id());
        self::assertNotNull($erasedSigner);
        self::assertSame('[erased]', $erasedSigner->name());
        self::assertNull($erasedSigner->email());
        self::assertNull($erasedSigner->partyPersonId());
        self::assertSame('petr.example@example.com', $this->em->find(Signer::class, $petr->id())?->email());
        self::assertFileExists($path, 'The PDF goes only once the erasure is stored.');

        foreach ($context->workAfterwards() as $work) {
            $work();
        }

        self::assertFileDoesNotExist($path);
    }

    public function testErasureErasesEveryTextOfAGroupOfValuesThatNamesThePersonSignedByTheirAddress(): void
    {
        $document = $this->draft(null, $this->janaId);
        $this->documents()->generate(new GenerateDocumentInput($document->id()));
        $metadata = $this->em->getClassMetadata(Document::class);
        $metadata->setFieldValue($document, 'title', 'NDA with Jana Nováková');
        $metadata->setFieldValue($document, 'resolvedValues', [
            'client' => ['name' => 'Jana Nováková', 'street' => 'Example Street 1', 'number' => 42, 'note' => '', 'contact' => ['phone' => '+420 000 000 000', 'verified' => true]],
            'firm' => ['name' => 'Example Firm Ltd', 'street' => 'Firm Street 2'],
            'date' => '2026-11-22',
        ]);
        $this->em->flush();
        self::assertNotNull($this->reload($document)->pdfSha256());
        $context = $this->context();

        $outcome = $this->source()->erase($this->jana(), new FoundRecords(
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $document->id(), FoundBy::EmailAddress),
        ), $context);
        $this->em->flush();

        self::assertEquals(new ErasureOutcome(RecordErasure::erased(DocumentTemplatesPersonalData::DOCUMENT, $document->id())), $outcome);
        $fresh = $this->reload($document);
        self::assertSame([
            'client' => ['name' => '[erased]', 'street' => '[erased]', 'number' => 42, 'note' => '', 'contact' => ['phone' => '[erased]', 'verified' => true]],
            'firm' => ['name' => 'Example Firm Ltd', 'street' => 'Firm Street 2'],
            'date' => '2026-11-22',
        ], $fresh->resolvedValues());
        self::assertSame('NDA with [erased]', $fresh->title());
        self::assertNull($fresh->pdfAttachmentId());
        self::assertNull($fresh->pdfSha256());
        self::assertCount(1, $context->workAfterwards());
    }

    public function testErasureLooksUpEveryBatchOfTheFoundRecords(): void
    {
        $document = $this->draft(null, $this->janaId);
        $gone = [];
        for ($i = 0; $i < 500; ++$i) {
            $gone[] = Id::generate();
        }

        $outcome = $this->source()->erase($this->jana(), new FoundRecords(
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $document->id(), FoundBy::Contact),
            ...array_map(static fn (string $id): FoundRecord => new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $id, FoundBy::Contact), $gone),
        ), $this->context());

        self::assertEquals(new ErasureOutcome(
            RecordErasure::erased(DocumentTemplatesPersonalData::DOCUMENT, $document->id()),
            ...array_map(static fn (string $id): RecordErasure => RecordErasure::deleted(DocumentTemplatesPersonalData::DOCUMENT, $id), $gone),
        ), $outcome);
    }

    public function testErasureTakesThePersonOutOfTheDocumentsTheyCreatedOrThatMentionThem(): void
    {
        $this->signIn($this->janaUser);
        $created = $this->draft();
        $this->documents()->generate(new GenerateDocumentInput($created->id()));
        $this->signIn($this->owner);
        $titled = $this->titled('NDA with JANA Nováková');
        $this->documents()->generate(new GenerateDocumentInput($titled->id()));
        $context = $this->context();

        $outcome = $this->source()->erase($this->jana(), new FoundRecords(
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $created->id(), FoundBy::User),
            new FoundRecord(DocumentTemplatesPersonalData::DOCUMENT, $titled->id(), FoundBy::Mention),
        ), $context);
        $this->em->flush();

        self::assertEquals(new ErasureOutcome(
            RecordErasure::erased(DocumentTemplatesPersonalData::DOCUMENT, $created->id()),
            RecordErasure::erased(DocumentTemplatesPersonalData::DOCUMENT, $titled->id()),
        ), $outcome);
        $fresh = $this->reload($created);
        self::assertSame('NDA with Example Client', $fresh->title());
        self::assertSame($this->janaUser->user()->id(), $fresh->createdBy());
        self::assertSame('NDA with [erased]', $this->reload($titled)->title());
        self::assertCount(1, $this->em->getRepository(DocumentLink::class)->findBy(['document' => $titled->id()]));
        self::assertNotNull($fresh->pdfAttachmentId(), 'The document stays the firm\'s, with its PDF.');
        self::assertCount(1, self::getContainer()->get(Attachments::class)->allOf(Document::ATTACHMENT_KIND, [$titled->id()]));
        self::assertSame([], $context->workAfterwards());
    }

    public function testErasureOfARecordThatIsGoneSaysItIsDeleted(): void
    {
        $gone = Id::generate();

        $outcome = $this->source()->erase($this->jana(), new FoundRecords(new FoundRecord(DocumentTemplatesPersonalData::SIGNER, $gone, FoundBy::Contact)), $this->context());

        self::assertEquals(new ErasureOutcome(RecordErasure::deleted(DocumentTemplatesPersonalData::SIGNER, $gone)), $outcome);
    }

    private function source(): DocumentTemplatesPersonalData
    {
        $container = self::getContainer();

        return new DocumentTemplatesPersonalData($this->em, $container->get(RecordValues::class), $container->get(Attachments::class), $container->get(AttachmentFiles::class), $container->get(PersonalValues::class), $container->get(Retention::class));
    }

    private function context(): ErasureContext
    {
        return new ErasureContext(Id::generate(), $this->clock->now());
    }

    /** The erasure Foresi runs when the period of what was retained ends. */
    private function ended(): ErasureContext
    {
        return new ErasureContext(Id::generate(), $this->clock->now(), retentionEnded: true);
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
