<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Timesheet\Application\ProjectTimeSettingStore;
use Foresi\Timesheet\Domain\ProjectTimeFields;
use Foresi\Timesheet\Domain\ProjectTimeSetting;
use Foresi\Work\Contract\ProjectRef;

final readonly class DoctrineProjectTimeSettings implements ProjectTimeSettingStore
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function setting(ProjectRef $project): ?ProjectTimeSetting
    {
        return $this->entityManager->getRepository(ProjectTimeSetting::class)->findOneBy(['project' => $project]);
    }

    public function settingsOf(array $projects): array
    {
        $settings = [];
        foreach (array_chunk($projects, 1000) as $chunk) {
            /** @var list<ProjectTimeSetting> $found */
            $found = $this->entityManager->createQuery('SELECT s FROM '.ProjectTimeSetting::class.' s WHERE s.project IN (:projects)')->setParameter('projects', $chunk)->getResult();
            foreach ($found as $setting) {
                $settings[$setting->project()->id()] = $setting;
            }
        }

        return $settings;
    }

    public function add(ProjectTimeSetting $setting): void
    {
        $this->entityManager->persist($setting);
    }

    public function unbilledExpectedDates(): array
    {
        /** @var list<array{projectId: string, on: \DateTimeImmutable}> $rows */
        $rows = $this->entityManager->createQuery('SELECT IDENTITY(s.project) AS projectId, s.unbilledExpectedOn AS on FROM '.ProjectTimeSetting::class.' s WHERE s.unbilledExpectedOn IS NOT NULL')->getResult();
        $dates = [];
        foreach ($rows as $row) {
            $dates[$row['projectId']] = $row['on'];
        }

        return $dates;
    }

    public function billsByDefault(ProjectRef $project): bool
    {
        return true === $this->entityManager->find(ProjectTimeFields::class, $project->id())?->billsByDefault();
    }
}
