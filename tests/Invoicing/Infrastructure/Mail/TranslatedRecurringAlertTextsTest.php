<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Invoicing\Infrastructure\Mail;

use Foresi\Invoicing\Application\RecurringAlertTexts;
use Foresi\Invoicing\Contract\DocumentLanguage;
use Foresi\Invoicing\Infrastructure\Mail\RouterDocumentLinks;
use Foresi\Invoicing\Infrastructure\Mail\TranslatedRecurringAlertTexts;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The alert texts come from the translations, in the document's language,
 * whatever the locale of the request, with a link into the app on DEFAULT_URI.
 */
final class TranslatedRecurringAlertTextsTest extends KernelTestCase
{
    public function testOneTemplateInCzechWithALinkToTheFailingTemplates(): void
    {
        $texts = $this->texts();

        $mail = $texts->compose('Example Firm s.r.o.', DocumentLanguage::Czech, [['customer' => 'Example Customer a.s.', 'code' => 'send.no_server']], new \DateTimeImmutable('2026-12-01'));

        self::assertSame('Pravidelná faktura se vystavila, ale neodeslala', $mail['subject']);
        self::assertStringContainsString('Pravidelná faktura firmy Example Firm s.r.o. pro Example Customer a.s. se 1. 12. 2026 vystavila', $mail['text']);
        self::assertStringContainsString('Firma nemá nastavený poštovní server.', $mail['text']);
        self::assertStringContainsString('Pravidelné faktury ve Foresi: http://localhost/invoices/recurring?tab=failing', $mail['text']);
    }

    public function testSeveralTemplatesAreListedUnderACountedSubject(): void
    {
        $texts = $this->texts();
        $two = [['customer' => 'First a.s.', 'code' => 'send.rate_limited'], ['customer' => 'Second a.s.', 'code' => 'send.rate_limited']];

        self::assertSame('2 pravidelné faktury se vystavily, ale neodeslaly', $texts->compose('Example Firm s.r.o.', DocumentLanguage::Czech, $two, new \DateTimeImmutable('2026-12-01'))['subject']);
        $english = $texts->compose('Example Firm', DocumentLanguage::English, [...$two, ['customer' => 'Third Ltd', 'code' => 'invoice.problem.customer_archived']], new \DateTimeImmutable('2026-12-01'));
        self::assertSame('3 recurring invoices could not be issued or sent', $english['subject']);
        self::assertStringContainsString("- First a.s.: The firm has used up its daily budget of e-mails.\n", $english['text']);
        self::assertStringContainsString('- Third Ltd: The customer is archived.', $english['text']);
        self::assertStringContainsString('(code invoice.problem.unheard_of)', $texts->compose('Example Firm', DocumentLanguage::English, [['customer' => 'X', 'code' => 'invoice.problem.unheard_of']], new \DateTimeImmutable('2026-12-01'))['text'], 'a code without a text of its own is named');
    }

    public function testWithoutTheScreensTheMailEndsWithItsClosing(): void
    {
        $mail = $this->texts(screens: false)->compose('Example Firm', DocumentLanguage::English, [['customer' => 'Example Customer', 'code' => 'send.no_server']], new \DateTimeImmutable('2026-12-01'));

        self::assertStringNotContainsString('http', $mail['text']);
        self::assertStringEndsNotWith("\n", $mail['text']);
    }

    /**
     * The texts on DEFAULT_URI, the recurring templates' page served by the screens
     * or, without them, by nothing.
     */
    private function texts(bool $screens = true): RecurringAlertTexts
    {
        self::bootKernel();
        $routes = new RouteCollection();
        if ($screens) {
            $routes->add('app_recurring', new Route('/invoices/recurring'));
        }

        return new TranslatedRecurringAlertTexts(
            self::getContainer()->get(TranslatorInterface::class),
            new RouterDocumentLinks(new UrlGenerator($routes, new RequestContext()), 'http://localhost', true),
        );
    }
}
