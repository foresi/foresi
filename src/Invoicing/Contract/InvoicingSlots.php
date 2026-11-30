<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Contract;

/**
 * The slots of the screens of Invoicing, filled by SlotProviders of other modules' integrations (ADR 0038).
 *
 * Each slot is asked once for every line of the document on the screen, so a module adds something to a line without
 * Invoicing knowing it. Only staff reach these screens. The lines are a list with views (Ui:DataTable), so an item is
 * data, never a template:
 * - an item of a *_LINE_BADGES slot is a badge after the text of the line, {label, tone} (a tone of Ui:Badge), or a
 *   problem with the line said under its text, {alert};
 * - an item of a *_LINE_ACTIONS slot is an entry of the line's row menu, {label, href, dialog} (dialog true opens
 *   the href in a dialog over the document).
 *
 * RECURRING_LINE_BADGES: the badges of a line of a recurring invoice. Context: templateId, lineId.
 * RECURRING_LINE_ACTIONS: the row menu entries of a line of a recurring invoice. Context: templateId, lineId.
 * INVOICE_LINE_BADGES: the badges of a line of an issued document. Context: invoiceId, lineId.
 * INVOICE_LINE_ACTIONS: the row menu entries of a line of an issued document. Context: invoiceId, lineId, kind (the DocumentKind value).
 */
final class InvoicingSlots
{
    public const string RECURRING_LINE_BADGES = 'invoicing.recurring_line_badges';
    public const string RECURRING_LINE_ACTIONS = 'invoicing.recurring_line_actions';
    public const string INVOICE_LINE_BADGES = 'invoicing.invoice_line_badges';
    public const string INVOICE_LINE_ACTIONS = 'invoicing.invoice_line_actions';

    private function __construct()
    {
    }
}
