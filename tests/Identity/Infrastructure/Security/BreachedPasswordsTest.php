<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Infrastructure\Security;

use Foresi\Identity\Application\BreachCheck;
use Foresi\Identity\Infrastructure\Security\BreachedPasswords;
use Foresi\Identity\Infrastructure\Security\BreachListClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Validator\Constraints\NotCompromisedPasswordValidator;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\Validation;

/**
 * The range API answers with hash suffixes and counts; the password's own
 * suffix in the answer means it is breached. Only the hash prefix is sent.
 */
final class BreachedPasswordsTest extends TestCase
{
    /** @var list<string> */
    private array $urls = [];
    /** @var list<string> */
    private array $logged = [];
    /** @var list<array<mixed>> */
    private array $options = [];

    public function testAPasswordWhoseSuffixTheListHasIsBreached(): void
    {
        $hash = strtoupper(sha1('password1234'));

        self::assertSame(BreachCheck::Breached, $this->passwords(new MockResponse("0000000000000000000000000000000000A:1\r\n".substr($hash, 5).":2413945\r\n"))->check('password1234'));
        self::assertSame(['https://api.pwnedpasswords.com/range/'.substr($hash, 0, 5)], $this->urls);
    }

    public function testAPasswordTheListDoesNotHaveIsClear(): void
    {
        self::assertSame(BreachCheck::Clear, $this->passwords(new MockResponse("0000000000000000000000000000000000A:1\r\n"))->check('a long unbreached passphrase'));
        self::assertSame([], $this->logged);
    }

    public function testAListThatDoesNotAnswerIsUnavailableAndLogged(): void
    {
        self::assertSame(BreachCheck::Unavailable, $this->passwords(new MockResponse('', ['http_code' => 503]))->check('password1234'));
        self::assertSame(['The list of breached passwords could not be asked; the password is let through.'], $this->logged);
    }

    public function testAListThatTimesOutIsUnavailableAndLogged(): void
    {
        // An empty chunk is how MockResponse stands for a wait past the client's timeout.
        $hangs = new MockResponse((static function (): \Generator {
            yield '';
        })());

        self::assertSame(BreachCheck::Unavailable, $this->passwords($hangs, BreachListClient::create(...))->check('password1234'));
        self::assertSame(['The list of breached passwords could not be asked; the password is let through.'], $this->logged);
    }

    public function testTheListIsAskedWithAShortTimeout(): void
    {
        $this->passwords(new MockResponse("0000000000000000000000000000000000A:1\r\n"), BreachListClient::create(...))->check('a long unbreached passphrase');

        self::assertCount(1, $this->options);
        self::assertSame(5.0, $this->options[0]['timeout']);
        self::assertSame(5.0, $this->options[0]['max_duration']);
    }

    /**
     * @param (\Closure(MockHttpClient): \Symfony\Contracts\HttpClient\HttpClientInterface)|null $wrap
     */
    private function passwords(MockResponse $response, ?\Closure $wrap = null): BreachedPasswords
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($response): MockResponse {
            $this->urls[] = $url;
            $this->options[] = $options;

            return $response;
        });
        $client = $wrap instanceof \Closure ? $wrap($client) : $client;
        $validator = Validation::createValidatorBuilder()
            ->setConstraintValidatorFactory(new ConstraintValidatorFactory([NotCompromisedPasswordValidator::class => new NotCompromisedPasswordValidator($client)]))
            ->getValidator();
        $test = $this;
        $logger = new class($test) extends AbstractLogger {
            public function __construct(private readonly BreachedPasswordsTest $test)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->test->logged((string) $message);
            }
        };

        return new BreachedPasswords($validator, $logger);
    }

    /** @internal for the fake above */
    public function logged(string $message): void
    {
        $this->logged[] = $message;
    }
}
