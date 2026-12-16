<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Import\Integration\Ui\Controller;

use Foresi\Audit\Application\AuditActor;
use Foresi\Identity\Application\OwnerCheck;
use Foresi\Import\Application\CancelImport;
use Foresi\Import\Application\CheckImport;
use Foresi\Import\Application\ConfigureImport;
use Foresi\Import\Application\ImportErrorFile;
use Foresi\Import\Application\ImportRefused;
use Foresi\Import\Application\Imports;
use Foresi\Import\Application\ProfileRepository;
use Foresi\Import\Application\RunImport;
use Foresi\Import\Application\Source\Encoding;
use Foresi\Import\Application\Source\SourceSettings;
use Foresi\Import\Application\StartImport;
use Foresi\Import\Application\Target\TargetRegistry;
use Foresi\Import\Application\UndoImport;
use Foresi\Import\Application\View\ImportLists;
use Foresi\Import\Application\View\ImportPreviewLists;
use Foresi\Import\Contract\ImportTarget;
use Foresi\Import\Contract\RowOutcome;
use Foresi\Import\Contract\SourceFormat;
use Foresi\Import\Domain\Import;
use Foresi\Import\Domain\ImportRow;
use Foresi\Import\Domain\ImportState;
use Foresi\Import\Infrastructure\Column\HistoryRow;
use Foresi\Import\Infrastructure\Controller\MappingSubmission;
use Foresi\Import\Integration\Ui\Column\ImportColumns;
use Foresi\Import\Integration\Ui\Column\ImportPreviewColumns;
use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Domain\Id;
use Foresi\Shared\Infrastructure\View\FilterSheet;
use Foresi\Ui\Contract\ListTables;
use Foresi\Ui\Contract\WorkingState;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The import screens: history, upload, and one page per import that shows the
 * step it is at (mapping, check, progress, summary). Every action goes through
 * the import's application services; an import that does not exist answers 404.
 */
final class ImportController extends AbstractController
{
    public const string TOKEN = 'import_action';

    private const int MAX_UPLOAD_BYTES = 50 * 1_048_576;
    private const int HISTORY_LIMIT = 500;
    private const int MAX_SEARCH = 100;
    private const int MAX_HEADER_ROW = 50;

    public function __construct(
        private readonly StartImport $start,
        private readonly ConfigureImport $configure,
        private readonly CheckImport $checkImport,
        private readonly RunImport $runImport,
        private readonly UndoImport $undoImport,
        private readonly CancelImport $cancelImport,
        private readonly ImportErrorFile $errorFile,
        private readonly Imports $imports,
        private readonly ProfileRepository $profiles,
        private readonly TargetRegistry $targets,
        private readonly ImportScreens $screens,
        private readonly ImportLists $importLists,
        private readonly ImportPreviewLists $previewLists,
        private readonly ImportPreviewColumns $previewColumns,
        private readonly ListTables $listTable,
        private readonly FilterSheet $filterSheet,
        private readonly AuditActor $actor,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
        private readonly OwnerCheck $owner,
    ) {
    }

    #[Route('/imports', name: 'app_imports', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $slot = ListSlot::first($request->query->all());
        $list = $this->importLists->list();
        // The builder's rows (spec D11) become the list's working filter, in its address.
        $built = $this->listTable->built($slot, $list);
        if (null !== $built) {
            return $this->redirectToRoute('app_imports', $built, Response::HTTP_SEE_OTHER);
        }
        $records = $this->screens->history($this->imports->history(self::HISTORY_LIMIT));
        $page = $this->listTable->of($slot, $list, ImportColumns::LIST, 'app_imports', 'imports', $records, $this->screens->historyRow(...), $this->screens->historyField(...), static fn (HistoryRow $row): string => $row->import->originalName().' '.$row->who.' '.$row->target, $this->translator->trans('import.history.search'));

        return $this->render('@Import/index.html.twig', [
            'imports' => $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot)),
            'newTarget' => $this->defaultTarget()?->key(),
            // The move from iDoklad is the owner's, as the invoicing settings are.
            'idoklad' => $this->owner->isOwner(),
        ]);
    }

    #[Route('/imports/new', name: 'app_import_new', methods: ['GET'])]
    public function new(Request $request): Response
    {
        return $this->upload($this->chosenTarget($request->query->getString('target')));
    }

    #[Route('/imports', name: 'app_import_upload', methods: ['POST'])]
    public function store(Request $request): Response
    {
        // A body over post_max_size reaches the controller empty: no token, no file, nothing to act on.
        if (0 === $request->request->count() && 0 === $request->files->count() && $request->server->getInt('CONTENT_LENGTH') > 0) {
            return $this->upload($this->chosenTarget($request->query->getString('target')), ['file' => $this->serverLimit()], null, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->checkToken($request);
        $target = $this->chosenTarget($request->request->getString('target'));
        $file = $request->files->get('file');
        $profile = $request->request->getString('profile');
        $profileId = Id::isValid($profile) ? $profile : null;

        // Every problem of the form at once, each at its field.
        $fileError = null;
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            // The server's own limit (upload_max_filesize) stopped the file, which may be lower than ours.
            $fileError = $file instanceof UploadedFile && \in_array($file->getError(), [\UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE], true) ? $this->serverLimit() : $this->translator->trans('import.upload.missing');
        } elseif ($file->getSize() > self::MAX_UPLOAD_BYTES) {
            $fileError = $this->translator->trans('import.upload.too_large');
        }
        if (!$target instanceof ImportTarget || !$file instanceof UploadedFile || null !== $fileError) {
            $errors = array_filter([
                'target' => $target instanceof ImportTarget ? null : $this->translator->trans('import.upload.target_missing'),
                'file' => $fileError,
            ], static fn (?string $error): bool => null !== $error);

            return $this->upload($target, $errors, $profileId, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $id = $this->start->start($target->key(), $file->getPathname(), $file->getClientOriginalName(), $this->userId(), $profileId);
        } catch (ImportRefused $refused) {
            // The profile chosen is gone (the only refusal of a start); everything else is kept.
            return $this->upload($target, ['profile' => $this->refusal($refused)], null, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->toImport($id);
    }

    #[Route('/imports/{id}', name: 'app_import_show', requirements: ['id' => Requirement::UUID_V7], methods: ['GET'])]
    public function show(string $id, Request $request): Response
    {
        $import = $this->import($id);
        $state = $import->state();
        $editingMapping = ImportState::Checked === $state && 'mapping' === $request->query->getString('step');

        if (ImportScreens::isBusy($state)) {
            return $this->screen('@Import/progress.html.twig', $import);
        }
        if (ImportState::Mapping === $state || $editingMapping) {
            return $this->screen('@Import/mapping.html.twig', $import, $this->screens->mapping($import, editSource: ImportState::Mapping === $state && 'edit' === $request->query->getString('source')), $editingMapping);
        }
        if (ImportState::Checked === $state) {
            // The builder's rows (spec D11) become the working filter of the rows, in their address.
            $built = $this->listTable->built(ListSlot::first($request->query->all()), $this->previewLists->list());
            if (null !== $built) {
                return $this->redirectToRoute('app_import_show', ['id' => $id] + $built, Response::HTTP_SEE_OTHER);
            }

            return $this->checkScreen($import, $request);
        }

        // Opening the summary of one's own import that ended answers its notice.
        if (!$import->seenAt() instanceof \DateTimeImmutable && $import->actorUserId() === $this->actor->userId()) {
            $import->markSeen(\DateTimeImmutable::createFromInterface($this->clock->now()));
            $this->imports->save();
        }

        return $this->screen('@Import/summary.html.twig', $import, $this->screens->summary($import, $request->getLocale()));
    }

    #[Route('/imports/{id}/progress', name: 'app_import_progress', requirements: ['id' => Requirement::UUID_V7], methods: ['GET'])]
    public function progress(string $id): Response
    {
        $import = $this->import($id);
        $response = $this->render('@Import/_progress.html.twig', ['import' => $import, 'progress' => $this->screens->progress($import)]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    #[Route('/imports/{id}/mapping', name: 'app_import_mapping', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function mapping(string $id, Request $request): Response
    {
        $this->checkToken($request);
        $import = $this->import($id);
        $submission = MappingSubmission::read($request, $import);

        try {
            $this->configure->configure($id, $submission->mapping, $submission->options, $submission->profileId, null === $submission->profileId ? $submission->profileName : null);
            $this->checkImport->check($id);
        } catch (ImportRefused $refused) {
            $import = $this->import($id);
            if (!\in_array($import->state(), [ImportState::Mapping, ImportState::Checked], true)) {
                return $this->refused($id, $refused);
            }

            // Shown again as it was sent, with every problem at its field.
            $errors = $this->screens->mappingErrors($import, $submission, $refused, $this->refusal($refused, $import->targetKey()));

            return $this->screen(
                '@Import/mapping.html.twig',
                $import,
                $this->screens->mapping($import, $submission->mapping, $submission->options, $submission->profileName, errors: $errors),
                ImportState::Checked === $import->state(),
                status: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        return $this->toImport($id);
    }

    #[Route('/imports/{id}/source', name: 'app_import_source', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function source(string $id, Request $request): RedirectResponse
    {
        $this->checkToken($request);
        $import = $this->import($id);
        $current = SourceSettings::fromArray($import->sourceSettings());
        $form = $request->request;
        $headerRow = $form->getInt('header_row');
        $delimiter = $form->getString('delimiter');
        $sheet = trim($form->getString('sheet'));
        $settings = new SourceSettings(
            $current->format,
            SourceFormat::Csv === $current->format ? Encoding::tryFrom($form->getString('encoding')) : null,
            SourceFormat::Csv === $current->format && 1 === mb_strlen($delimiter) ? $delimiter : null,
            SourceFormat::Xlsx === $current->format && '' !== $sheet ? $sheet : $current->sheet,
            $headerRow >= 1 && $headerRow <= self::MAX_HEADER_ROW ? $headerRow : null,
        );

        try {
            $this->configure->reread($id, $settings);
        } catch (ImportRefused $refused) {
            return $this->refused($id, $refused);
        }

        return $this->toImport($id);
    }

    #[Route('/imports/{id}/check', name: 'app_import_check', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function check(string $id, Request $request): RedirectResponse
    {
        $this->checkToken($request);
        $this->import($id);

        try {
            $this->checkImport->check($id);
        } catch (ImportRefused $refused) {
            return $this->refused($id, $refused);
        }

        return $this->toImport($id);
    }

    #[Route('/imports/{id}/run', name: 'app_import_run', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function run(string $id, Request $request): Response
    {
        $this->checkToken($request);
        $import = $this->import($id);
        $typed = preg_replace('/\D+/', '', $request->request->getString('confirmation')) ?? '';

        try {
            $this->runImport->run($id, '' === $typed ? null : (int) mb_substr($typed, 0, 9));
        } catch (ImportRefused $refused) {
            if ('import.refused.archive_not_confirmed' === $refused->reason && ImportState::Checked === $import->state()) {
                $import = $this->import($id);

                return $this->checkScreen($import, $request, $this->refusal($refused));
            }

            return $this->refused($id, $refused);
        }

        return $this->toImport($id);
    }

    #[Route('/imports/{id}/cancel', name: 'app_import_cancel', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function cancel(string $id, Request $request): RedirectResponse
    {
        $this->checkToken($request);
        $this->import($id);

        try {
            $this->cancelImport->cancel($id);
        } catch (ImportRefused $refused) {
            return $this->refused($id, $refused);
        }
        // Whoever cancels knows it ended; no notice is needed for it.
        $import = $this->import($id);
        if ($import->actorUserId() === $this->actor->userId()) {
            $import->markSeen(\DateTimeImmutable::createFromInterface($this->clock->now()));
            $this->imports->save();
        }
        if ('upload' === $request->query->getString('then')) {
            return $this->redirectToRoute('app_import_new', ['target' => $import->targetKey()], Response::HTTP_SEE_OTHER);
        }
        $this->addFlash('success', $this->translator->trans('import.flash.cancelled'));

        return $this->toImport($id);
    }

    #[Route('/imports/{id}/undo', name: 'app_import_undo', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function undo(string $id, Request $request): RedirectResponse
    {
        $this->checkToken($request);
        $this->import($id);

        try {
            $this->undoImport->undo($id);
        } catch (ImportRefused $refused) {
            return $this->refused($id, $refused);
        }

        return $this->toImport($id);
    }

    /**
     * The rows that failed, in the format of the uploaded file. The file name
     * carries the import's number only, never the name of the uploaded file.
     */
    #[Route('/imports/{id}/errors', name: 'app_import_errors', requirements: ['id' => Requirement::UUID_V7], methods: ['GET'])]
    public function errors(string $id, Request $request): Response
    {
        $this->import($id);
        $path = tempnam(sys_get_temp_dir(), 'foresi-import-errors-');
        if (false === $path) {
            throw new \RuntimeException('No temporary file for the error file.');
        }

        try {
            $format = $this->errorFile->write($id, $request->getLocale(), $path);
        } catch (ImportRefused $refused) {
            @unlink($path);

            return $this->refused($id, $refused);
        } catch (\Throwable $failure) {
            // Whatever else went wrong, the half-written file does not stay behind.
            @unlink($path);

            throw $failure;
        }

        $response = new BinaryFileResponse($path);
        $response->deleteFileAfterSend();
        $response->headers->set('Content-Type', SourceFormat::Xlsx === $format ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv; charset=utf-8');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, \sprintf('import-%s-errors.%s', $id, $format->value)));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $extra
     */
    private function screen(string $template, Import $import, array $data = [], bool $editingMapping = false, array $extra = [], int $status = Response::HTTP_OK): Response
    {
        $response = $this->render($template, [
            'import' => $import,
            'screen' => $data,
            'stepper' => $this->screens->stepper($import, $editingMapping),
            'crumbs' => $this->screens->crumbs($import->targetKey(), $import),
            'badge' => $this->screens->stateBadge($import->state()),
            'progress' => ImportScreens::isBusy($import->state()) ? $this->screens->progress($import) : null,
            'targetLabel' => $this->screens->targetLabel($import->targetKey()),
            'editingMapping' => $editingMapping,
        ] + $extra);
        $response->setStatusCode($status);

        return $response;
    }

    /**
     * The check of an import: the rows of the outcome chosen are a list with views, the import and
     * the outcome its context (docs/design/list-pages.md, rule 10).
     */
    private function checkScreen(Import $import, Request $request, ?string $confirmationError = null): Response
    {
        $slot = ListSlot::first($request->query->all());
        $text = trim(mb_substr($slot->input()->getString('q'), 0, self::MAX_SEARCH));
        $data = $this->screens->check($import, $request->query->getString('outcome'), $text);
        $rows = null;
        if (null !== $data['preview'] && null !== $data['outcome'] && RowOutcome::Error->value !== $data['outcome']) {
            $list = $this->previewLists->list();
            $context = $this->previewColumns->context($import);
            $row = static fn (ImportRow $row, WorkingState $working): array => ['id' => (string) $row->rowNumber(), 'cells' => $working->display->cells($row)];
            $page = $this->listTable->of($slot, $list, ImportPreviewColumns::LIST, 'app_import_show', 'import-preview', $data['preview']['rows'], $row, static fn (ImportRow $row): int => $row->rowNumber(), static fn (ImportRow $row): string => implode(' ', $row->raw()), $this->translator->trans('import.check.search'), context: static fn (): array => $context, parameters: ['id' => $import->id(), 'outcome' => $data['outcome']]);
            $rows = $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot));
        }

        return $this->screen('@Import/check.html.twig', $import, $data, false, ['rows' => $rows, 'confirmationError' => $confirmationError], null === $confirmationError ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * @param ImportTarget|null     $target null lets the user choose among all targets
     * @param array<string, string> $errors field (target, file, profile) => message
     */
    private function upload(?ImportTarget $target, array $errors = [], ?string $profileId = null, int $status = Response::HTTP_OK): Response
    {
        $profiles = [];
        foreach ($target instanceof ImportTarget ? $this->profiles->forTarget($target->key()) : [] as $profile) {
            $profiles[''] ??= $this->translator->trans('import.upload.profile_none');
            $profiles[$profile->id()] = $profile->name();
        }
        $targets = [];
        foreach ($target instanceof ImportTarget ? [] : $this->targets->all() as $candidate) {
            $targets[''] ??= $this->translator->trans('import.upload.target_choose');
            $targets[$candidate->key()] = $this->screens->targetLabel($candidate->key());
        }
        $response = $this->render('@Import/upload.html.twig', [
            'target' => $target?->key(),
            'targets' => $targets,
            'profiles' => $profiles,
            'profileId' => $profileId ?? '',
            'errors' => $errors,
            'stepper' => ['steps' => $this->screens->steps(), 'current' => 0],
            'crumbs' => $target instanceof ImportTarget ? $this->screens->crumbs($target->key()) : [['label' => $this->translator->trans('import.history.title'), 'href' => $this->generateUrl('app_imports')], ['label' => $this->translator->trans('import.upload.title')]],
        ]);
        $response->setStatusCode($status);

        return $response;
    }

    /** The message for a file the server's PHP limits refused, naming the lower of them. */
    private function serverLimit(): string
    {
        $limits = array_filter([(string) \ini_get('upload_max_filesize'), (string) \ini_get('post_max_size')], static fn (string $limit): bool => '' !== $limit && '0' !== $limit);
        usort($limits, static fn (string $a, string $b): int => self::bytes($a) <=> self::bytes($b));

        return $this->translator->trans('import.upload.server_limit', ['limit' => $limits[0] ?? '?']);
    }

    /** Bytes of a php.ini size such as "8M". */
    private static function bytes(string $size): int
    {
        $number = (int) $size;

        return match (strtoupper(substr(trim($size), -1))) {
            'G' => $number * 1_073_741_824,
            'M' => $number * 1_048_576,
            'K' => $number * 1024,
            default => $number,
        };
    }

    /** Null when none is named and there is more than one to choose from. */
    private function chosenTarget(string $key): ?ImportTarget
    {
        if ('' === $key) {
            return $this->defaultTarget();
        }
        try {
            return $this->targets->get($key);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException();
        }
    }

    /** The target a new import goes into when none is named: the only one, if there is one. */
    private function defaultTarget(): ?ImportTarget
    {
        $all = $this->targets->all();

        return 1 === \count($all) ? $all[0] : null;
    }

    private function import(string $id): Import
    {
        // Fresh: a long-running process (a worker in the same process, a test) may hold an older copy.
        return $this->imports->findFresh($id) ?? throw new NotFoundHttpException();
    }

    private function userId(): string
    {
        return $this->actor->userId() ?? throw new AccessDeniedHttpException();
    }

    private function checkToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::TOKEN, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }

    /**
     * @param string|null $targetKey names the fields of a refusal by their labels, not their keys
     */
    private function refusal(ImportRefused $refused, ?string $targetKey = null): string
    {
        $parameters = $refused->parameters;
        if (null !== $targetKey && isset($parameters['fields'])) {
            $parameters['fields'] = implode(', ', $this->screens->fieldLabels($targetKey, explode(', ', (string) $parameters['fields'])));
        }

        return $this->translator->trans($refused->reason, $parameters);
    }

    private function refused(string $id, ImportRefused $refused): RedirectResponse
    {
        if ('import.refused.not_found' === $refused->reason) {
            throw new NotFoundHttpException();
        }
        $this->addFlash('error', $this->refusal($refused));

        return $this->toImport($id);
    }

    private function toImport(string $id): RedirectResponse
    {
        return $this->redirectToRoute('app_import_show', ['id' => $id], Response::HTTP_SEE_OTHER);
    }
}
