<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Domain;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Shared\Contract\Privacy\NotPersonalData;
use Foresi\Shared\Contract\Privacy\PersonalData;
use Foresi\Shared\Domain\Id;

/**
 * A person who can log in. What they may do in the organisation is decided
 * by their membership.
 */
#[ORM\Entity]
#[ORM\Table(name: 'app_user')]
#[ORM\Index(name: 'idx_app_user_pending_email_token', columns: ['pending_email_token_hash'])]
#[ORM\Index(name: 'idx_app_user_password_reset_token', columns: ['password_reset_token_hash'])]
#[ORM\UniqueConstraint(name: 'uniq_app_user_webauthn_user_handle', columns: ['webauthn_user_handle'])]
class User
{
    /** How long the link that confirms a new sign-in address works (OWASP: a short-lived, single-use link). */
    public const int EMAIL_CHANGE_VALID_HOURS = 24;

    /**
     * How long the link that sets a new password works: an hour, as Symfony's
     * ResetPasswordBundle (OWASP Forgot Password Cheat Sheet: tokens expire after
     * an appropriate period).
     */
    public const int PASSWORD_RESET_VALID_MINUTES = 60;

    /** The longest name a person can give themselves, the length of its column. */
    public const int MAX_DISPLAY_NAME_LENGTH = 255;

    /*
     * The person's appearance, on every device they sign in on and for the whole app (ABRA Flexi,
     * "Vzhled webového rozhraní": a size of the rows and a size of the text, per user). The text
     * size scales every text of the theme; the density sets the height of table rows and, with a
     * mouse, of fields and buttons.
     */
    public const string TEXT_SMALL = 'small';
    public const string TEXT_STANDARD = 'standard';
    public const string TEXT_LARGE = 'large';
    public const array TEXT_SIZES = [self::TEXT_SMALL, self::TEXT_STANDARD, self::TEXT_LARGE];
    public const string DENSITY_COMPACT = 'compact';
    public const string DENSITY_NORMAL = 'normal';
    public const string DENSITY_SPACIOUS = 'spacious';
    public const array DENSITIES = [self::DENSITY_COMPACT, self::DENSITY_NORMAL, self::DENSITY_SPACIOUS];
    /** How often a password is checked against the known breaches at sign-in. */
    public const string PASSWORD_CHECK_INTERVAL = 'P30D';
    /** The password hash of an erased account: no hash at all, so no password matches it. */
    public const string ERASED_PASSWORD_HASH = '!erased';

    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    #[ORM\Column(type: 'string', length: 255, unique: true)]
    #[PersonalData]
    private string $email;

    #[ORM\Column(name: 'display_name', type: 'string', length: 255)]
    #[PersonalData]
    private string $displayName;

    #[ORM\Column(type: 'string', length: 2)]
    private string $locale;

    /** The TOTP secret, sealed with keys held outside the database; null until enrolled. */
    #[ORM\Column(name: 'totp_secret_sealed', type: 'text', nullable: true)]
    private ?string $totpSecretSealed = null;

    /** @var list<string> SHA-256 hashes of the unused recovery codes */
    #[ORM\Column(name: 'recovery_code_hashes', type: 'json', options: ['default' => '[]'])]
    private array $recoveryCodeHashes = [];

    /** Raised on a reset, so every browser trusted before signs in with a code again. */
    #[ORM\Column(name: 'trusted_device_version', type: 'integer', options: ['default' => 0])]
    private int $trustedDeviceVersion = 0;

    /** Changes with every new photo, so its address changes too; null without a photo. */
    #[ORM\Column(name: 'photo_version', type: 'string', length: 32, nullable: true)]
    private ?string $photoVersion = null;

    /** The address the person asked to sign in with, until they confirm it from that mailbox. */
    #[ORM\Column(name: 'pending_email', type: 'string', length: 255, nullable: true)]
    #[PersonalData]
    private ?string $pendingEmail = null;

    /** SHA-256 of the secret in the confirmation link; the link itself is never kept. */
    #[ORM\Column(name: 'pending_email_token_hash', type: 'string', length: 64, nullable: true)]
    private ?string $pendingEmailTokenHash = null;

    #[ORM\Column(name: 'pending_email_expires_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $pendingEmailExpiresAt = null;

    /** SHA-256 of the secret in the link that sets a new password; the link itself is never kept. */
    #[NotPersonalData]
    #[ORM\Column(name: 'password_reset_token_hash', type: 'string', length: 64, nullable: true)]
    private ?string $passwordResetTokenHash = null;

    #[ORM\Column(name: 'password_reset_expires_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $passwordResetExpiresAt = null;

    /** Raised to end every session signed in before, as each one keeps the version it began with. */
    #[ORM\Column(name: 'session_version', type: 'integer', options: ['default' => 0])]
    private int $sessionVersion = 0;

    #[ORM\Column(name: 'text_size', type: 'string', length: 16, options: ['default' => self::TEXT_STANDARD])]
    private string $textSize = self::TEXT_STANDARD;

    #[ORM\Column(type: 'string', length: 16, options: ['default' => self::DENSITY_NORMAL])]
    private string $density = self::DENSITY_NORMAL;

    /** When the password was last found in no known breach at sign-in; null until then and after a change. */
    #[ORM\Column(name: 'password_checked_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $passwordCheckedAt = null;

    /**
     * The person as their passkeys know them (ADR 0059): 32 random bytes in base64url, made with
     * the first passkey. Neither the e-mail nor the id, so an authenticator holds nothing that
     * names the person (WebAuthn 14.6.1).
     */
    #[NotPersonalData]
    #[ORM\Column(name: 'webauthn_user_handle', type: 'string', length: 43, nullable: true)]
    private ?string $webauthnUserHandle = null;

    /** When the person's account was erased on their request (ADR 0058); null for an account in use. */
    #[ORM\Column(name: 'erased_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $erasedAt = null;

    public function __construct(
        string $email,
        /*
         * Null for a person who has no password: they joined through a sign-in provider and sign in
         * there, or with a passkey (ADR 0060). "Forgot password" or Profile > Password sets a first one.
         */
        #[ORM\Column(name: 'password_hash', type: 'string', length: 255, nullable: true)]
        private ?string $passwordHash,
        string $displayName,
        string $locale = 'en',
    ) {
        $this->id = Id::generate();
        $email = $this->usableEmail($email);
        if ('' === $passwordHash) {
            throw new \InvalidArgumentException('A password hash is never empty; a user without a password has none.');
        }
        self::assertLanguage($locale);

        $this->email = $email;
        $this->displayName = $this->usableName($displayName);
        $this->locale = $locale;
    }

    /**
     * The person's own name, as everyone in the firm sees it.
     *
     * @throws \InvalidArgumentException when it is blank or longer than MAX_DISPLAY_NAME_LENGTH
     */
    public function rename(string $displayName): void
    {
        $this->displayName = $this->usableName($displayName);
    }

    /**
     * A new photo was stored: its address changes, so no browser keeps the old one.
     */
    public function changePhoto(): void
    {
        $this->photoVersion = bin2hex(random_bytes(8));
    }

    /**
     * Back to the initials.
     */
    public function removePhoto(): void
    {
        $this->photoVersion = null;
    }

    public function photoVersion(): ?string
    {
        return $this->photoVersion;
    }

    public function changeLocale(string $locale): void
    {
        self::assertLanguage($locale);
        $this->locale = $locale;
    }

    /**
     * @throws \InvalidArgumentException when it is none of TEXT_SIZES
     */
    public function changeTextSize(string $textSize): void
    {
        if (!\in_array($textSize, self::TEXT_SIZES, true)) {
            throw new \InvalidArgumentException(\sprintf('Unsupported text size "%s".', $textSize));
        }
        $this->textSize = $textSize;
    }

    /**
     * @throws \InvalidArgumentException when it is none of DENSITIES
     */
    public function changeDensity(string $density): void
    {
        if (!\in_array($density, self::DENSITIES, true)) {
            throw new \InvalidArgumentException(\sprintf('Unsupported density "%s".', $density));
        }
        $this->density = $density;
    }

    public function textSize(): string
    {
        return $this->textSize;
    }

    public function density(): string
    {
        return $this->density;
    }

    /**
     * @param list<string> $recoveryCodeHashes
     */
    public function enrolTwoFactor(string $totpSecretSealed, array $recoveryCodeHashes): void
    {
        if ('' === $totpSecretSealed) {
            throw new \InvalidArgumentException('Two-factor sign-in needs a sealed secret.');
        }
        if ([] === $recoveryCodeHashes) {
            throw new \InvalidArgumentException('Two-factor sign-in needs recovery codes.');
        }
        $this->totpSecretSealed = $totpSecretSealed;
        $this->recoveryCodeHashes = array_values(array_unique($recoveryCodeHashes));
    }

    /**
     * The user enrols again on the next sign-in; trusted browsers are forgotten.
     */
    public function resetTwoFactor(): void
    {
        $this->totpSecretSealed = null;
        $this->recoveryCodeHashes = [];
        $this->forgetTrustedDevices();
    }

    /**
     * Every browser trusted to skip the code asks for one again on the next sign-in;
     * the two-factor sign-in itself stays as it is.
     */
    public function forgetTrustedDevices(): void
    {
        ++$this->trustedDeviceVersion;
    }

    /**
     * A new password, hashed by the caller. Whoever knew the old one may have
     * marked a browser as trusted, so those browsers are forgotten too (OWASP:
     * a password change ends what the old password opened).
     */
    public function changePassword(string $passwordHash): void
    {
        if ('' === $passwordHash) {
            throw new \InvalidArgumentException('A user needs a password hash.');
        }
        $this->passwordHash = $passwordHash;
        // The check at sign-in was for the old password; the new one is checked at the next.
        $this->passwordCheckedAt = null;
        // A link to set a new password asked for before is no longer needed.
        $this->cancelPasswordReset();
        $this->forgetTrustedDevices();
    }

    /**
     * The person forgot their password and asked for a link to set a new one. A
     * new request replaces the one before, and its link, so only the latest link
     * works (OWASP Forgot Password Cheat Sheet: single use).
     */
    public function requestPasswordReset(string $tokenHash, \DateTimeImmutable $expiresAt): void
    {
        if ('' === $tokenHash) {
            throw new \InvalidArgumentException('A password reset needs the hash of its link.');
        }
        $this->passwordResetTokenHash = $tokenHash;
        $this->passwordResetExpiresAt = $expiresAt;
    }

    public function cancelPasswordReset(): void
    {
        $this->passwordResetTokenHash = null;
        $this->passwordResetExpiresAt = null;
    }

    /**
     * Whether a link to set a new password works now.
     */
    public function passwordResetOpen(\DateTimeImmutable $now): bool
    {
        return null !== $this->passwordResetTokenHash && $this->passwordResetExpiresAt instanceof \DateTimeImmutable && $now < $this->passwordResetExpiresAt;
    }

    /**
     * The link was used: the new password, hashed by the caller, replaces the old
     * one, the link stops working and every session signed in until now ends, so
     * whoever knew the old password is out (OWASP Forgot Password Cheat Sheet).
     * The second factor stays: the person signs in with both afterwards (ASVS
     * 6.4.3, a reset does not bypass multi-factor sign-in).
     *
     * @throws \LogicException when no link works now
     */
    public function resetPassword(string $passwordHash, \DateTimeImmutable $now): void
    {
        if (!$this->passwordResetOpen($now)) {
            throw new \LogicException('No password reset waits, or its link has expired.');
        }
        $this->changePassword($passwordHash);
        $this->endSessions();
    }

    /**
     * Whether the password is due to be checked against the known breaches at
     * sign-in: never checked yet, or not for PASSWORD_CHECK_INTERVAL. A list of
     * breaches grows, so a password clear once may not stay so (NIST SP 800-63B:
     * force a change on evidence of compromise).
     */
    public function passwordCheckDue(\DateTimeImmutable $now): bool
    {
        return !$this->passwordCheckedAt instanceof \DateTimeImmutable || $this->passwordCheckedAt->add(new \DateInterval(self::PASSWORD_CHECK_INTERVAL)) <= $now;
    }

    /** The password was found in no known breach at this time. */
    public function markPasswordChecked(\DateTimeImmutable $at): void
    {
        $this->passwordCheckedAt = $at;
    }

    public function passwordCheckedAt(): ?\DateTimeImmutable
    {
        return $this->passwordCheckedAt;
    }

    /**
     * The handle the person's passkeys carry, made the first time one is added.
     */
    public function webauthnUserHandle(): string
    {
        return $this->webauthnUserHandle ??= rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public function hasWebauthnUserHandle(string $handle): bool
    {
        return null !== $this->webauthnUserHandle && hash_equals($this->webauthnUserHandle, $handle);
    }

    /**
     * The person asked to sign in with another address. It stays a request until
     * the link sent there is opened, so the address they sign in with does not
     * change on a typo or on someone else's word (OWASP: confirm a new address).
     * A new request replaces the one before, and its link.
     *
     * @throws \InvalidArgumentException when the address is not valid or is the current one
     */
    public function requestEmailChange(string $newEmail, string $tokenHash, \DateTimeImmutable $expiresAt): void
    {
        $newEmail = $this->usableEmail($newEmail);
        if ($newEmail === $this->email) {
            throw new \InvalidArgumentException('The new address is the current one.');
        }
        if ('' === $tokenHash) {
            throw new \InvalidArgumentException('An e-mail change needs the hash of its link.');
        }
        $this->pendingEmail = $newEmail;
        $this->pendingEmailTokenHash = $tokenHash;
        $this->pendingEmailExpiresAt = $expiresAt;
    }

    public function cancelEmailChange(): void
    {
        $this->pendingEmail = null;
        $this->pendingEmailTokenHash = null;
        $this->pendingEmailExpiresAt = null;
    }

    /**
     * The address waiting for confirmation; null when there is none or its link has expired.
     */
    public function pendingEmail(\DateTimeImmutable $now): ?string
    {
        return $this->pendingEmailExpiresAt instanceof \DateTimeImmutable && $now < $this->pendingEmailExpiresAt ? $this->pendingEmail : null;
    }

    public function pendingEmailExpiresAt(): ?\DateTimeImmutable
    {
        return $this->pendingEmailExpiresAt;
    }

    /**
     * The link was opened: the person signs in with the new address from now on,
     * and every session that began before ends.
     *
     * @return string the address they signed in with before
     *
     * @throws \LogicException when no change waits or its link has expired
     */
    public function confirmEmailChange(\DateTimeImmutable $now): string
    {
        $newEmail = $this->pendingEmail($now) ?? throw new \LogicException('No e-mail change waits for confirmation.');
        $oldEmail = $this->email;
        $this->email = $newEmail;
        $this->cancelEmailChange();
        // A link to set a new password went to the old address.
        $this->cancelPasswordReset();
        $this->endSessions();

        return $oldEmail;
    }

    /**
     * Every session signed in until now ends on its next request.
     */
    public function endSessions(): void
    {
        ++$this->sessionVersion;
    }

    public function sessionVersion(): int
    {
        return $this->sessionVersion;
    }

    public function hasTwoFactor(): bool
    {
        return null !== $this->totpSecretSealed;
    }

    public function totpSecretSealed(): ?string
    {
        return $this->totpSecretSealed;
    }

    public function hasRecoveryCode(string $hash): bool
    {
        return \in_array($hash, $this->recoveryCodeHashes, true);
    }

    /**
     * A recovery code works once.
     */
    public function useRecoveryCode(string $hash): bool
    {
        if (!$this->hasRecoveryCode($hash)) {
            return false;
        }
        $this->recoveryCodeHashes = array_values(array_filter($this->recoveryCodeHashes, static fn (string $kept): bool => $kept !== $hash));

        return true;
    }

    public function recoveryCodesLeft(): int
    {
        return \count($this->recoveryCodeHashes);
    }

    public function trustedDeviceVersion(): int
    {
        return $this->trustedDeviceVersion;
    }

    /**
     * The person asked for their data to be erased (ADR 0058, spec 36.13 D7). The
     * account stays, as the work they did for the firm still names it, but it
     * names nobody: the address becomes one that takes no mail and is unique
     * like the column, the name is PersonalData::ERASED, and nothing is left to
     * sign in with: no password, no second factor, no passkey handle, no session
     * and no pending change of address. Erasing twice keeps the first time.
     */
    public function erase(\DateTimeImmutable $at): void
    {
        if ($this->erasedAt instanceof \DateTimeImmutable) {
            return;
        }
        $this->email = self::erasedEmail($this->id);
        $this->displayName = PersonalData::ERASED;
        $this->passwordHash = self::ERASED_PASSWORD_HASH;
        $this->passwordCheckedAt = null;
        $this->totpSecretSealed = null;
        $this->recoveryCodeHashes = [];
        $this->webauthnUserHandle = null;
        $this->photoVersion = null;
        $this->cancelEmailChange();
        $this->forgetTrustedDevices();
        $this->endSessions();
        $this->erasedAt = $at;
    }

    public function isErased(): bool
    {
        return $this->erasedAt instanceof \DateTimeImmutable;
    }

    public function erasedAt(): ?\DateTimeImmutable
    {
        return $this->erasedAt;
    }

    /**
     * The address of an erased account: unique, as the column is, and in the
     * reserved top-level domain "invalid" (RFC 2606), so no mail reaches it.
     */
    public static function erasedEmail(string $id): string
    {
        return 'erased-'.$id.'@erased.invalid';
    }

    public function id(): string
    {
        return $this->id;
    }

    public function email(): string
    {
        return $this->email;
    }

    /**
     * Null when the person has no password (ADR 0060).
     */
    public function passwordHash(): ?string
    {
        return $this->passwordHash;
    }

    public function hasPassword(): bool
    {
        return null !== $this->passwordHash;
    }

    public function displayName(): string
    {
        return $this->displayName;
    }

    public function locale(): string
    {
        return $this->locale;
    }

    private function usableEmail(string $email): string
    {
        $email = strtolower(trim($email));
        if (false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('A user needs a valid e-mail address.');
        }

        return $email;
    }

    private function usableName(string $displayName): string
    {
        $displayName = trim($displayName);
        if ('' === $displayName) {
            throw new \InvalidArgumentException('A user needs a display name.');
        }
        if (mb_strlen($displayName) > self::MAX_DISPLAY_NAME_LENGTH) {
            throw new \InvalidArgumentException(sprintf('A display name has at most %d characters.', self::MAX_DISPLAY_NAME_LENGTH));
        }

        return $displayName;
    }

    /**
     * The form of a language code; whether the instance offers it is the caller's check
     * (Foresi\Shared\Contract\Language\Languages).
     */
    public static function assertLanguage(string $locale): void
    {
        if (1 !== preg_match('/\A[a-z]{2}\z/', $locale)) {
            throw new \InvalidArgumentException(sprintf('Unsupported locale "%s".', $locale));
        }
    }
}
