<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Dbal;

/**
 * The bundle's table names with the configured prefix (`doctrine.table_prefix`, default `nowo_`, REQ-ORM-002). The
 * DBAL stores and the Doctrine mapping listener both use it.
 */
final readonly class TableNames
{
    /** Base name of the extractions. */
    public const EXTRACTION = 'document_extraction';

    /** Base name of the invoice / receipt lines. */
    public const LINE = 'document_extraction_line';

    /** Base name of the bank statement movements. */
    public const MOVEMENT = 'document_extraction_movement';

    /** Base name of the per-tenant daily usage counters. */
    public const USAGE = 'document_extract_usage';

    /** Links to host records. */
    public const SUBJECT = 'document_extraction_subject';

    /** Party search keys (hashes). */
    public const PARTY_KEY = 'document_extraction_party_key';

    /** Three-way match proposals (0.2.1). */
    public const MATCH = 'document_extraction_match';

    /** Purchase order keys of the three-way match (0.2.1). */
    public const ORDER_KEY = 'document_extraction_order_key';

    /**
     * @param string $prefix `^[a-z][a-z0-9_]{0,15}$` or empty (checked by the configuration)
     */
    public function __construct(public string $prefix = 'nowo_')
    {
    }

    /**
     * The prefixed extraction table.
     */
    public function extraction(): string
    {
        return $this->prefix . self::EXTRACTION;
    }

    /**
     * The prefixed line table.
     */
    public function line(): string
    {
        return $this->prefix . self::LINE;
    }

    /**
     * The prefixed movement table.
     */
    public function movement(): string
    {
        return $this->prefix . self::MOVEMENT;
    }

    /**
     * The prefixed usage table.
     */
    public function usage(): string
    {
        return $this->prefix . self::USAGE;
    }

    /**
     * The subject link table.
     */
    public function subject(): string
    {
        return $this->prefix . self::SUBJECT;
    }

    /**
     * The party key table.
     */
    public function partyKey(): string
    {
        return $this->prefix . self::PARTY_KEY;
    }

    /**
     * The three-way match proposal table.
     */
    public function match(): string
    {
        return $this->prefix . self::MATCH;
    }

    /**
     * The order key table of the three-way match.
     */
    public function orderKey(): string
    {
        return $this->prefix . self::ORDER_KEY;
    }
}
