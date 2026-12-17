<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Infrastructure;

use Foresi\Privacy\Contract\Mentions;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Tests\Privacy\Fixtures\FixtureLetter;
use Foresi\Tests\Privacy\Support\PrivacyTestCase;

/**
 * The patterns of Mentions find the mentions in a column of the database as
 * the documentation says, the wildcards of a name taken as they are written.
 */
final class MentionsQueryTest extends PrivacyTestCase
{
    public function testAnAddressWithAnUnderscoreIsFoundThroughLikeWithTheEscape(): void
    {
        $mention = $this->letter('Write to JANA_X@example.com about the invoice.');
        $this->letter('Write to janaXx@example.com instead.');
        $subject = new DataSubject([$this->jana->id()], [], ['jana_x@example.com']);

        self::assertSame(['%jana!_x@example.com%'], Mentions::patterns($subject));
        $found = $this->em->createQuery(sprintf("SELECT l.id FROM %s l WHERE LOWER(l.body) LIKE :mention ESCAPE '%s'", FixtureLetter::class, Mentions::ESCAPE))
            ->setParameter('mention', Mentions::patterns($subject)[0])
            ->getSingleColumnResult();

        self::assertSame([$mention->id], $found);
    }

    public function testThePatternsFindTheMentionsInTheDatabase(): void
    {
        $mention = $this->letter('Spoke to JANA_100% today.');
        $this->letter('Spoke to JanaX100 today.');
        $address = $this->letter('Forwarded from jana@example.com.');
        $this->letter('Nothing about her.');
        $subject = new DataSubject([$this->jana->id()], [], ['jana@example.com'], ['Jana_100%']);

        $query = $this->em->createQueryBuilder()->select('l.id')->from(FixtureLetter::class, 'l')->orderBy('l.id');
        foreach (Mentions::patterns($subject) as $i => $pattern) {
            $query->orWhere(sprintf("LOWER(l.body) LIKE :mention%d ESCAPE '%s'", $i, Mentions::ESCAPE))->setParameter('mention'.$i, $pattern);
        }
        $expected = [$mention->id, $address->id];
        sort($expected);

        self::assertSame($expected, array_column($query->getQuery()->getArrayResult(), 'id'));
    }
}
