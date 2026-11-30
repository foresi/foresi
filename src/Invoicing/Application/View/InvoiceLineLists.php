<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application\View;

use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;

/**
 * The lines on the detail of an issued document and on the detail of a recurring invoice as lists
 * with views (docs/design/list-pages.md, rule 10): one list for every document, one for every
 * recurring invoice, the document the context of its rows. The one shipped view of each is All,
 * every line in the document's order.
 */
final class InvoiceLineLists implements ListDefinitionSource
{
    public const string INVOICE = 'invoicing.invoice_lines';
    public const string RECURRING = 'invoicing.recurring_lines';
    public const string TEXT = 'text';
    public const string RATE = 'rate';

    /** @var array<string, ListDefinition> by the list's key and the audience of the fields (ListFields::audience()) */
    private array $lists = [];

    public function __construct(private readonly ListFields $fields)
    {
    }

    public function lists(): iterable
    {
        yield $this->invoice();
        yield $this->recurring();
    }

    public function invoice(): ListDefinition
    {
        return $this->list(self::INVOICE);
    }

    public function recurring(): ListDefinition
    {
        return $this->list(self::RECURRING);
    }

    private function list(string $key): ListDefinition
    {
        return $this->lists[$key.' '.$this->fields->audience()] ??= new ListDefinition($key, $this->fields->of($key, [
            new Field(self::TEXT, FieldType::Text, 'invoice.line.text'),
            new Field(self::RATE, FieldType::Text, 'invoice.line.rate'),
        ]), [new DefaultView(ListDefinition::ALL, 'invoice.line.tab.all', showCount: false, position: 0)]);
    }
}
