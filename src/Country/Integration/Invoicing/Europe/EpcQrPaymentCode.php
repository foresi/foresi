<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country\Integration\Invoicing\Europe;

use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\Output\PaymentCode;
use Foresi\Invoicing\Contract\Output\PaymentCodeFormat;
use Foresi\Invoicing\Contract\PaymentMethod;
use Foresi\Shared\Domain\Currency;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The EPC QR code (EPC069-12, version 002, UTF-8) of a document in euro paid by
 * bank transfer to an IBAN: a SEPA credit transfer a banking app fills in from a
 * scan. A regional code, so a country's own comes before it.
 *
 * No BIC (version 002 lets it be empty, and a document holds none). The remittance
 * is unstructured: the document number, then what the issuer's country adds for
 * its banks. Every field is cut to its limit rather than dropped; the remittance
 * gives way first when the whole would pass 331 bytes.
 */
#[AsTaggedItem(priority: 200)]
final readonly class EpcQrPaymentCode implements PaymentCodeFormat
{
    public const string KEY = 'epc_qr';
    public const string CAPTION = 'EPC QR';
    public const int MAX_BYTES = 331;
    private const int MAX_NAME = 70;
    private const int MAX_REMITTANCE = 140;
    private const int MIN_AMOUNT_MINOR = 1;
    private const int MAX_AMOUNT_MINOR = 99_999_999_999;
    private const string IBAN = '/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}\z/';

    /**
     * @param iterable<RemittanceAddition> $additions
     */
    public function __construct(
        #[AutowireIterator(RemittanceAddition::TAG)]
        private iterable $additions = [],
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function for(IssuedDocument $document): ?PaymentCode
    {
        $iban = strtoupper(str_replace(' ', '', $document->bankAccount ?? ''));
        $amount = $document->toPay()->minor();
        $name = $this->cut($this->line($document->issuer->name), self::MAX_NAME);
        if (PaymentMethod::BankTransfer !== $document->paymentMethod || 1 !== preg_match(self::IBAN, $iban)
            || Currency::of('EUR') !== $document->currency || $amount < self::MIN_AMOUNT_MINOR || $amount > self::MAX_AMOUNT_MINOR || '' === $name) {
            return null;
        }

        $head = implode("\n", ['BCD', '002', '1', 'SCT', '', $name, $iban, \sprintf('EUR%d.%02d', intdiv($amount, 100), $amount % 100), '', '']);
        // The separator before the remittance counts too.
        $room = self::MAX_BYTES - \strlen($head) - 1;
        $remittance = mb_strcut($this->cut($this->remittance($document), self::MAX_REMITTANCE), 0, max(0, $room), 'UTF-8');

        // No separator ends the code: without a remittance, the empty fields before it go too.
        return new PaymentCode(self::KEY, '' === $remittance ? rtrim($head, "\n") : $head."\n".$remittance, self::CAPTION);
    }

    private function remittance(IssuedDocument $document): string
    {
        $parts = [$this->line($document->number)];
        foreach ($this->additions as $addition) {
            $parts[] = $this->line($addition->for($document) ?? '');
        }

        return implode(' ', array_filter($parts, static fn (string $part): bool => '' !== $part));
    }

    /**
     * A line break would end the field, so every run of control characters is one space.
     */
    private function line(string $value): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value));
    }

    private function cut(string $value, int $characters): string
    {
        return mb_substr($value, 0, $characters);
    }
}
