<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Integration\Ui\Controller;

use Foresi\Attachment\Application\VisibleAttachments;
use Foresi\Attachment\Domain\Attachment;
use Foresi\Audit\Application\AuditActor;
use Foresi\Identity\Application\OpenToGuest;
use Foresi\Identity\Application\People;
use Foresi\Identity\Application\Person;
use Foresi\Identity\Contract\StaffCheck;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Shared\Application\Field\FieldRefused;
use Foresi\Shared\Application\Field\VisibleFields;
use Foresi\Shared\Application\Format\DurationText;
use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Contract\Field\FieldDefinition;
use Foresi\Shared\Contract\Field\Fields;
use Foresi\Shared\Contract\Refused;
use Foresi\Shared\Domain\Duration;
use Foresi\Shared\Infrastructure\View\FilterSheet;
use Foresi\Ui\Contract\Field\CustomFieldForms;
use Foresi\Ui\Contract\Field\CustomFieldSubmission;
use Foresi\Ui\Contract\Format\FileSize;
use Foresi\Ui\Contract\ListTables;
use Foresi\Ui\Contract\Opens;
use Foresi\Ui\Contract\WorkingState;
use Foresi\Work\Application\Choice;
use Foresi\Work\Application\Comments;
use Foresi\Work\Application\CommentView;
use Foresi\Work\Application\DiscussionFilter;
use Foresi\Work\Application\DiscussionItem;
use Foresi\Work\Application\ManageComments;
use Foresi\Work\Application\ManageNotifications;
use Foresi\Work\Application\ManageTasks;
use Foresi\Work\Application\ManageTaskStars;
use Foresi\Work\Application\MentionCandidate;
use Foresi\Work\Application\TaskDetail;
use Foresi\Work\Application\TaskHistoryEntry;
use Foresi\Work\Application\TaskRow;
use Foresi\Work\Application\TaskTag;
use Foresi\Work\Application\TaskTags;
use Foresi\Work\Application\View\SubtaskLists;
use Foresi\Work\Application\WorkQueries;
use Foresi\Work\Application\WorkRefused;
use Foresi\Work\Contract\Field\TaskExtension;
use Foresi\Work\Contract\WorkScreens;
use Foresi\Work\Domain\Priority;
use Foresi\Work\Domain\Task;
use Foresi\Work\Infrastructure\Attachment\TaskAttachmentAccess;
use Foresi\Work\Infrastructure\Column\SubtaskRow;
use Foresi\Work\Integration\Ui\Column\SubtaskColumns;
use Foresi\Work\Integration\Ui\Slot\TaskPageSlots;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The page of a task, for whoever sees it, a guest included, as the work item
 * view of Jira and the issue view of Linear: the title, the description, the subtasks and the
 * discussion on the left, the properties on the right. Each property is a form
 * of its own that saves when a value is chosen and comes back to the page;
 * the title, the description and one's own comment open their form in place.
 * The discussion is one timeline, oldest first, with the comment box under it
 * as in Linear. The files of the task are listed under the description.
 *
 * The estimate is a property of the panel for the people of the organisation.
 * What other modules keep of the task shows through TaskSlots: facts under the
 * header, and for the people of the organisation the main action of the header,
 * such as a timer, and sections under the subtasks, such as the time logged.
 *
 * A task is deleted from the menu of its page, of its row in the list or of its
 * card on the board, without a question: it goes to the trash of its project,
 * and the message that says so has an Undo, as Gmail and Linear do it. The
 * trash is the staff's: a guest neither deletes nor restores.
 *
 * Opening the page reads the row of the task in one's inbox, as opening an
 * issue does in Linear and GitHub; a link Turbo fetches ahead on hover is
 * not an opening.
 *
 * The custom fields of a task (ADR 0045) are properties of the panel too, under
 * "Additional details", each saved on its own; a new task or subtask asks only
 * for the required ones.
 */
final class TaskController extends AbstractController
{
    public const string ROUTE = WorkScreens::TASK;
    public const string TOKEN = 'work_task';
    /** Deleting and restoring, from every place that offers it. */
    public const string TRASH_TOKEN = 'work_task_trash';
    /** The message of a deletion with its Undo: a message, a label, the URL that restores and the token it sends. */
    public const string UNDO_FLASH = WorkScreens::UNDO_FLASH;
    /** Where a deletion or a restore was asked from, and so where it goes back to. */
    private const array PLACES = ['list', 'board', 'task', 'trash'];
    private const array EDITABLE = ['title', 'description'];
    private const array STATUS_TONES = ['open' => 'gray', 'active' => 'amber', 'done' => 'green', 'closed' => 'gray'];
    /** Shown on the page: the image as a thumbnail, a PDF in a dialog, a video in a player. */
    private const array PREVIEWS = [
        'image/png' => 'image', 'image/jpeg' => 'image', 'image/gif' => 'image', 'image/webp' => 'image',
        'application/pdf' => 'pdf',
        'video/mp4' => 'video', 'video/webm' => 'video', 'video/quicktime' => 'video',
    ];
    /** The download of an attachment by its name: Work reaches the Attachment module through its application layer only. */
    private const string ATTACHMENT_ROUTE = 'app_attachment';
    private const array FILE_ICONS = ['pdf' => 'file-text', 'video' => 'file-video-camera', 'file' => 'file'];
    /** The refusals of a comment's text, told next to its field. */
    private const array COMMENT_TEXT = ['comment_empty', 'comment_too_long'];

    public function __construct(
        private readonly WorkQueries $queries,
        private readonly ManageTasks $tasks,
        private readonly ManageComments $comments,
        private readonly Comments $commentStore,
        private readonly People $people,
        private readonly StaffCheck $staff,
        private readonly AuditActor $actor,
        private readonly InstanceClock $clock,
        private readonly TranslatorInterface $translator,
        private readonly VisibleAttachments $attachments,
        private readonly ManageNotifications $notifications,
        private readonly DurationText $duration,
        private readonly CustomFieldForms $customFields,
        private readonly Fields $fields,
        private readonly VisibleFields $visibleFields,
        private readonly TaskPageSlots $pageSlots,
        private readonly ManageTaskStars $stars,
        private readonly SubtaskLists $subtaskLists,
        private readonly ListTables $listTable,
        private readonly FilterSheet $filterSheet,
        private readonly ?TaskTags $tags = null,
    ) {
    }

    #[OpenToGuest]
    #[Route('/tasks/{id}', name: self::ROUTE, requirements: ['id' => Requirement::UUID_V7], methods: ['GET'])]
    public function show(string $id, Request $request): Response
    {
        $task = $this->detail($id);
        // A row read now: the sheet loads the list under it again once it closes (its unread mark, the count).
        $read = 'prefetch' !== $request->headers->get('X-Sec-Purpose') && $this->notifications->markRead($id);
        $edit = $request->query->getString('edit');
        $editComment = $request->query->getString('edit_comment');
        $slot = ListSlot::first($request->query->all());
        // The builder's rows (spec D11) become the subtasks' working filter, in the task's address.
        $built = $this->listTable->built($slot, $this->subtaskLists->list());
        if (null !== $built) {
            return $this->redirectToRoute(self::ROUTE, $this->taskParameters($id, $request) + $built, Response::HTTP_SEE_OTHER);
        }

        return $this->page(
            $task,
            \in_array($edit, self::EDITABLE, true) ? $edit : null,
            [],
            [],
            editComment: '' === $editComment ? null : $editComment,
            filter: DiscussionFilter::tryFrom($request->query->getString('activity')) ?? DiscussionFilter::All,
            read: $read,
            slot: $slot,
            parameters: $this->taskParameters($id, $request),
        );
    }

    /**
     * The task's address as the page shows it: the activity the discussion is filtered by, kept
     * by the links of its subtasks.
     *
     * @return array<string, string>
     */
    private function taskParameters(string $id, Request $request): array
    {
        $activity = DiscussionFilter::tryFrom($request->query->getString('activity'));

        return ['id' => $id] + (null === $activity || DiscussionFilter::All === $activity ? [] : ['activity' => $activity->value]);
    }

    /**
     * A comment on the task, public unless the Internal switch is on. A text
     * it cannot have is told next to the field, which keeps what was typed.
     */
    #[OpenToGuest]
    #[Route('/tasks/{id}/comments', name: 'app_task_comment_add', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function addComment(string $id, Request $request): Response
    {
        $this->checkToken($request);
        $body = $request->request->getString('body');
        $internal = $request->request->has('internal');
        try {
            return $this->toComment($id, $this->comments->add($id, $body, $internal)->id());
        } catch (WorkRefused $refused) {
            $this->notFoundIfUnknown($refused);
            if (!\in_array($refused->reason, self::COMMENT_TEXT, true)) {
                $this->addFlash('error', $this->translator->trans('work.refused.'.$refused->reason));

                return $this->back($id);
            }

            return $this->page($this->detail($id), null, ['comment' => $body, 'comment_internal' => $internal ? '1' : ''], ['comment' => $this->translator->trans('work.refused.'.$refused->reason)], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    #[OpenToGuest]
    #[Route('/comments/{id}/edit', name: 'app_task_comment_edit', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function editComment(string $id, Request $request): Response
    {
        $this->checkToken($request);
        $taskId = $this->taskOfComment($id);
        $body = $request->request->getString('body');
        try {
            $this->comments->edit($id, $body);
        } catch (WorkRefused $refused) {
            $this->notFoundIfUnknown($refused);
            if (\in_array($refused->reason, self::COMMENT_TEXT, true)) {
                return $this->page($this->detail($taskId), null, ['comment_edit' => $body], ['comment_edit' => $this->translator->trans('work.refused.'.$refused->reason)], Response::HTTP_UNPROCESSABLE_ENTITY, $id);
            }
            $this->addFlash('error', $this->translator->trans('work.refused.'.$refused->reason));
        }

        return $this->toComment($taskId, $id);
    }

    /**
     * The comment stays in its place in the timeline as a note that it was
     * deleted, with no question first: the message says so and undoes it.
     */
    #[OpenToGuest]
    #[Route('/comments/{id}/delete', name: 'app_task_comment_delete', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function deleteComment(string $id, Request $request): RedirectResponse
    {
        $this->checkToken($request);
        $taskId = $this->taskOfComment($id);
        try {
            $this->comments->delete($id);
            $this->addFlash(self::UNDO_FLASH, [
                'message' => $this->translator->trans('work.discussion.trash.deleted'),
                'label' => $this->translator->trans('work.trash.undo'),
                'href' => $this->generateUrl('app_task_comment_restore', ['id' => $id]),
                'token' => self::TOKEN,
            ]);
        } catch (WorkRefused $refused) {
            $this->notFoundIfUnknown($refused);
            $this->addFlash('error', $this->translator->trans('work.refused.'.$refused->reason));
        }

        return $this->toComment($taskId, $id);
    }

    /**
     * Brings a deleted comment back in its place in the timeline.
     */
    #[OpenToGuest]
    #[Route('/comments/{id}/restore', name: 'app_task_comment_restore', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function restoreComment(string $id, Request $request): RedirectResponse
    {
        $this->checkToken($request);
        $taskId = $this->taskOfComment($id);
        try {
            $this->comments->restore($id);
            $this->addFlash('success', $this->translator->trans('work.discussion.trash.restored'));
        } catch (WorkRefused $refused) {
            $this->notFoundIfUnknown($refused);
            $this->addFlash('error', $this->translator->trans('work.refused.'.$refused->reason));
        }

        return $this->toComment($taskId, $id);
    }

    /**
     * Puts the task in the trash with its subtasks and goes back to the list
     * or the board it was deleted from; from its own page, to the list of its
     * project. The message says so and undoes it.
     */
    #[Route('/tasks/{id}/delete', name: 'app_task_delete', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function delete(string $id, Request $request): RedirectResponse
    {
        $this->denyUnlessStaff();
        $this->checkToken($request, self::TRASH_TOKEN);
        $from = $this->place($request);
        $projectId = $this->detail($id)->task->projectId;
        try {
            $task = $this->tasks->delete($id);
        } catch (WorkRefused $refused) {
            $this->notFoundIfUnknown($refused);
            $this->addFlash('error', $this->translator->trans('work.refused.'.$refused->reason));

            return 'task' === $from ? $this->back($id) : $this->toPlace($from, $projectId);
        }
        $back = 'task' === $from ? 'list' : $from;
        $this->addFlash(self::UNDO_FLASH, [
            'message' => $this->translator->trans('work.trash.deleted', ['title' => $task->title()]),
            'label' => $this->translator->trans('work.trash.undo'),
            'href' => $this->generateUrl('app_task_restore', ['id' => $id, 'from' => $back]),
            'token' => self::TRASH_TOKEN,
        ]);

        return $this->toPlace($back, $projectId);
    }

    /**
     * Takes the task out of the trash, with its task when it is a subtask, and
     * goes back to where it was asked: the trash, or the list or board whose
     * message undid a deletion.
     */
    #[Route('/tasks/{id}/restore', name: 'app_task_restore', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function restore(string $id, Request $request): RedirectResponse
    {
        $this->denyUnlessStaff();
        $this->checkToken($request, self::TRASH_TOKEN);
        $from = $this->place($request);
        try {
            $task = $this->tasks->restore($id);
        } catch (WorkRefused $refused) {
            $this->notFoundIfUnknown($refused);
            $this->addFlash('error', $this->translator->trans('work.refused.'.$refused->reason));
            // The trash says which project it is; nothing else of the task is shown to whom it is refused.
            $project = $request->request->getString('project');

            return 1 === preg_match('/^'.Requirement::UUID_V7.'$/D', $project) ? $this->toPlace($from, $project) : $this->redirectToRoute(ProjectController::ROUTE, status: Response::HTTP_SEE_OTHER);
        }
        $this->addFlash('success', $this->translator->trans('work.trash.restored', ['title' => $task->title()]));

        return 'task' === $from ? $this->back($id) : $this->toPlace($from, $task->project()->id());
    }

    /**
     * The people a comment or the description of the task can mention, for the
     * list the Markdown editor opens after "@". A task one cannot see answers 404.
     */
    #[OpenToGuest]
    #[Route('/tasks/{id}/mention-candidates', name: 'app_task_mention_candidates', requirements: ['id' => Requirement::UUID_V7], methods: ['GET'])]
    public function mentionCandidates(string $id): JsonResponse
    {
        $candidates = $this->queries->mentionCandidates($id) ?? throw new NotFoundHttpException();

        return $this->json(['results' => array_map(static fn (MentionCandidate $candidate): array => [
            'id' => $candidate->id,
            'name' => $candidate->name,
            'initials' => $candidate->initials,
        ], $candidates)]);
    }

    /**
     * A title it cannot have is told next to the field, which keeps what was typed.
     */
    #[OpenToGuest]
    #[Route('/tasks/{id}/title', name: 'app_task_title', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function title(string $id, Request $request): Response
    {
        $this->checkToken($request);
        $title = trim($request->request->getString('title'));
        $error = null;
        if ('' === $title) {
            $error = $this->translator->trans('work.task.error.title_required');
        } else {
            try {
                $this->tasks->rename($id, $title);

                return $this->back($id);
            } catch (WorkRefused $refused) {
                $this->notFoundIfUnknown($refused);
                $error = $this->translator->trans('work.refused.'.$refused->reason);
            }
        }

        return $this->page($this->detail($id), 'title', ['title' => $title], ['title' => $error], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    #[OpenToGuest]
    #[Route('/tasks/{id}/description', name: 'app_task_description', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function description(string $id, Request $request): RedirectResponse
    {
        $description = $request->request->getString('description');

        return $this->save($id, $request, fn () => $this->tasks->describe($id, $description));
    }

    #[OpenToGuest]
    #[Route('/tasks/{id}/status', name: 'app_task_status', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function status(string $id, Request $request): RedirectResponse
    {
        $status = $request->request->getString('status');

        return $this->save($id, $request, fn () => $this->tasks->changeStatus($id, $status));
    }

    #[OpenToGuest]
    #[Route('/tasks/{id}/responsible', name: 'app_task_responsible', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function responsible(string $id, Request $request): RedirectResponse
    {
        $responsible = $request->request->getString('responsible');

        return $this->save($id, $request, fn () => $this->tasks->assign($id, '' === $responsible ? null : $responsible));
    }

    /**
     * A date, or none: the clear button empties it.
     */
    #[OpenToGuest]
    #[Route('/tasks/{id}/due', name: 'app_task_due', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function due(string $id, Request $request): RedirectResponse
    {
        $value = $request->request->has('clear') ? '' : trim($request->request->getString('due'));

        return $this->save($id, $request, function () use ($id, $value): void {
            $due = '' === $value ? null : \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if (false === $due || ($due instanceof \DateTimeImmutable && $due->format('Y-m-d') !== $value)) {
                $this->addFlash('error', $this->translator->trans('work.task.error.due'));

                return;
            }
            $this->tasks->setDue($id, $due);
        });
    }

    /**
     * The time the task should take, typed as a duration; the clear button takes it away.
     */
    #[Route('/tasks/{id}/estimate', name: 'app_task_estimate', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function estimate(string $id, Request $request): RedirectResponse
    {
        $text = $request->request->has('clear') ? '' : trim($request->request->getString('estimate'));

        return $this->save($id, $request, function () use ($id, $text): void {
            try {
                $minutes = '' === $text ? null : Duration::parse($text, Task::MAX_ESTIMATE_MINUTES)->minutes;
            } catch (\DomainException) {
                $this->addFlash('error', $this->translator->trans('work.refused.estimate'));

                return;
            }
            $this->tasks->setEstimate($id, $minutes);
        });
    }

    #[OpenToGuest]
    #[Route('/tasks/{id}/priority', name: 'app_task_priority', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function priority(string $id, Request $request): RedirectResponse
    {
        $priority = Priority::tryFrom($request->request->getString('priority'));

        return $this->save($id, $request, function () use ($id, $priority): void {
            $this->tasks->prioritise($id, $priority ?? throw new WorkRefused('unknown'));
        });
    }

    /**
     * The tags of the firm to tick, saved together: a dialog over the task, or a page of its own
     * (spec 36.18). A name in "create" is a new tag, ticked with the others; only the staff create
     * tags, which the Tags module holds to, as it holds a name to be one tag whatever its case.
     */
    #[OpenToGuest]
    #[Route('/tasks/{id}/tags', name: 'app_task_tags', requirements: ['id' => Requirement::UUID_V7], methods: ['GET', 'POST'])]
    public function tags(string $id, Request $request): Response
    {
        $tags = $this->tags ?? throw $this->createNotFoundException();
        if ($request->isMethod('POST')) {
            $ticked = array_values(array_filter($request->request->all('tags'), \is_string(...)));
            $create = trim($request->request->getString('create'));

            return $this->save($id, $request, function () use ($id, $ticked, $create): void {
                try {
                    // An id names its tag, any other value a name: the ticked and the new one in one change.
                    $this->tasks->changeTags($id, null, '' === $create ? $ticked : [...$ticked, $create]);
                } catch (Refused $refused) {
                    if ($refused instanceof WorkRefused) {
                        throw $refused;
                    }
                    $this->addFlash('error', $this->translator->trans('work.task.tags_refused.'.$refused->reason()));
                }
            });
        }
        $task = $this->detail($id);

        return $this->render('@Work/task/tags.html.twig', [
            'task' => $task,
            'tags' => $tags->all(),
            'checked' => array_map(static fn (TaskTag $tag): string => $tag->id, $task->task->tags),
            'canCreate' => $this->staff->isStaff(),
        ]);
    }

    #[OpenToGuest]
    #[Route('/tasks/{id}/section', name: 'app_task_section', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function section(string $id, Request $request): RedirectResponse
    {
        $section = $request->request->getString('section');

        return $this->save($id, $request, fn () => $this->tasks->moveToSection($id, '' === $section ? null : $section));
    }

    #[OpenToGuest]
    #[Route('/tasks/{id}/watch', name: 'app_task_watch', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function watch(string $id, Request $request): RedirectResponse
    {
        return $this->save($id, $request, fn () => $this->tasks->watch($id, $this->myMembership() ?? throw new WorkRefused('watcher')));
    }

    #[OpenToGuest]
    #[Route('/tasks/{id}/unwatch', name: 'app_task_unwatch', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function unwatch(string $id, Request $request): RedirectResponse
    {
        return $this->save($id, $request, function () use ($id): void {
            $me = $this->myMembership();
            if (null !== $me) {
                $this->tasks->unwatch($id, $me);
            }
        });
    }

    /**
     * The person puts the task on My priorities, at its end (plan 37.2).
     */
    #[OpenToGuest]
    #[Route('/tasks/{id}/star', name: 'app_task_star', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function star(string $id, Request $request): RedirectResponse
    {
        return $this->save($id, $request, fn () => $this->stars->star($id));
    }

    #[OpenToGuest]
    #[Route('/tasks/{id}/unstar', name: 'app_task_unstar', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function unstar(string $id, Request $request): RedirectResponse
    {
        return $this->save($id, $request, fn () => $this->stars->unstar($id));
    }

    /**
     * A starred task moves before another of My priorities, or to its end: a row dropped by
     * its grip (JSON) or Move up and Move down of its menu (a form).
     */
    #[OpenToGuest]
    #[Route('/tasks/{id}/star/move', name: 'app_task_star_move', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function moveStar(string $id, Request $request): Response
    {
        $before = $request->request->getString('beforeTaskId');
        $change = fn () => $this->stars->move($id, '' === $before ? null : $before);
        if (!\in_array('application/json', $request->getAcceptableContentTypes(), true)) {
            return $this->save($id, $request, $change);
        }
        $this->checkToken($request);
        try {
            $change();
        } catch (WorkRefused $refused) {
            return $this->json(['error' => $this->translator->trans('work.refused.'.$refused->reason)], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Another person follows the task.
     */
    #[OpenToGuest]
    #[Route('/tasks/{id}/watchers', name: 'app_task_watchers', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function watchers(string $id, Request $request): RedirectResponse
    {
        $person = $request->request->getString('person');

        return $this->save($id, $request, function () use ($id, $person): void {
            if ('' !== $person) {
                $this->tasks->watch($id, $person);
            }
        });
    }

    /**
     * One custom field of the task (ADR 0045), saved on its own as the other properties
     * are; a value the field does not take, or a field hidden from a guest, is refused
     * and told on the page.
     */
    #[OpenToGuest]
    #[Route('/tasks/{id}/fields/{key}', name: 'app_task_custom_field', requirements: ['id' => Requirement::UUID_V7, 'key' => '[a-z0-9_]+'], methods: ['POST'])]
    public function customField(string $id, string $key, Request $request): RedirectResponse
    {
        if (!$this->fields->definition(TaskExtension::RECORD, $key) instanceof FieldDefinition) {
            throw new NotFoundHttpException();
        }

        return $this->save($id, $request, function () use ($id, $key, $request): void {
            $custom = $this->customFields->read(TaskExtension::RECORD, $request, false, key: $key);
            if (!$custom->valid()) {
                $this->addFlash('error', implode(' ', $custom->errors));

                return;
            }
            try {
                // A field the person does not see is not read from the form; the write refuses it.
                $this->tasks->setCustomField($id, $key, $custom->parsed[$key] ?? null);
            } catch (FieldRefused $refused) {
                $this->addFlash('error', $this->translator->trans($refused->translationKey));
            }
        });
    }

    /**
     * A new subtask by its title, in the section of its task: a dialog over
     * the task (the same URL is a page of its own) that goes back to its
     * subtasks. A subtask has none, nor has a task of an archived project.
     */
    #[OpenToGuest]
    #[Route('/tasks/{id}/subtasks/new', name: 'app_task_subtask_new', requirements: ['id' => Requirement::UUID_V7], methods: ['GET', 'POST'])]
    public function newSubtask(string $id, Request $request): Response
    {
        $task = $this->detail($id);
        $subtasks = $this->generateUrl(self::ROUTE, ['id' => $id, '_fragment' => 'task-subtasks-title']);
        if ($task->parent instanceof Choice || $task->projectArchived) {
            $this->addFlash('error', $this->translator->trans('work.refused.'.($task->projectArchived ? 'archived' : 'parent')));

            return $this->back($id);
        }
        $title = '';
        $error = null;
        $custom = null;
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $title = trim($request->request->getString('title'));
            // The short dialog asks for the required custom fields only; the subtask's sidebar has the others.
            $custom = $this->customFields->read(TaskExtension::RECORD, $request, true, true);
            if ('' === $title) {
                $error = $this->translator->trans('work.task.error.title_required');
            } elseif ($custom->valid()) {
                try {
                    $this->tasks->create($task->task->projectId, $title, $task->task->sectionId, $id, customFields: $custom->parsed);
                    $this->addFlash('success', $this->translator->trans('work.task.subtask_added', ['title' => $title]));

                    return $this->redirect($subtasks, Response::HTTP_SEE_OTHER);
                } catch (WorkRefused $refused) {
                    $this->notFoundIfUnknown($refused);
                    $error = $this->translator->trans('work.refused.'.$refused->reason);
                } catch (FieldRefused $refused) {
                    $custom = $custom->refused($refused->key, $this->translator->trans($refused->translationKey));
                }
            }
        }

        return $this->render('@Work/task/subtask_new.html.twig', [
            'task' => $task,
            'values' => ['title' => $title],
            'errors' => null === $error ? [] : ['title' => $error],
            'customValues' => $custom?->values,
            'customErrors' => $custom->errors ?? [],
        ], new Response(status: null === $error && (!$custom instanceof CustomFieldSubmission || $custom->valid()) ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * Runs the change of one property and goes back to the task, or to the list,
     * the board or My tasks it was changed from (Ui:InlineEdit); a refusal is told there.
     *
     * @param callable(): mixed $change
     */
    private function save(string $id, Request $request, callable $change): RedirectResponse
    {
        $this->checkToken($request);
        try {
            $change();
        } catch (WorkRefused $refused) {
            $this->notFoundIfUnknown($refused);
            $this->addFlash('error', $this->translator->trans('work.refused.'.$refused->reason));
        }
        $return = $this->returnPath($request->request->getString('return'));

        return null === $return ? $this->back($id) : $this->redirect($return, Response::HTTP_SEE_OTHER);
    }

    /**
     * The page a property was changed from, with its filters: the list or the
     * board of a project, the list of all tasks or My tasks. Anything else is the task page (null).
     */
    private function returnPath(string $return): ?string
    {
        $parts = parse_url($return);
        if ('' === $return || !\is_array($parts) || isset($parts['scheme']) || isset($parts['host']) || isset($parts['user']) || isset($parts['fragment'])) {
            return null;
        }
        $path = $parts['path'] ?? '';
        $place = \in_array($path, [$this->generateUrl(MyTasksController::ROUTE), $this->generateUrl(TaskListController::ROUTE)], true)
            || (1 === preg_match('#^/projects/('.Requirement::UUID_V7.')(/board)?$#D', $path, $match)
                && $path === $this->generateUrl(isset($match[2]) ? ProjectController::BOARD_ROUTE : ProjectController::PROJECT_ROUTE, ['id' => $match[1]]));
        if (!$place || 1 === preg_match('/[\x00-\x20\\\\]/', $return)) {
            return null;
        }

        return $return;
    }

    /**
     * @param array<string, string>      $values     what was typed into the open form
     * @param array<string, string|null> $errors     by field
     * @param array<string, string>      $parameters the task's address, which the subtasks' links keep
     */
    private function page(
        TaskDetail $task,
        ?string $edit,
        array $values,
        array $errors,
        int $status = Response::HTTP_OK,
        ?string $editComment = null,
        DiscussionFilter $filter = DiscussionFilter::All,
        bool $read = false,
        ?ListSlot $slot = null,
        array $parameters = [],
    ): Response {
        $people = $this->people->all();
        $seeds = array_column(array_map(static fn (Person $person): array => [$person->membershipId, $person->userId], $people), 1, 0);
        $me = $this->myMembership();
        $tags = $this->tags?->all() ?? [];
        $watching = array_map(static fn (Choice $watcher): string => $watcher->id, $task->watchers);
        $row = $task->task;

        // Only someone who sees the task can be responsible for it or follow it.
        $responsibles = [];
        foreach ($task->people as $person) {
            $responsibles[$person->id] = ['value' => $person->id, 'name' => $person->name, 'seed' => $seeds[$person->id] ?? $person->id, 'user' => $seeds[$person->id] ?? null];
        }
        // Someone no longer active stays shown as long as the task is theirs.
        if (null !== $row->responsibleId && !isset($responsibles[$row->responsibleId])) {
            $responsibles[$row->responsibleId] = ['value' => $row->responsibleId, 'name' => $row->responsibleName ?? '', 'seed' => $seeds[$row->responsibleId] ?? $row->responsibleId, 'user' => $seeds[$row->responsibleId] ?? null];
        }
        $candidates = ['' => $this->translator->trans('work.task.watchers.choose')];
        foreach ($task->people as $person) {
            if (!\in_array($person->id, $watching, true)) {
                $candidates[$person->id] = $person->name;
            }
        }
        $statuses = [];
        foreach ($task->statuses as $choice) {
            $statuses[$choice->id] = $choice->name;
        }
        // No section only for whom the whole project is open; the section of the task stays offered.
        $sections = $task->projectOpen ? ['' => $this->translator->trans('work.list.no_section')] : [];
        foreach ($task->sections as $choice) {
            $sections[$choice->id] = $choice->name;
        }
        if (null !== $row->sectionId && !isset($sections[$row->sectionId])) {
            $sections[$row->sectionId] = $task->sectionName ?? '';
        }
        $priorities = [];
        foreach (Priority::cases() as $priority) {
            $priorities[$priority->value] = $this->translator->trans('work.priority.'.$priority->value);
        }

        $names = array_column(array_map(static fn (Person $person): array => [$person->userId, $person->name], $people), 1, 0);
        $discussion = $this->queries->discussion($row->id, $filter) ?? [];
        $editable = array_filter($discussion, static fn (DiscussionItem $item): bool => $item->comment instanceof CommentView && $item->comment->canEdit && $item->comment->id === $editComment);

        return $this->render('@Work/task/show.html.twig', [
            'read' => $read,
            'task' => $task,
            'edit' => $edit,
            'values' => $values + ['title' => $row->title, 'description' => $task->description, 'comment' => '', 'comment_internal' => ''],
            'errors' => array_filter($errors, \is_string(...)),
            'statusTone' => self::STATUS_TONES[$row->statusType->value],
            'headerFacts' => $this->pageSlots->headerFacts($row->id, $row->projectId),
            // What other modules add for the organisation, as internal comments are: a guest sees none of it.
            ...($task->manageable ? $this->pageSlots->internal($row->id, $row->projectId) : ['headerActions' => [], 'slotSections' => []]),
            'statuses' => $statuses,
            'responsibles' => array_values($responsibles),
            'priorities' => $priorities,
            'sections' => $sections,
            'candidates' => $candidates,
            'watchers' => array_map(static fn (Choice $watcher): array => [
                'name' => $watcher->name,
                'seed' => $seeds[$watcher->id] ?? $watcher->id,
                'user' => $seeds[$watcher->id] ?? null,
            ], $task->watchers),
            'watching' => null !== $me && \in_array($me, $watching, true),
            'canWatch' => null !== $me,
            // The tags, only where the Tags module is installed.
            'tagsOn' => $this->tags instanceof TaskTags,
            'hasTags' => [] !== $tags,
            'tagOptions' => array_map(static fn (TaskTag $tag): array => ['value' => $tag->id, 'label' => $tag->name, 'tone' => $tag->colour], $tags),
            'canCreateTags' => $this->staff->isStaff(),
            // The custom fields the person sees, each a form of the sidebar (only those open to guests for a guest).
            'customFieldKeys' => array_map(static fn (FieldDefinition $definition): string => $definition->key, $this->visibleFields->definitions(TaskExtension::RECORD)),
            'subtasks' => null === $row->parentId ? $this->subtaskTable($row, $seeds, $slot ?? ListSlot::first([]), [] === $parameters ? ['id' => $row->id] : $parameters) : null,
            'subtaskCount' => \count($row->subtasks),
            'filter' => $filter->value,
            'filters' => array_map(fn (DiscussionFilter $case): array => [
                'label' => $this->translator->trans('work.discussion.filter.'.$case->value),
                'href' => $this->generateUrl(self::ROUTE, DiscussionFilter::All === $case ? ['id' => $row->id] : ['id' => $row->id, 'activity' => $case->value]).'#task-discussion-title',
                'active' => $case === $filter,
            ], DiscussionFilter::cases()),
            'discussion' => array_map(fn (DiscussionItem $item): array => $item->comment instanceof CommentView
                ? ['comment' => $this->commentItem($item->comment, $seeds)]
                : ['step' => $this->timelineItem($item->step ?? throw new \LogicException('A step.'))], $discussion),
            'editComment' => [] === $editable ? null : $editComment,
            'createdAt' => $task->createdAt->format($this->translator->trans('format.datetime')),
            'dueValue' => $row->dueOn?->format('Y-m-d') ?? '',
            'attachments' => array_map(fn (Attachment $file): array => $this->attachmentItem($file, $names), $this->attachments->of(TaskAttachmentAccess::KIND, $row->id)),
            'deletedAttachments' => array_map(fn (Attachment $file): array => $this->deletedAttachmentItem($file, $names), $this->attachments->deletedOf(TaskAttachmentAccess::KIND, $row->id)),
            'attachmentKind' => TaskAttachmentAccess::KIND,
            // The estimate is the organisation's, as the time against it: a guest neither sees nor sets it.
            'estimable' => $task->manageable,
            'estimateValue' => null === $task->estimateMinutes ? '' : $this->duration->shown($task->estimateMinutes),
        ], new Response(status: $status));
    }

    /**
     * The subtasks of a task as a list with views (docs/design/list-pages.md, rule 10).
     *
     * @param array<string, string> $seeds      user ids by membership id, for the avatar colours
     * @param array<string, string> $parameters the task's address
     *
     * @return array<string, mixed>
     */
    private function subtaskTable(TaskRow $task, array $seeds, ListSlot $slot, array $parameters): array
    {
        $today = $this->clock->today()->format('Y-m-d');
        $records = array_map(function (TaskRow $subtask) use ($seeds, $today): SubtaskRow {
            $due = null;
            if ($subtask->dueOn instanceof \DateTimeImmutable) {
                $date = $subtask->dueOn->format($this->translator->trans('format.date'));
                $due = !$subtask->done && $subtask->dueOn->format('Y-m-d') < $today
                    ? ['text' => $this->translator->trans('work.list.overdue', ['date' => $date]), 'tone' => 'red']
                    : $date;
            }
            $responsible = $subtask->responsibleId;

            return new SubtaskRow($subtask, self::STATUS_TONES[$subtask->statusType->value], null === $responsible ? null : $seeds[$responsible] ?? $responsible, null === $responsible ? null : $seeds[$responsible] ?? null, $due);
        }, $task->subtasks);
        $row = fn (SubtaskRow $record, WorkingState $working): array => [
            'id' => $record->task->id,
            'href' => $this->generateUrl(self::ROUTE, ['id' => $record->task->id]),
            'opens' => Opens::SHEET,
            'label' => $record->task->title,
            // A phone hides the columns of who and when: the line under the title says them, and lets a long title wrap.
            'secondary' => implode(' · ', array_filter([$record->task->responsibleName ?? $this->translator->trans('work.task.nobody'), \is_array($record->due) ? $record->due['text'] : $record->due], \is_string(...))),
            'cells' => $working->display->cells($record),
        ];
        $valueOf = static fn (SubtaskRow $record, string $field): mixed => match ($field) {
            SubtaskLists::TITLE => $record->task->title,
            SubtaskLists::DONE => $record->task->done,
            SubtaskLists::RESPONSIBLE => $record->task->responsibleName ?? '',
            SubtaskLists::DUE => $record->task->dueOn,
            default => null,
        };
        $list = $this->subtaskLists->list();
        $page = $this->listTable->of($slot, $list, SubtaskColumns::LIST, self::ROUTE, 'task-subtasks', $records, $row, $valueOf, static fn (SubtaskRow $record): string => $record->task->title, $this->translator->trans('work.task.subtask_search'), parameters: $parameters);

        return $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot));
    }

    /**
     * A file of the task as its list shows it.
     *
     * @param array<string, string> $names the names of the people by user id
     *
     * @return array<string, mixed>
     */
    private function attachmentItem(Attachment $file, array $names): array
    {
        $preview = self::PREVIEWS[$file->mediaType()] ?? 'file';

        return [
            'id' => $file->id(),
            'url' => $this->generateUrl(self::ATTACHMENT_ROUTE, ['id' => $file->id()]),
            'name' => $file->fileName(),
            'size' => FileSize::format($file->size(), $this->translator->getLocale()),
            'preview' => $preview,
            'icon' => self::FILE_ICONS[$preview] ?? null,
            'uploader' => $names[$file->uploadedBy()] ?? null,
            'time' => $file->createdAt()->format($this->translator->trans('format.datetime')),
            'datetime' => $file->createdAt()->format(\DATE_ATOM),
            'canDelete' => $this->attachments->canDelete($file),
        ];
    }

    /**
     * A deleted file of the task as its deleted files show it, for a restore.
     *
     * @param array<string, string> $names the names of the people by user id
     *
     * @return array<string, mixed>
     */
    private function deletedAttachmentItem(Attachment $file, array $names): array
    {
        $deletedAt = $file->deletedAt() ?? throw new \LogicException('A deleted file.');

        return [
            'id' => $file->id(),
            'name' => $file->fileName(),
            'size' => FileSize::format($file->size(), $this->translator->getLocale()),
            'deletedBy' => $names[$file->deletedBy() ?? ''] ?? null,
            'time' => $deletedAt->format($this->translator->trans('format.datetime')),
            'datetime' => $deletedAt->format(\DATE_ATOM),
        ];
    }

    /**
     * @param array<string, string> $seeds the user ids of the people by membership id
     *
     * @return array<string, mixed>
     */
    private function commentItem(CommentView $comment, array $seeds): array
    {
        $authorUser = null === $comment->authorId ? null : $seeds[$comment->authorId] ?? null;

        $format = $this->translator->trans('format.datetime');

        return [
            'id' => $comment->id,
            'author' => $comment->authorName,
            // The user id of the author, whose photo and colour the avatar shows; null for someone gone.
            'authorUser' => $authorUser,
            'text' => $comment->text,
            'html' => $comment->html,
            'internal' => $comment->internal,
            'time' => $comment->createdAt->format($format),
            'datetime' => $comment->createdAt->format(\DATE_ATOM),
            'edited' => $comment->editedAt?->format($format),
            'deleted' => $comment->deleted,
            'canEdit' => $comment->canEdit,
            'canDelete' => $comment->canDelete,
            'canRestore' => $comment->canRestore,
        ];
    }

    /**
     * One step of the history: who did it, and what changed in words.
     *
     * @return array{time: string, datetime: string, icon: string, text: string}
     */
    private function timelineItem(TaskHistoryEntry $entry): array
    {
        $parts = [];
        $icon = 'plus';
        if (TaskHistoryEntry::CREATED === $entry->event) {
            $parts[] = $this->translator->trans('work.history.created');
        } else {
            $nobody = $this->translator->trans('work.task.nobody');
            $none = $this->translator->trans('work.history.none');
            if ($entry->statusChanged) {
                $parts[] = $this->translator->trans('work.history.status', ['from' => $entry->statusFrom ?? $none, 'to' => $entry->statusTo ?? $none]);
            }
            if ($entry->reassigned) {
                $parts[] = $this->translator->trans('work.history.responsible', ['from' => $entry->assignedFrom ?? $nobody, 'to' => $entry->assignedTo ?? $nobody]);
            }
            if ($entry->dueChanged) {
                $parts[] = $this->translator->trans('work.history.due', [
                    'from' => $entry->dueFrom?->format($this->translator->trans('format.date')) ?? $this->translator->trans('work.history.no_date'),
                    'to' => $entry->dueTo?->format($this->translator->trans('format.date')) ?? $this->translator->trans('work.history.no_date'),
                ]);
            }
            if ($entry->priorityFrom instanceof Priority && $entry->priorityTo instanceof Priority) {
                $parts[] = $this->translator->trans('work.history.priority', ['from' => $this->translator->trans('work.priority.'.$entry->priorityFrom->value), 'to' => $this->translator->trans('work.priority.'.$entry->priorityTo->value)]);
            }
            if ([] !== $entry->fields) {
                $parts[] = $this->translator->trans('work.history.fields', ['fields' => implode(', ', array_map(fn (string $key): string => $this->translator->trans($key), $entry->fields))]);
            }
            foreach (['watchers_added' => $entry->watchersAdded, 'watchers_removed' => $entry->watchersRemoved, 'tags_added' => $entry->tagsAdded, 'tags_removed' => $entry->tagsRemoved] as $key => $names) {
                if ([] !== $names) {
                    $parts[] = $this->translator->trans('work.history.'.$key, ['count' => \count($names), 'names' => implode(', ', $names)]);
                }
            }
            if (null !== $entry->madePrivate) {
                $parts[] = $this->translator->trans('work.history.private.tasks.'.($entry->madePrivate ? 'closed' : 'opened'));
            }
            foreach (['shared' => $entry->sharedWith, 'unshared' => $entry->unsharedWith] as $key => $names) {
                if ([] !== $names) {
                    $parts[] = $this->translator->trans('work.history.'.$key, ['names' => implode(', ', $names)]);
                }
            }
            $icon = match (true) {
                null !== $entry->madePrivate => 'lock',
                [] !== $entry->sharedWith => 'user-plus',
                [] !== $entry->unsharedWith => 'users',
                $entry->statusChanged => 'refresh-cw',
                $entry->reassigned => 'user',
                [] !== $entry->fields, $entry->dueChanged, $entry->priorityFrom instanceof Priority => 'pencil',
                [] !== $entry->watchersAdded || [] !== $entry->watchersRemoved => 'users',
                default => 'tag',
            };
        }

        return [
            'time' => $entry->occurredAt->format($this->translator->trans('format.datetime')),
            'datetime' => $entry->occurredAt->format(\DATE_ATOM),
            'icon' => $icon,
            'text' => $this->translator->trans('work.history.entry', [
                'who' => $entry->userName ?? $this->translator->trans('work.history.system'),
                'what' => implode('; ', $parts),
            ]),
        ];
    }

    private function detail(string $id): TaskDetail
    {
        return $this->queries->task($id) ?? throw new NotFoundHttpException();
    }

    private function myMembership(): ?string
    {
        $userId = $this->actor->userId();

        return null === $userId ? null : $this->people->membershipOf($userId)?->id();
    }

    /**
     * The task of a comment the person may see.
     */
    private function taskOfComment(string $id): string
    {
        $taskId = $this->commentStore->comment($id)?->task()->id() ?? throw new NotFoundHttpException();
        $this->detail($taskId);

        return $taskId;
    }

    private function toComment(string $taskId, string $commentId): RedirectResponse
    {
        return $this->redirectToRoute(self::ROUTE, ['id' => $taskId, '_fragment' => 'comment-'.$commentId], Response::HTTP_SEE_OTHER);
    }

    /**
     * @return value-of<self::PLACES>
     */
    private function place(Request $request): string
    {
        $from = $request->request->getString('from', $request->query->getString('from'));

        return \in_array($from, self::PLACES, true) ? $from : 'list';
    }

    private function toPlace(string $place, string $projectId): RedirectResponse
    {
        return $this->redirectToRoute(match ($place) {
            'board' => ProjectController::BOARD_ROUTE,
            'trash' => ProjectController::TRASH_ROUTE,
            default => ProjectController::PROJECT_ROUTE,
        }, ['id' => $projectId], Response::HTTP_SEE_OTHER);
    }

    private function back(string $id): RedirectResponse
    {
        return $this->redirectToRoute(self::ROUTE, ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    private function notFoundIfUnknown(WorkRefused $refused): void
    {
        if ('unknown' === $refused->reason) {
            throw new NotFoundHttpException($refused->getMessage(), $refused);
        }
    }

    private function denyUnlessStaff(): void
    {
        if (!$this->staff->isStaff()) {
            throw new AccessDeniedHttpException('Only the staff work on the tasks of the organisation.');
        }
    }

    private function checkToken(Request $request, string $id = self::TOKEN): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }
}
