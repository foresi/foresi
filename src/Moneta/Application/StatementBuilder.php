<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Application;

use Foresi\Banking\Contract\BankStatement;
use Foresi\Banking\Contract\StatementFile;
use Foresi\Moneta\Application\Api\MonetaBalance;
use Foresi\Moneta\Application\Api\MonetaEntry;
use Foresi\Moneta\Domain\MonetaAccount;

/**
 * Makes the statements of one read of an account (ADR 0054). MONETA dates its balance at
 * the instant of the request, so the entries booked up to that day go in one statement
 * with the balance, dated that day. Only when the bank gives the balance no date is it
 * taken as yesterday's, and the entries booked after it go in a second statement without
 * one. The bytes of the file of a statement are its content only (the balance with its
 * day and the entries sorted by reference), never the window that was asked, so a poll
 * that brings nothing new is the same file as before and leaves no trace.
 */
final class StatementBuilder
{
    public const string FILE_TYPE = 'application/json';

    /**
     * @param list<MonetaEntry>  $entries the booked entries of the window, in the order the bank listed them
     * @param \DateTimeImmutable $from    the first day of the window
     * @param \DateTimeImmutable $today   midnight of today in the zone of the instance: the zone the day of the balance is in
     *
     * @return list<array{BankStatement, StatementFile}>
     */
    public static function build(MonetaAccount $account, array $entries, ?MonetaBalance $balance, \DateTimeImmutable $from, \DateTimeImmutable $today): array
    {
        $zone = $today->getTimezone();
        $today = self::day($today);
        $balanceDay = $balance?->on instanceof \DateTimeImmutable
            ? self::day($balance->on->setTimezone($zone))
            : $today->modify('-1 day');

        $upTo = [];
        $later = [];
        foreach ($entries as $entry) {
            if (self::day($entry->bookedOn) <= $balanceDay) {
                $upTo[] = $entry;
            } else {
                $later[] = $entry;
            }
        }

        $built = [];
        if ([] !== $upTo || $balance instanceof MonetaBalance) {
            $built[] = [
                new BankStatement($account->iban(), $account->currency(), self::movements($account, $upTo), from: min(self::day($from), $balanceDay), to: $balanceDay, closingBalance: $balance?->amount),
                self::file($account, $upTo, $balance instanceof MonetaBalance ? [$balance, $balanceDay] : null),
            ];
        }
        if ([] !== $later) {
            $first = $balanceDay->modify('+1 day');
            $built[] = [
                new BankStatement($account->iban(), $account->currency(), self::movements($account, $later), from: $first, to: max($today, $first)),
                self::file($account, $later, null),
            ];
        }

        return $built;
    }

    /**
     * The calendar day of an instant, in the zone it is in, as midnight of the default zone like the dates the database gives.
     */
    public static function day(\DateTimeInterface $moment): \DateTimeImmutable
    {
        return new \DateTimeImmutable($moment->format('Y-m-d'));
    }

    /**
     * @param list<MonetaEntry> $entries
     *
     * @return list<\Foresi\Banking\Contract\ParsedMovement>
     */
    private static function movements(MonetaAccount $account, array $entries): array
    {
        return array_map(static fn (MonetaEntry $entry): \Foresi\Banking\Contract\ParsedMovement => EntryMapping::toParsedMovement($entry, $account->iban()), $entries);
    }

    /**
     * @param list<MonetaEntry>                             $entries
     * @param array{MonetaBalance, \DateTimeImmutable}|null $balance
     */
    private static function file(MonetaAccount $account, array $entries, ?array $balance): StatementFile
    {
        usort($entries, static fn (MonetaEntry $a, MonetaEntry $b): int => strcmp($a->reference, $b->reference));
        $content = [];
        if (null !== $balance) {
            $content['balance'] = ['amount' => $balance[0]->amount->minor(), 'currency' => $balance[0]->amount->currency()->code(), 'on' => $balance[1]->format('Y-m-d')];
        }
        $content['entries'] = array_map(static fn (MonetaEntry $entry): array => [
            'reference' => $entry->reference,
            'direction' => $entry->direction->value,
            'amount' => $entry->amount->minor(),
            'currency' => $entry->amount->currency()->code(),
            'bookedOn' => $entry->bookedOn->format('Y-m-d'),
            'counterName' => $entry->counterName,
            'counterAccount' => $entry->counterAccount,
            'counterIban' => $entry->counterIban,
            'variableSymbol' => $entry->variableSymbol,
            'constantSymbol' => $entry->constantSymbol,
            'specificSymbol' => $entry->specificSymbol,
            'message' => $entry->message,
        ], $entries);

        return new StatementFile('moneta-'.$account->monetaId().'.json', json_encode($content, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), self::FILE_TYPE);
    }
}
