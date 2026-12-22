<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Integration\Ui;

use Foresi\Identity\Domain\Role;
use Foresi\Shared\Domain\Id;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\RouterInterface;

/**
 * A guest reaches only the sign-in, their account, the public links
 * and what is shared with them: every other route of the application, those of
 * modules yet to come included, answers 403. The settings of a project, its
 * trash, sharing, new projects and the tags stay the staff's.
 */
final class GuestAccessTest extends WebTestCase
{
    /**
     * The routes a guest may use, and the firewall's own.
     */
    private const array OPEN = [
        // The sign-in, its code step and signing out.
        'app_login', '2fa_login', '2fa_login_check', 'app_logout', 'app_login_passkey_options', 'app_login_passkey',
        'app_login_provider', 'app_login_provider_callback',
        // Forgot password: the form and the page of the link it sends.
        'app_password_forgot', 'app_password_reset',
        // Their account, and their profile: every guest has one (name, photo), and the person's photo is shown wherever they appear.
        'app_account_profile', 'app_account_profile_edit', 'app_account_profile_appearance', 'app_account_profile_photo', 'app_account_profile_photo_remove', 'app_user_photo', 'api_v1_operation_identity.profile.update',
        'app_account_language', 'app_two_factor_setup', 'app_two_factor_recovery_codes',
        // Their password, and the prompt that confirms it is them before a sensitive page.
        'app_account_password', 'app_account_password_change', 'app_account_password_set', 'app_account_password_breached', 'app_reauthenticate', 'app_reauthenticate_provider',
        // Their sign-in e-mail, and the link that confirms a new one.
        'app_account_email', 'app_account_email_change', 'app_account_email_cancel', 'app_account_email_confirm',
        // Their passkeys (ADR 0059).
        'app_account_passkeys', 'app_account_passkeys_new', 'app_account_passkeys_rename', 'app_account_passkeys_remove',
        // The accounts at sign-in providers they sign in with (ADR 0060).
        'app_account_linked_accounts', 'app_account_linked_accounts_link', 'app_account_linked_accounts_start', 'app_account_linked_accounts_unlink',
        // Asking the firm for a copy or erasure of their data, and the export an owner shared with them (ADR 0065).
        // The download answers 404 unless the request is theirs and shared (tests/Privacy/Integration/Ui/AccountPrivacyControllerTest.php).
        'app_account_privacy', 'app_account_privacy_new', 'app_account_privacy_download',
        // Machines: the uptime monitor, the bank mail relay and calendar apps fetching a feed, on firewalls without a session.
        'app_health', 'app_inbound_mail', 'app_calendar_feed',
        // OAuth for MCP clients (ADR 0036): metadata, registration and the token endpoint hold no data and
        // take no session; a guest connects their own agent on the consent screen and manages it
        // on Connected apps (ADR 0041).
        'oauth_resource_metadata', 'oauth_resource_metadata_root', 'oauth_server_metadata', 'oauth_register', 'oauth_token',
        'oauth_authorize', 'app_connected_apps', 'app_connected_app_disconnect',
        // The setup guide for AI agents and the llms.txt: public, only this installation's addresses.
        'app_mcp_setup', 'app_llms_txt',
        // The API and MCP, whose firewalls only an API token signs in to: a guest has no personal token,
        // and a guest's OAuth connection holds only the scopes a guest may hold (ADR 0041).
        'api_v1_me', 'api_v1_currencies', 'api_v1_invoices', 'api_v1_invoice', 'api_v1_invoice_sends', 'api_v1_contacts', 'api_v1_contact', 'api_v1_firm', 'api_v1_payments', 'api_v1_payment', 'api_v1_events',
        'api_v1_webhook_endpoints', 'api_v1_webhook_endpoint_create', 'api_v1_webhook_endpoint', 'api_v1_webhook_endpoint_update', 'api_v1_webhook_endpoint_delete',
        'api_v1_webhook_endpoint_rotate', 'api_v1_webhook_endpoint_secret', 'api_v1_webhook_endpoint_ping',
        'api_v1_webhook_deliveries', 'api_v1_webhook_delivery', 'api_v1_webhook_delivery_redeliver', '_mcp_endpoint_default',
        'api_v1_operation_contacts.create', 'api_v1_operation_contacts.update', 'api_v1_operation_contacts.archive', 'api_v1_operation_contacts.restore',
        'api_v1_operation_contacts.link_person', 'api_v1_operation_contacts.unlink_person',
        'api_v1_operation_party.firm.create', 'api_v1_operation_party.firm.update', 'api_v1_firm_bank_accounts', 'api_v1_firm_bank_account', 'api_v1_operation_party.firm.bank_account.add', 'api_v1_operation_party.firm.vat_status.add', 'api_v1_operation_party.firm.vat_status.remove',
        'api_v1_invitations', 'api_v1_operation_identity.invitations.create', 'api_v1_operation_identity.invitations.resend', 'api_v1_operation_identity.invitations.revoke',
        'api_v1_sign_in_providers', 'api_v1_operation_identity.sign_in_providers.disable', 'api_v1_operation_identity.sign_in_providers.enable',
        'api_v1_cash_flow_forecast', 'api_v1_cash_flow_planned_items', 'api_v1_cash_flow_planned_item', 'api_v1_cash_flow_pairings',
        'api_v1_operation_cashflow.pairings.pair', 'api_v1_operation_cashflow.pairings.unpair',
        'api_v1_operation_cashflow.checkpoints.record', 'api_v1_operation_cashflow.expected_dates.clear', 'api_v1_operation_cashflow.expected_dates.set',
        'api_v1_operation_cashflow.minimum_balance.set', 'api_v1_operation_cashflow.unbilled_time_default.set', 'api_v1_operation_cashflow.planned_items.change', 'api_v1_operation_cashflow.planned_items.create',
        'api_v1_operation_cashflow.planned_items.delete', 'api_v1_operation_cashflow.planned_items.end', 'api_v1_operation_cashflow.planned_items.skip',
        'api_v1_cash_flow_scenarios', 'api_v1_operation_cashflow.scenarios.create', 'api_v1_operation_cashflow.scenarios.change', 'api_v1_operation_cashflow.scenarios.delete',
        'api_v1_catalog_products', 'api_v1_catalog_product', 'api_v1_operation_catalog.products.create', 'api_v1_operation_catalog.products.update',
        'api_v1_operation_catalog.products.archive', 'api_v1_operation_catalog.products.restore',
        'api_v1_meetings_series', 'api_v1_meetings_one_series', 'api_v1_meetings_meetings', 'api_v1_meetings_meeting',
        'api_v1_operation_meetings.series.create', 'api_v1_operation_meetings.series.update', 'api_v1_operation_meetings.series.archive',
        'api_v1_operation_meetings.meetings.create', 'api_v1_operation_meetings.meetings.update', 'api_v1_operation_meetings.meetings.set_minutes',
        'api_v1_operation_meetings.meetings.trash', 'api_v1_operation_meetings.meetings.restore', 'api_v1_operation_meetings.action_items.create',
        'api_v1_privacy_requests', 'api_v1_privacy_request', 'api_v1_privacy_request_export', 'api_v1_privacy_request_erasure', 'api_v1_operation_privacy.requests.record', 'api_v1_operation_privacy.requests.close', 'api_v1_operation_privacy.requests.extend', 'api_v1_operation_privacy.requests.share_export', 'api_v1_operation_privacy.requests.export', 'api_v1_operation_privacy.requests.erase',
        'api_v1_tags', 'api_v1_tag', 'api_v1_operation_tags.create', 'api_v1_operation_tags.update', 'api_v1_operation_tags.merge', 'api_v1_operation_tags.trash', 'api_v1_operation_tags.restore',
        'api_v1_deals', 'api_v1_deal', 'api_v1_deal_stages', 'api_v1_lost_reasons', 'api_v1_operation_deals.lines.add', 'api_v1_operation_deals.links.add', 'api_v1_operation_deals.stages.archive', 'api_v1_operation_deals.lost_reasons.archive', 'api_v1_operation_deals.change_stage', 'api_v1_operation_deals.create', 'api_v1_operation_deals.stages.create', 'api_v1_operation_deals.create_follow_up', 'api_v1_operation_deals.lost_reasons.create', 'api_v1_operation_deals.lose', 'api_v1_operation_deals.lines.remove', 'api_v1_operation_deals.links.remove', 'api_v1_operation_deals.reopen', 'api_v1_operation_deals.lines.reorder', 'api_v1_operation_deals.stages.reorder', 'api_v1_operation_deals.restore', 'api_v1_operation_deals.trash', 'api_v1_operation_deals.update', 'api_v1_operation_deals.lines.update', 'api_v1_operation_deals.stages.update', 'api_v1_operation_deals.lost_reasons.update', 'api_v1_operation_deals.win', 'api_v1_operation_deals.billing_entries.create', 'api_v1_operation_deals.billing_entries.update', 'api_v1_operation_deals.billing_entries.delete', 'api_v1_operation_deals.billing_entries.link', 'api_v1_operation_deals.billing_entries.unlink',
        'api_v1_received_documents', 'api_v1_received_document', 'api_v1_received_document_payments',
        'api_v1_operation_received_documents.record', 'api_v1_operation_received_documents.trash',
        'api_v1_operation_received_documents.add_payment', 'api_v1_operation_received_documents.mark_paid',
        'api_v1_operation_received_documents.remove_payment', 'api_v1_operation_received_documents.lines.set',
        'api_v1_operation_received_documents.read_again', 'api_v1_operation_received_documents.upload',
        'api_v1_calendar_feeds', 'api_v1_operation_calendar.feeds.create', 'api_v1_operation_calendar.feeds.rename', 'api_v1_operation_calendar.feeds.revoke',
        'api_v1_inbox_items', 'api_v1_inbox_item', 'api_v1_operation_inbox.items.match', 'api_v1_operation_inbox.items.match_again', 'api_v1_operation_inbox.items.create_contact',
        'api_v1_operation_inbox.items.done', 'api_v1_operation_inbox.items.discard', 'api_v1_operation_inbox.items.reopen', 'api_v1_operation_inbox.items.link',
        'api_v1_operation_inbox.items.trash', 'api_v1_operation_inbox.items.restore', 'api_v1_operation_inbox.suggestions.propose', 'api_v1_operation_inbox.suggestions.accept', 'api_v1_operation_inbox.suggestions.reject',
        // The inbox actions of the module only the tests have (tests/Inbox/Fixtures/Action).
        'api_v1_operation_inbox.actions.fixture_note', 'api_v1_operation_inbox.actions.fixture_contact_note',
        // The inbox actions of Sales and Activities.
        'api_v1_operation_inbox.actions.create_deal', 'api_v1_operation_inbox.actions.log_activity',
        // The inbox actions of Work.
        'api_v1_operation_inbox.actions.create_task', 'api_v1_operation_inbox.actions.log_time', 'api_v1_operation_inbox.actions.add_to_budget',
        'api_v1_mail_addresses', 'api_v1_operation_mail.addresses.create', 'api_v1_operation_mail.addresses.rename', 'api_v1_operation_mail.addresses.revoke', 'api_v1_operation_mail.addresses.replace',
        'documents_api_documents', 'documents_api_document', 'documents_api_document_file', 'documents_api_types', 'documents_api_templates', 'documents_api_template',
        'api_v1_operation_document_templates.types.create', 'api_v1_operation_document_templates.types.update', 'api_v1_operation_document_templates.types.archive', 'api_v1_operation_document_templates.templates.create', 'api_v1_operation_document_templates.templates.save_version', 'api_v1_operation_document_templates.templates.archive', 'api_v1_operation_document_templates.create', 'api_v1_operation_document_templates.update', 'api_v1_operation_document_templates.generate', 'api_v1_operation_document_templates.mark_sent', 'api_v1_operation_document_templates.attach_signed_copy', 'api_v1_operation_document_templates.cancel', 'api_v1_operation_document_templates.trash', 'api_v1_operation_document_templates.restore', 'api_v1_operation_document_templates.generate_again', 'api_v1_operation_document_templates.signers.add', 'api_v1_operation_document_templates.signers.update', 'api_v1_operation_document_templates.signers.remove', 'api_v1_operation_document_templates.signers.mark_signed', 'api_v1_operation_document_templates.signers.mark_declined',
        'activities_api_activities', 'activities_api_planned', 'activities_api_activity', 'activities_api_types',
        'api_v1_operation_activities.create', 'api_v1_operation_activities.update', 'api_v1_operation_activities.complete', 'api_v1_operation_activities.trash', 'api_v1_operation_activities.restore', 'api_v1_operation_activities.types.create', 'api_v1_operation_activities.types.update', 'api_v1_operation_activities.types.archive',
        'api_v1_taxes_profile', 'api_v1_taxes_amounts', 'api_v1_taxes_estimate', 'api_v1_operation_taxes.profile.status.add', 'api_v1_operation_taxes.profile.status.remove',
        'api_v1_operation_taxes.profile.year.set', 'api_v1_operation_taxes.profile.authority.set',
        'api_v1_margin_document', 'api_v1_operation_margin.documents.assign', 'api_v1_operation_margin.line_allocations.set',
        'api_v1_margin_planned_item_allocation', 'api_v1_margin_supplier_default', 'api_v1_margin_table', 'api_v1_margin_cell', 'api_v1_operation_margin.planned_allocations.set', 'api_v1_operation_margin.supplier_defaults.set', 'api_v1_margin_unrebilled', 'api_v1_operation_margin.rebill_links.set', 'api_v1_operation_margin.rebill_pairings.pair', 'api_v1_operation_margin.rebill_pairings.unpair',
        'api_v1_vat_periods', 'api_v1_vat_period', 'api_v1_vat_settings', 'api_v1_operation_vat.settings.set',
        'api_v1_exchange_rate_source', 'api_v1_operation_exchange-rate.source.set',
        'api_v1_bank_movements', 'api_v1_bank_movement', 'api_v1_operation_bank.movement.mark', 'api_v1_operation_bank.movement.unmark',
        'api_v1_operation_vat.period.return_amount.set', 'api_v1_operation_vat.period.return_amount.clear', 'api_v1_operation_vat.period.settle', 'api_v1_operation_vat.period.reopen', 'api_v1_operation_vat.payment.assign', 'api_v1_operation_vat.payment.reset',
        'api_v1_operation_invoices.create', 'api_v1_operation_invoices.update', 'api_v1_operation_invoices.trash', 'api_v1_operation_invoices.restore', 'api_v1_operation_invoices.mark_sent', 'api_v1_operation_payments.record', 'api_v1_operation_payments.cancel', 'api_v1_operation_invoices.send',
        'api_v1_recurring_invoices', 'api_v1_recurring_invoice', 'api_v1_recurring_invoice_preview',
        'api_v1_operation_recurring-invoices.create', 'api_v1_operation_recurring-invoices.update', 'api_v1_operation_recurring-invoices.pause', 'api_v1_operation_recurring-invoices.resume', 'api_v1_operation_recurring-invoices.end',
        'api_v1_lists', 'api_v1_fields', 'api_v1_views', 'api_v1_view', 'api_v1_view_count',
        'api_v1_projects', 'api_v1_project', 'api_v1_project_people', 'api_v1_project_budget', 'api_v1_project_budgets', 'api_v1_tasks', 'api_v1_task', 'api_v1_task_comments', 'api_v1_time_entries',
        'api_v1_operation_tasks.create', 'api_v1_operation_tasks.update', 'api_v1_operation_tasks.trash', 'api_v1_operation_tasks.restore', 'api_v1_operation_tasks.comment',
        // Their own My priorities: a star is the person's own, on a task they see (plan 37.2).
        'api_v1_operation_tasks.star', 'api_v1_operation_tasks.unstar', 'api_v1_operation_tasks.starred.reorder',
        // Recurring tasks (plan 37.4).
        'api_v1_recurring_tasks', 'api_v1_recurring_task', 'api_v1_recurring_task_preview',
        'api_v1_operation_recurring-tasks.create', 'api_v1_operation_recurring-tasks.update', 'api_v1_operation_recurring-tasks.pause',
        'api_v1_operation_recurring-tasks.resume', 'api_v1_operation_recurring-tasks.end', 'api_v1_operation_recurring-tasks.skip',
        'api_v1_operation_task_comments.update', 'api_v1_operation_task_comments.trash',
        'api_v1_operation_projects.create', 'api_v1_operation_projects.update', 'api_v1_operation_projects.archive', 'api_v1_operation_projects.restore',
        'api_v1_operation_work.project_budget.add_change', 'api_v1_operation_work.project_budget.remove_change', 'api_v1_operation_work.project_budget.set_counting',
        'api_v1_project_hourly_rate', 'api_v1_operation_time_entries.project_hourly_rate.set',
        'api_v1_operation_time_entries.log', 'api_v1_operation_time_entries.start_timer', 'api_v1_operation_time_entries.stop_timer',
        'api_v1_operation_time_entries.update', 'api_v1_operation_time_entries.trash', 'api_v1_operation_time_entries.restore',
        'api_v1_time_invoice_preview', 'api_v1_operation_time_entries.invoice', 'api_v1_time_entries_unbilled',
        'api_v1_operation_views.create', 'api_v1_operation_views.update', 'api_v1_operation_views.delete', 'api_v1_operation_views.restore_defaults',
        // The OpenAPI document, which describes the API and holds no data.
        'api_v1_openapi',
        // The public links to sent documents.
        'app_document_link', 'app_document_link_pdf', 'app_document_link_open', 'app_document_link_download', 'app_document_link_other',
        // The link of an invitation, which may well be for a guest.
        'app_invitation', 'app_invitation_provider',
        // The start page, which sends them on to what is shared with them.
        'app_dashboard', 'app_shared_with_me',
        // The work shared with them: the projects index sends them to it, the project, its board and
        // the task are what they see of them, the rest what they do on a task they see. Each answers
        // 404 for what is not shared with them (tests/Work/Infrastructure/Controller/GuestWorkTest.php).
        'app_projects', 'app_project', 'app_project_board', 'app_project_history', 'app_project_people', 'app_project_task_new', 'app_task_move', 'app_my_tasks',
        // The list of all tasks holds only the tasks they see, a new task goes only where they may add one.
        'app_tasks', 'app_task_list_projects', 'app_task_list_tags', 'app_task_new',
        'app_task', 'app_task_comment_add', 'app_task_comment_edit', 'app_task_comment_delete', 'app_task_comment_restore', 'app_task_mention_candidates',
        'app_task_title', 'app_task_description', 'app_task_status', 'app_task_responsible', 'app_task_due', 'app_task_priority', 'app_task_custom_field',
        'app_task_tags', 'app_task_section', 'app_task_watch', 'app_task_unwatch', 'app_task_star', 'app_task_unstar', 'app_task_star_move', 'app_task_watchers', 'app_task_subtask_new',
        // The tags of a record: its module answers 404 unless the person may tag it (TagTarget::canTag).
        'tags_record',
        'app_markdown_preview', 'app_attachment', 'app_attachment_upload', 'app_attachment_delete', 'app_attachment_restore',
        // Their own inbox, which holds only the tasks they see.
        'app_notifications', 'app_notifications_read_all', 'app_notification_done', 'app_notification_undone',
        // Their own e-mail settings, and the signed link in an e-mail that stops one kind of them.
        'app_notification_settings', 'app_notification_unsubscribe', 'app_notification_unsubscribe_legacy',
        // No live components exist: an unknown one is not found before any controller runs.
        'ux_live_component',
    ];

    private KernelBrowser $client;
    private SignedInBrowser $browser;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->browser = new SignedInBrowser($this->client, self::getContainer()->get('doctrine.orm.entity_manager'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function staffRoutes(): iterable
    {
        self::bootKernel();
        $routes = self::getContainer()->get(RouterInterface::class)->getRouteCollection()->all();
        self::ensureKernelShutdown();
        foreach (array_keys($routes) as $name) {
            if (!\in_array($name, self::OPEN, true)) {
                yield $name => [$name];
            }
        }
    }

    #[DataProvider('staffRoutes')]
    public function testAGuestIsDenied(string $name): void
    {
        $this->signIn(Role::Guest);
        [$method, $url] = $this->request($name);

        $this->client->request($method, $url);

        self::assertResponseStatusCodeSame(403, $method.' '.$url);
    }

    public function testTheStaffKeepTheirDashboardAndTheAddressBook(): void
    {
        $this->signIn(Role::Member);

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        $links = $crawler->filter('#sidebar [data-nav-section] li > a')->each(static fn ($link): string => (string) $link->attr('href'));
        self::assertContains('/', $links);
        self::assertContains('/contacts', $links);
        self::assertNotContains('/shared', $links);
    }

    public function testAGuestKeepsTheirAccount(): void
    {
        $this->signIn(Role::Guest);

        $this->client->request('GET', '/account/two-factor');

        self::assertResponseIsSuccessful();
    }

    private function signIn(Role $role): void
    {
        $this->browser->seed(role: $role);
        $this->browser->signIn();
    }

    /**
     * The first method of the route and a URL with a value that fits each of its parameters.
     *
     * @return array{string, string}
     */
    private function request(string $name): array
    {
        $route = self::getContainer()->get(RouterInterface::class)->getRouteCollection()->get($name);
        self::assertNotNull($route);
        $method = $route->getMethods()[0] ?? 'GET';
        $parameters = [];
        foreach ($route->compile()->getPathVariables() as $variable) {
            self::assertIsString($variable);
            // A parameter of a few words, such as the kind of a shared item, takes the first; a number, such as
            // the position of an attachment, takes 1.
            $requirement = $route->getRequirement($variable) ?? '';
            $parameters[$variable] = match (true) {
                1 === preg_match('/^[a-z_]+(\|[a-z_]+)*$/', $requirement) => explode('|', $requirement)[0],
                str_starts_with($requirement, '\\d') => '1',
                default => Id::generate(),
            };
        }
        $router = self::getContainer()->get(RouterInterface::class);
        $words = array_filter($parameters, static fn (string $value): bool => 1 === preg_match('/^[a-z_]+$/', $value));
        foreach ([$parameters, $words + array_map(static fn (): string => '1', $parameters), $words + array_map(static fn (): string => 'x', $parameters)] as $candidate) {
            try {
                return [$method, $router->generate($name, $candidate)];
            } catch (InvalidParameterException) {
                continue;
            }
        }
        self::fail(sprintf('No URL fits the route "%s".', $name));
    }
}
