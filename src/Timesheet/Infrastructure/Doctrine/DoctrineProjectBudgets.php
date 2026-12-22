<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Doctrine;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Foresi\Shared\Domain\Id;
use Foresi\Timesheet\Application\BudgetSums;
use Foresi\Timesheet\Application\ProjectBudgetStore;
use Foresi\Timesheet\Domain\ProjectBudgetChange;
use Foresi\Timesheet\Domain\TimeEntry;
use Foresi\Work\Contract\ProjectRef;
use Foresi\Work\Contract\RecordedWork;
use Foresi\Work\Contract\TaskRef;

final readonly class DoctrineProjectBudgets implements ProjectBudgetStore
{
    public function __construct(private EntityManagerInterface $entityManager, private RecordedWork $visibility)
    {
    }

    public function change(string $id): ?ProjectBudgetChange
    {
        return Id::isValid($id) ? $this->entityManager->getRepository(ProjectBudgetChange::class)->findOneBy(['id' => $id]) : null;
    }

    public function changes(ProjectRef $project): array
    {
        /* @var list<ProjectBudgetChange> */
        return $this->entityManager->getRepository(ProjectBudgetChange::class)->findBy(['project' => $project], ['effectiveOn' => 'DESC', 'createdAt' => 'DESC', 'id' => 'DESC']);
    }

    public function budgetMinutes(ProjectRef $project): ?int
    {
        // SUM of no rows is NULL: a project without a change has no budget; one whose changes cancel out has 0.
        $minutes = $this->entityManager->createQueryBuilder()
            ->select('SUM(c.minutes)')
            ->from(ProjectBudgetChange::class, 'c')
            ->where('c.project = :project')
            ->setParameter('project', $project->id())
            ->getQuery()
            ->getSingleScalarResult();

        return null === $minutes ? null : (int) $minutes;
    }

    public function lockedMinutes(ProjectRef $project): int
    {
        $this->entityManager->lock($project, LockMode::PESSIMISTIC_WRITE);

        return $this->budgetMinutes($project) ?? 0;
    }

    public function usedMinutes(ProjectRef $project, bool $billableOnly): int
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('COALESCE(SUM(e.minutes), 0)')
            ->from(TimeEntry::class, 'e')
            ->leftJoin('e.task', 't')
            ->where('e.project = :project')
            ->andWhere('e.deletedAt IS NULL')
            ->andWhere('e.minutes IS NOT NULL')
            ->andWhere('t.id IS NULL OR t.deletedAt IS NULL')
            ->setParameter('project', $project->id());
        if ($billableOnly) {
            $query->andWhere('e.billable = true');
        }

        return (int) $query->getQuery()->getSingleScalarResult();
    }

    public function seenBudgets(): array
    {
        $seen = $this->visibility->seenProjects('p');
        $query = $this->entityManager->createQuery('SELECT p.id AS project, SUM(c.minutes) AS minutes FROM '.ProjectBudgetChange::class.' c JOIN c.project p'.$seen->joins.' WHERE 1 = 1'.$seen->where.' GROUP BY p.id');
        foreach ($seen->parameters as $name => $value) {
            $query->setParameter($name, $value);
        }
        /** @var list<array{project: string, minutes: int|string}> $budgets */
        $budgets = $query->getArrayResult();
        if ([] === $budgets) {
            return [];
        }
        // The time of the same projects, all and billable, as usedMinutes() counts it.
        /** @var list<array{project: string, allMinutes: int|string, billableMinutes: int|string}> $used */
        $used = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(e.project) AS project', 'COALESCE(SUM(e.minutes), 0) AS allMinutes', 'COALESCE(SUM(CASE WHEN e.billable = true THEN e.minutes ELSE 0 END), 0) AS billableMinutes')
            ->from(TimeEntry::class, 'e')
            ->leftJoin('e.task', 't')
            ->where('e.project IN (:projects)')
            ->andWhere('e.deletedAt IS NULL')
            ->andWhere('e.minutes IS NOT NULL')
            ->andWhere('t.id IS NULL OR t.deletedAt IS NULL')
            ->setParameter('projects', array_column($budgets, 'project'))
            ->groupBy('e.project')
            ->getQuery()
            ->getArrayResult();
        $byProject = array_column($used, null, 'project');

        return array_map(static fn (array $budget): BudgetSums => new BudgetSums(
            $budget['project'],
            (int) $budget['minutes'],
            (int) ($byProject[$budget['project']]['allMinutes'] ?? 0),
            (int) ($byProject[$budget['project']]['billableMinutes'] ?? 0),
        ), $budgets);
    }

    public function estimateMinutes(ProjectRef $project): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COALESCE(SUM(t.estimateMinutes), 0)')
            ->from(TaskRef::class, 't')
            ->where('t.project = :project')
            ->andWhere('t.deletedAt IS NULL')
            ->setParameter('project', $project->id())
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function add(ProjectBudgetChange $change): void
    {
        $this->entityManager->persist($change);
    }

    public function remove(ProjectBudgetChange $change): void
    {
        $this->entityManager->remove($change);
    }
}
