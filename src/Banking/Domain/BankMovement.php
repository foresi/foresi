<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Domain;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Audit\Domain\Audited;
use Foresi\Audit\Domain\AuditExcluded;
use Foresi\Banking\Contract\MovementChannel;
use Foresi\Banking\Contract\MovementDirection;
use Foresi\Banking\Contract\MovementTrust;
use Foresi\Party\Contract\FirmBankAccountRef;
use Foresi\Shared\Contract\Privacy\PersonalData;
use Foresi\Shared\Contract\Privacy\PersonalDataKind;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Id;
use Foresi\Shared\Domain\Money;

/**
 * Money that moved on an account of the firm, as its bank told it. What the bank
 * said never changes; only where the movement stands does. A movement is never
 * deleted: unpairing takes its payment back and leaves it unmatched, blocked from
 * pairing by itself again, so nobody's undo is undone behind their back.
 *
 * The payment is named by its id only, as the payment names the movement: the
 * two modules stay apart. The fingerprint is a hash of what the bank said, so the
 * same movement told twice can be told apart from two equal ones. The fields the
 * bank gave have no setter but are not readonly: the row lock reloads the movement
 * into the same object.
 *
 * A movement keeps the channel and the source that told it first, and the
 * statement it came in. When another source tells the same movement later, it
 * corroborates it: the movement keeps what the bank said first and adds that
 * source, its reference and statement, and the higher trust of the two.
 */
#[ORM\Entity]
#[ORM\Table(name: 'bank_movement')]
#[ORM\Index(name: 'idx_bank_movement_fingerprint', columns: ['fingerprint'])]
#[ORM\Index(name: 'idx_bank_movement_account_booked', columns: ['firm_bank_account_id', 'booked_on'])]
#[ORM\Index(name: 'idx_bank_movement_message', columns: ['inbound_message_id'])]
#[ORM\Index(name: 'idx_bank_movement_payment', columns: ['payment_id'])]
#[ORM\Index(name: 'idx_bank_movement_source_reference', columns: ['firm_bank_account_id', 'source_id', 'bank_reference'])]
#[ORM\Index(name: 'idx_bank_movement_statement', columns: ['bank_statement_id'])]
class BankMovement implements Audited
{
    public const int MAX_COUNTER_ACCOUNT = 64;
    public const int MAX_COUNTER_NAME = 255;
    public const int MAX_SYMBOL = 10;
    public const int MAX_MESSAGE = 500;
    public const int MAX_BANK_REFERENCE = 64;
    /** The source of a movement recorded before sources were kept, or by a test. */
    public const string MAIL_SOURCE = 'mail';

    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    #[ORM\Column(name: 'amount_minor', type: 'bigint')]
    private int $amountMinor;

    #[ORM\Column(type: 'currency', length: 3, options: ['fixed' => true])]
    private Currency $currency;

    #[ORM\Column(type: 'string', length: 32, enumType: MovementState::class)]
    private MovementState $state;

    #[ORM\Column(name: 'unmatched_reason', type: 'string', length: 32, nullable: true, enumType: UnmatchedReason::class)]
    private ?UnmatchedReason $unmatchedReason;

    #[ORM\Column(name: 'payment_id', type: 'guid', nullable: true)]
    private ?string $paymentId = null;

    #[ORM\Column(name: 'auto_pair_blocked', type: 'boolean')]
    private bool $autoPairBlocked = false;

    // Goes up with every change of where the movement stands; the row lock touches it.
    #[AuditExcluded]
    #[ORM\Column(type: 'integer')]
    private int $version = 1;

    #[ORM\Column(name: 'corroborated_source_id', type: 'string', length: 64, nullable: true)]
    private ?string $corroboratedSourceId = null;

    #[ORM\Column(name: 'corroborated_reference', type: 'string', length: self::MAX_BANK_REFERENCE, nullable: true)]
    private ?string $corroboratedReference = null;

    #[ORM\Column(name: 'corroborated_statement_id', type: 'guid', nullable: true)]
    private ?string $corroboratedStatementId = null;

    #[ORM\Column(name: 'corroborated_message_id', type: 'guid', nullable: true)]
    private ?string $corroboratedMessageId = null;

    #[ORM\Column(name: 'corroborated_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $corroboratedAt = null;

    /**
     * @param string $fingerprint sha256 of what the bank said, in hex
     *
     * @throws \InvalidArgumentException for an amount that is not positive, a value past its column, or a
     *                                   state that needs a reason without one, or a reason with another state
     */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: FirmBankAccountRef::class)]
        #[ORM\JoinColumn(name: 'firm_bank_account_id', nullable: false, onDelete: 'RESTRICT')]
        private FirmBankAccountRef $account,
        #[ORM\Column(name: 'inbound_message_id', type: 'guid', nullable: true)]
        private ?string $inboundMessageId,
        #[ORM\Column(type: 'string', length: 16, enumType: MovementDirection::class)]
        private MovementDirection $direction,
        Money $amount,
        #[ORM\Column(name: 'booked_on', type: 'date_immutable')]
        private \DateTimeImmutable $bookedOn,
        #[ORM\Column(name: 'counter_account', type: 'string', length: self::MAX_COUNTER_ACCOUNT, nullable: true)]
        #[PersonalData]
        private ?string $counterAccount,
        #[ORM\Column(name: 'counter_iban', type: 'string', length: 34, nullable: true)]
        #[PersonalData]
        private ?string $counterIban,
        #[ORM\Column(name: 'counter_name', type: 'string', length: self::MAX_COUNTER_NAME, nullable: true)]
        #[PersonalData]
        private ?string $counterName,
        #[ORM\Column(name: 'variable_symbol', type: 'string', length: self::MAX_SYMBOL, nullable: true)]
        private ?string $variableSymbol,
        #[ORM\Column(name: 'constant_symbol', type: 'string', length: self::MAX_SYMBOL, nullable: true)]
        private ?string $constantSymbol,
        #[ORM\Column(name: 'specific_symbol', type: 'string', length: self::MAX_SYMBOL, nullable: true)]
        private ?string $specificSymbol,
        #[ORM\Column(type: 'string', length: self::MAX_MESSAGE, nullable: true)]
        #[PersonalData(PersonalDataKind::FreeText)]
        private ?string $message,
        #[ORM\Column(name: 'bank_reference', type: 'string', length: self::MAX_BANK_REFERENCE, nullable: true)]
        private ?string $bankReference,
        #[ORM\Column(type: 'string', length: 64, options: ['fixed' => true])]
        private string $fingerprint,
        #[ORM\Column(type: 'string', length: 16, enumType: MovementTrust::class)]
        private MovementTrust $trust,
        #[ORM\Column(name: 'trust_basis', type: 'string', length: 32)]
        private string $trustBasis,
        MovementState $state,
        ?UnmatchedReason $unmatchedReason = null,
        #[ORM\Column(type: 'string', length: 16, enumType: MovementChannel::class)]
        private MovementChannel $channel = MovementChannel::Mail,
        #[ORM\Column(name: 'source_id', type: 'string', length: 64)]
        private string $sourceId = self::MAIL_SOURCE,
        #[ORM\Column(name: 'bank_statement_id', type: 'guid', nullable: true)]
        private ?string $statementId = null,
    ) {
        if ($amount->isZero() || $amount->isNegative()) {
            throw new \InvalidArgumentException('A movement amount is positive; the direction carries the sign.');
        }
        if (MovementState::Paired === $state) {
            throw new \InvalidArgumentException('A movement is paired by pairWith(), never recorded so.');
        }
        foreach (['counter account' => [$counterAccount, self::MAX_COUNTER_ACCOUNT], 'counter IBAN' => [$counterIban, 34], 'counter name' => [$counterName, self::MAX_COUNTER_NAME], 'variable symbol' => [$variableSymbol, self::MAX_SYMBOL], 'constant symbol' => [$constantSymbol, self::MAX_SYMBOL], 'specific symbol' => [$specificSymbol, self::MAX_SYMBOL], 'message' => [$message, self::MAX_MESSAGE], 'bank reference' => [$bankReference, self::MAX_BANK_REFERENCE]] as $field => [$value, $max]) {
            if (null !== $value && mb_strlen($value) > $max) {
                // The field and its limit, never the value: it may be personal data.
                throw new \InvalidArgumentException(\sprintf('A value of the movement is longer than its column: the %s is over %d characters.', $field, $max));
            }
        }
        if (1 !== preg_match('/^[0-9a-f]{64}$/D', $fingerprint)) {
            throw new \InvalidArgumentException('A fingerprint is a sha256 in lowercase hex.');
        }
        $this->assertReason($state, $unmatchedReason);
        $this->id = Id::generate();
        $this->amountMinor = $amount->minor();
        $this->currency = $amount->currency();
        $this->state = $state;
        $this->unmatchedReason = $unmatchedReason;
    }

    /**
     * The payment came from this movement: a payment received for an incoming one,
     * a refund for an outgoing one. An outgoing one recorded before refunds paired
     * by themselves is still recorded only, and pairs too.
     *
     * @throws \LogicException when it is not an unmatched incoming movement or a recorded outgoing one
     */
    public function pairWith(string $paymentId): void
    {
        if (MovementState::Unmatched !== $this->state && (MovementState::Recorded !== $this->state || $this->isIncoming())) {
            throw new \LogicException('Only an unmatched movement is paired.');
        }
        $this->state = MovementState::Paired;
        $this->unmatchedReason = null;
        $this->paymentId = $paymentId;
        ++$this->version;
    }

    /**
     * A new look found why it stays unmatched.
     *
     * @throws \LogicException when it is not an unmatched movement
     */
    public function stayUnmatched(UnmatchedReason $reason): void
    {
        if (MovementState::Unmatched !== $this->state) {
            throw new \LogicException('Only an unmatched movement has a reason to stay so.');
        }
        if ($reason === $this->unmatchedReason) {
            return;
        }
        $this->unmatchedReason = $reason;
        ++$this->version;
    }

    /**
     * Its payment was cancelled: it is unmatched again and never paired by itself,
     * an outgoing one whose refund was cancelled too. Releasing a movement that is
     * not paired changes nothing.
     */
    public function release(): void
    {
        if (MovementState::Paired !== $this->state) {
            return;
        }
        $this->state = MovementState::Unmatched;
        $this->unmatchedReason = UnmatchedReason::Blocked;
        $this->paymentId = null;
        $this->autoPairBlocked = true;
        ++$this->version;
    }

    /**
     * A person says no invoice is paired with it: it is an own transfer or the
     * owner's money. Only a movement that waits, unmatched, or an outgoing one
     * recorded only, is marked; one whose message failed its checks never is.
     *
     * @throws \InvalidArgumentException for a state that is no mark
     * @throws \LogicException           when it cannot be marked
     */
    public function mark(MovementState $mark): void
    {
        if (!$mark->isMarked()) {
            throw new \InvalidArgumentException('A movement is marked an own transfer or the owner\'s money.');
        }
        if (!$this->isMarkable()) {
            throw new \LogicException('Only an unmatched or a recorded movement is marked.');
        }
        $this->state = $mark;
        $this->unmatchedReason = null;
        ++$this->version;
    }

    /**
     * Whether a person may mark it: it waits for a pairing, or it is outgoing and
     * recorded only, and its message did not fail its checks.
     */
    public function isMarkable(): bool
    {
        return (MovementState::Unmatched === $this->state || (MovementState::Recorded === $this->state && !$this->isIncoming()))
            && UnmatchedReason::Rejected !== $this->unmatchedReason
            && MovementTrust::Failed !== $this->trust;
    }

    /**
     * The mark is taken back: the movement waits again, unmatched for the reason
     * given, or, outgoing with no reason, recorded only, as it would have been
     * recorded had nobody marked it.
     *
     * @throws \LogicException when it is not marked, or when an incoming one gets no reason
     */
    public function unmark(?UnmatchedReason $reason): void
    {
        if (!$this->state->isMarked()) {
            throw new \LogicException('Only a marked movement is unmarked.');
        }
        if (!$reason instanceof UnmatchedReason && $this->isIncoming()) {
            throw new \LogicException('An incoming movement is unmarked to unmatched, with a reason.');
        }
        $this->state = $reason instanceof UnmatchedReason ? MovementState::Unmatched : MovementState::Recorded;
        $this->unmatchedReason = $reason;
        ++$this->version;
    }

    /**
     * Another source told this movement too. What the bank said first stays; the
     * source, its reference and where it came are added, and the trust rises when
     * the other source is trusted more.
     *
     * @param string|null $reference   the other source's bank reference of the movement
     * @param string|null $statementId the statement it came in
     * @param string|null $messageId   the bank mail it came in
     *
     * @throws \LogicException when another source corroborated it already, or it is a possible duplicate
     */
    public function corroborate(string $sourceId, ?string $reference, ?string $statementId, ?string $messageId, MovementTrust $trust, string $basis, \DateTimeImmutable $at): void
    {
        if ($this->isCorroborated() || MovementState::PossibleDuplicate === $this->state) {
            throw new \LogicException('Only a movement no other source told yet is corroborated.');
        }
        if (null !== $reference && mb_strlen($reference) > self::MAX_BANK_REFERENCE) {
            throw new \InvalidArgumentException('A value of the movement is longer than its column.');
        }
        $this->corroboratedSourceId = $sourceId;
        $this->corroboratedReference = $reference;
        $this->corroboratedStatementId = $statementId;
        $this->corroboratedMessageId = $messageId;
        $this->corroboratedAt = $at;
        if ($trust->isAbove($this->trust)) {
            $this->trust = $trust;
            $this->trustBasis = $basis;
        }
        ++$this->version;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function account(): FirmBankAccountRef
    {
        return $this->account;
    }

    public function inboundMessageId(): ?string
    {
        return $this->inboundMessageId;
    }

    public function direction(): MovementDirection
    {
        return $this->direction;
    }

    public function isIncoming(): bool
    {
        return MovementDirection::Incoming === $this->direction;
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amountMinor, $this->currency);
    }

    public function bookedOn(): \DateTimeImmutable
    {
        return $this->bookedOn;
    }

    public function counterAccount(): ?string
    {
        return $this->counterAccount;
    }

    public function counterIban(): ?string
    {
        return $this->counterIban;
    }

    public function counterName(): ?string
    {
        return $this->counterName;
    }

    public function variableSymbol(): ?string
    {
        return $this->variableSymbol;
    }

    public function constantSymbol(): ?string
    {
        return $this->constantSymbol;
    }

    public function specificSymbol(): ?string
    {
        return $this->specificSymbol;
    }

    public function message(): ?string
    {
        return $this->message;
    }

    public function bankReference(): ?string
    {
        return $this->bankReference;
    }

    public function fingerprint(): string
    {
        return $this->fingerprint;
    }

    public function trust(): MovementTrust
    {
        return $this->trust;
    }

    public function trustBasis(): string
    {
        return $this->trustBasis;
    }

    public function state(): MovementState
    {
        return $this->state;
    }

    public function unmatchedReason(): ?UnmatchedReason
    {
        return $this->unmatchedReason;
    }

    public function paymentId(): ?string
    {
        return $this->paymentId;
    }

    public function isAutoPairBlocked(): bool
    {
        return $this->autoPairBlocked;
    }

    public function version(): int
    {
        return $this->version;
    }

    public function channel(): MovementChannel
    {
        return $this->channel;
    }

    public function sourceId(): string
    {
        return $this->sourceId;
    }

    public function statementId(): ?string
    {
        return $this->statementId;
    }

    public function isCorroborated(): bool
    {
        return $this->corroboratedAt instanceof \DateTimeImmutable;
    }

    public function corroboratedSourceId(): ?string
    {
        return $this->corroboratedSourceId;
    }

    public function corroboratedReference(): ?string
    {
        return $this->corroboratedReference;
    }

    public function corroboratedStatementId(): ?string
    {
        return $this->corroboratedStatementId;
    }

    public function corroboratedMessageId(): ?string
    {
        return $this->corroboratedMessageId;
    }

    public function corroboratedAt(): ?\DateTimeImmutable
    {
        return $this->corroboratedAt;
    }

    private function assertReason(MovementState $state, ?UnmatchedReason $reason): void
    {
        if ((MovementState::Unmatched === $state) !== ($reason instanceof UnmatchedReason)) {
            throw new \InvalidArgumentException('An unmatched movement has a reason, and only an unmatched one does.');
        }
    }
}
