<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application\View;

/**
 * What a list of issued documents sorts by: the DQL expression over the document "i" of
 * each sortable field, so the REST list and the screen's columns sort alike, with or
 * without screens.
 */
final class InvoiceSorts
{
    /** By the field's key. */
    public const array BY = [
        'number' => 'i.numberKey',
        'customer' => 'LOWER(i.customer.name)',
        'deleted_at' => 'i.deletedAt',
        'issue_date' => 'i.issueDate',
        'due_date' => 'i.dueDate',
        'payable' => 'i.payableMinor',
        'sent' => 'i.deliveredAt',
        'customer_registration_number' => 'i.customer.registrationNumber',
        'customer_vat_id' => 'i.customer.vatId',
        'customer_city' => 'LOWER(i.customer.address.city)',
        'customer_country' => 'i.customer.address.countryCode',
        'customer_email' => 'LOWER(i.customer.email)',
        'tax_point_date' => 'i.taxPointDate',
        'currency' => 'i.currency',
        'net' => 'i.netMinor',
        'vat' => 'i.vatMinor',
        'payment_method' => 'i.paymentMethod',
        'bank_account' => 'i.bankAccount',
        'variable_symbol' => 'i.variableSymbol',
        'order_number' => 'LOWER(i.orderNumber)',
        'language' => 'i.language',
        'vat_regime' => 'i.vatRegime',
        'created_at' => 'i.createdAt',
        'import_source' => 'i.importSource',
    ];

    /** By an older name of a field, such as "dueDate", so an old sort still sorts. */
    private const array ALIASES = [
        'deletedAt' => self::BY['deleted_at'],
        'issueDate' => self::BY['issue_date'],
        'dueDate' => self::BY['due_date'],
        'amount' => self::BY['payable'],
        'delivered_at' => self::BY['sent'],
    ];

    private function __construct()
    {
    }

    /**
     * The expression a sort key or an alias of one sorts by; null for a key that sorts nothing.
     */
    public static function of(string $key): ?string
    {
        return self::BY[$key] ?? self::ALIASES[$key] ?? null;
    }
}
