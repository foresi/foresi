<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Application;

use Foresi\Privacy\Application\Api\StartExportInput;
use Foresi\Privacy\Application\Export\ExportGeneration;
use Foresi\Privacy\Application\Export\GenerateExport;
use Foresi\Privacy\Application\Sources;
use Foresi\Privacy\Domain\ExportState;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Shared\Contract\Privacy\PersonalDataSource;
use Foresi\Shared\Domain\Module\ModuleId;
use Foresi\Shared\Infrastructure\Module\InstalledModules;
use Foresi\Tests\Privacy\Support\PrivacyTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The export of a person's data: every source that finds them is asked for
 * its records, each with its history from the audit log, and the ZIP holds
 * data.json, README.html and the files, or nothing at all when it fails.
 */
final class ExportGenerationTest extends PrivacyTestCase
{
    private string $files;

    protected function setUp(): void
    {
        parent::setUp();
        $this->files = self::getContainer()->getParameter('kernel.cache_dir').'/privacy-fixture-files';
        new Filesystem()->dumpFile($this->files.'/copy.txt', 'A copy of the letter.');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->files);
        parent::tearDown();
    }

    public function testTheZipHoldsTheRecordsTheirHistoryTheFilesAndTheReadme(): void
    {
        $byContact = $this->letter('Dear Jana, the offer is attached.', $this->jana->id(), null, $this->files.'/copy.txt');
        $byMention = $this->letter('Jana@Example.com called about the invoice.');
        $missing = $this->letter('Another one.', $this->jana->id(), null, $this->files.'/gone.txt');
        $this->letter('A letter to somebody else.', null, $this->member->user()->id());
        $this->clock->modify('+1 minute');
        $byContact->body = 'Dear Jana, the corrected offer is attached.';
        $this->em->flush();
        $request = $this->exported();

        self::assertSame(ExportState::Ready, $request->exportState());
        self::assertSame('2026-12-15 10:01', $request->exportReadyAt()?->format('Y-m-d H:i'));
        self::assertSame('2026-12-22 10:01', $request->exportExpiresAt()?->format('Y-m-d H:i'));
        $zip = $this->zip($request);
        $data = json_decode((string) $zip->getFromName('data.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(ExportGeneration::FORMAT, $this->in($data, 'format'));
        self::assertSame(1, $this->in($data, 'format_version'));
        self::assertSame('2026-12-15T10:01:00+00:00', $this->in($data, 'generated_at'));
        self::assertSame(['id' => $request->id(), 'kind' => 'access', 'received_on' => '2026-12-15', 'due_on' => '2027-01-15'], $this->in($data, 'request'));
        self::assertSame(['party_ids' => [$this->jana->id()], 'user_ids' => []], $this->in($data, 'subject'));
        $modules = array_keys($this->list($this->in($data, 'modules')));
        self::assertContains('tests', $modules);
        self::assertContains('party', $modules, 'The sources of the installed modules export too.');
        self::assertSame(['letter'], array_keys($this->list($this->in($data, 'modules', 'tests'))));
        self::assertSame([$this->jana->id()], array_column($this->list($this->in($data, 'modules', 'party', 'contact')), 'id'));
        $letters = $this->list($this->in($data, 'modules', 'tests', 'letter'));
        $ids = [$byContact->id, $byMention->id, $missing->id];
        sort($ids);
        self::assertSame($ids, array_column($letters, 'id'), 'The records are sorted by id.');
        $letter = $this->recordOf($letters, $byContact->id);
        self::assertSame('contact', $this->in($letter, 'found_by'));
        self::assertSame('Dear Jana, the corrected offer is attached.', $this->in($letter, 'values', 'body'));
        self::assertSame(['display_name' => 'Jana Example', 'address' => ['street' => '1 Example Street', 'country_code' => 'CZ']], $this->in($letter, 'values', 'sender'));
        self::assertArrayNotHasKey('secret_hash', $this->list($this->in($letter, 'values')), 'What the audit log leaves out is no export either.');
        self::assertSame($this->files.'/copy.txt', $this->in($letter, 'values', 'copy_path'), 'Unless it is personal data.');
        self::assertSame(['created', 'updated'], array_column($this->list($this->in($letter, 'history')), 'action'));
        self::assertSame(['kind' => 'user', 'user_id' => $this->owner->user()->id()], $this->in($letter, 'history', 1, 'actor'));
        self::assertSame(['Dear Jana, the offer is attached.', 'Dear Jana, the corrected offer is attached.'], $this->in($letter, 'history', 1, 'changes', 'body'));
        self::assertSame('mention', $this->in($this->recordOf($letters, $byMention->id), 'found_by'));

        $entry = 'files/tests/letter/'.$byContact->id.'/copy.txt';
        self::assertSame([
            ['module' => 'tests', 'record' => 'letter', 'id' => $byContact->id, 'name' => 'copy.txt', 'path' => $entry, 'missing' => false],
            ['module' => 'tests', 'record' => 'letter', 'id' => $missing->id, 'name' => 'copy.txt', 'path' => null, 'missing' => true],
        ], $this->sortedFiles(array_filter($this->list($this->in($data, 'files')), fn (mixed $file): bool => 'tests' === $this->in($file, 'module'))));
        self::assertSame('A copy of the letter.', $zip->getFromName($entry));
        self::assertSame(3, $zip->numFiles, 'data.json, README.html and the one file there is.');

        $readme = (string) $zip->getFromName('README.html');
        self::assertStringContainsString('<html lang="en">', $readme);
        self::assertStringContainsString('<tr data-module="tests" data-record="letter"><td>tests</td><td>letter</td><td class="count">3</td></tr>', $readme);
        self::assertStringContainsString('the 1 file kept about you', $readme);
        self::assertStringContainsString('received on 2026-12-15', $readme);
        self::assertStringContainsString('up to 10 years', $readme);
        self::assertStringContainsString('lodge a complaint with a supervisory authority', $readme);
        foreach (['ai-reader' => 'ai_reader', 'webhooks' => 'webhooks'] as $module => $recipient) {
            if ($this->installed($module)) {
                self::assertStringContainsString(sprintf('data-recipient="%s"', $recipient), $readme);
            } else {
                self::assertStringNotContainsString(sprintf('data-recipient="%s"', $recipient), $readme);
            }
        }
        $zip->close();
    }

    public function testTheReadmeIsInTheLanguageOfTheOwner(): void
    {
        $request = $this->exported(null, 'cs');

        $zip = $this->zip($request);
        $readme = (string) $zip->getFromName('README.html');
        self::assertStringContainsString('<html lang="cs">', $readme);
        self::assertStringContainsString('<tr data-module="party" data-record="contact"><td>party</td><td>contact</td><td class="count">1</td></tr>', $readme);
        self::assertStringContainsString('Proč firma vaše údaje zpracovává', $readme);
        self::assertStringContainsString('dozorového úřadu', $readme);
        $zip->close();
    }

    /**
     * With every module installed a contact is always kept somewhere, so the
     * case is generated with the letters as the only source.
     */
    public function testTheReadmeSaysWhenNothingIsKept(): void
    {
        $id = $this->request()->id();
        $this->writes()->startExport(new StartExportInput($id));
        self::assertTrue($this->generationWith($this->letters())->generate(new GenerateExport($id, 'cs')));
        $this->em->clear();
        $request = $this->em->find(PrivacyRequest::class, $id);
        self::assertInstanceOf(PrivacyRequest::class, $request);

        $zip = $this->zip($request);
        $readme = (string) $zip->getFromName('README.html');
        self::assertStringContainsString('<html lang="cs">', $readme);
        self::assertStringContainsString('Firma o vás ve Foresi nevede žádné záznamy.', $readme);
        self::assertStringContainsString('dozorového úřadu', $readme);
        $data = json_decode((string) $zip->getFromName('data.json'), false, flags: \JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $data);
        self::assertEquals(new \stdClass(), $data->modules, 'No module is an empty object, not a list.');
        self::assertSame([], $data->files);
        $zip->close();
    }

    public function testANewExportReplacesTheOneThatWasReady(): void
    {
        $request = $this->exported();
        $first = (string) $request->exportFileKey();
        self::assertNotNull($this->store()->path($first));

        $this->clock->modify('+1 day');
        $request = $this->exported($request->id());

        self::assertNotSame($first, $request->exportFileKey());
        self::assertNull($this->store()->path($first), 'The export it replaced is removed.');
        self::assertSame('2026-12-23', $request->exportExpiresAt()?->format('Y-m-d'));
        self::assertCount(1, $this->filesOf($request->id()));
    }

    public function testAFailedExportLeavesNoFileAndKeepsTheOneThatWasReady(): void
    {
        $this->letter('Dear Jana.', $this->jana->id());
        $request = $this->exported();
        $ready = (string) $request->exportFileKey();
        $this->letters()->failing = true;

        $request = $this->exported($request->id());

        self::assertSame(ExportState::Ready, $request->exportState(), 'The export that was ready stays.');
        self::assertSame($ready, $request->exportFileKey());
        self::assertSame([$this->exportsDir().'/'.$request->id().'/'.basename($ready)], $this->filesOf($request->id()), 'No other file, not even a part of one.');

        $other = $this->request('erasure');
        $this->writes()->startExport(new StartExportInput($other->id()));
        self::assertFalse($this->generation()->generate(new GenerateExport($other->id(), 'en')));
        $this->em->clear();
        $failed = $this->em->find(PrivacyRequest::class, $other->id());
        self::assertSame(ExportState::Failed, $failed?->exportState());
        self::assertNull($failed->exportFileKey());
        self::assertSame([], $this->filesOf($other->id()));
    }

    public function testOnlyARequestThatIsGeneratingIsExported(): void
    {
        $request = $this->request();

        self::assertFalse($this->generation()->generate(new GenerateExport($request->id(), 'en')));
        self::assertFalse($this->generation()->generate(new GenerateExport('0193a000-0000-7000-8000-000000000999', 'en')));
        self::assertSame(ExportState::None, $request->exportState());
        self::assertDirectoryDoesNotExist($this->exportsDir());
    }

    private function exported(?string $id = null, string $locale = 'en'): PrivacyRequest
    {
        $id ??= $this->request()->id();
        $this->writes()->startExport(new StartExportInput($id));
        $this->generation()->generate(new GenerateExport($id, $locale));
        $this->em->clear();

        return $this->em->find(PrivacyRequest::class, $id) ?? throw new \LogicException('No request.');
    }

    private function zip(PrivacyRequest $request): \ZipArchive
    {
        $path = $this->store()->path((string) $request->exportFileKey());
        self::assertNotNull($path);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));

        return $zip;
    }

    /**
     * @return list<string>
     */
    private function filesOf(string $requestId): array
    {
        $files = glob($this->exportsDir().'/'.$requestId.'/*');

        return false === $files ? [] : $files;
    }

    private function generation(): ExportGeneration
    {
        return self::getContainer()->get(ExportGeneration::class);
    }

    private function installed(string $module): bool
    {
        return self::getContainer()->get(InstalledModules::class)->graph()->has(ModuleId::of($module));
    }

    /**
     * The export generation of the container, with only the sources given.
     */
    private function generationWith(PersonalDataSource ...$sources): ExportGeneration
    {
        $modules = new \ReflectionProperty(Sources::class, 'modules')->getValue(self::getContainer()->get(Sources::class));
        self::assertInstanceOf(InstalledModules::class, $modules);
        $class = new \ReflectionClass(ExportGeneration::class);
        $real = $this->generation();
        // Reflection may initialize a readonly property from outside its class, once.
        $generation = $class->newInstanceWithoutConstructor();
        foreach ($class->getProperties() as $property) {
            $property->setValue($generation, 'sources' === $property->getName() ? new Sources($sources, $modules) : $property->getValue($real));
        }

        return $generation;
    }

    private function in(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }

    /**
     * @return array<mixed>
     */
    private function list(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    /**
     * @param array<mixed> $records
     */
    private function recordOf(array $records, string $id): mixed
    {
        foreach ($records as $record) {
            if ($id === $this->in($record, 'id')) {
                return $record;
            }
        }
        self::fail('No record '.$id.'.');
    }

    /**
     * The files, those that are there first, each by id.
     *
     * @param array<mixed> $files
     *
     * @return list<mixed>
     */
    private function sortedFiles(array $files): array
    {
        $files = array_values($files);
        usort($files, fn (mixed $a, mixed $b): int => [$this->in($a, 'missing'), $this->in($a, 'id')] <=> [$this->in($b, 'missing'), $this->in($b, 'id')]);

        return $files;
    }
}
