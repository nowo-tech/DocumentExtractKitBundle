<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Type;

use Nowo\DocumentExtractKitBundle\Domain\Document\BankStatement;
use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Support\Coerce;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Domain\Validation\ValidationReport;

use function count;
use function preg_match;

/**
 * Bank account statements (`bank_statement`). Checks: opening balance + movements = closing balance; every running
 * balance continues the previous one; movement dates inside the period; period start not after its end; account IBAN.
 */
final class BankStatementType extends AbstractDocumentType
{
    /** Type name. */
    public const NAME = 'bank_statement';

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return self::NAME;
    }

    /**
     * {@inheritDoc}
     */
    public function schemaVersion(): int
    {
        return 1;
    }

    /**
     * {@inheritDoc}
     */
    public function jsonSchema(): array
    {
        return Schema::object([
            'account'         => Schema::party('The account: holder name, holder tax id and account IBAN.'),
            'bank'            => Schema::text('Bank name.'),
            'currency'        => Schema::text('ISO 4217 currency code.'),
            'period_start'    => Schema::date('First day of the statement period.'),
            'period_end'      => Schema::date('Last day of the statement period.'),
            'opening_balance' => Schema::amount('Balance before the first movement.'),
            'closing_balance' => Schema::amount('Balance after the last movement.'),
            'movements'       => Schema::list(Schema::object([
                'date'        => Schema::date('Booking date.'),
                'value_date'  => Schema::date('Value date.'),
                'amount'      => Schema::amount('Signed amount: negative for debits (charges), positive for credits.'),
                'description' => Schema::text('Movement description.'),
                'reference'   => Schema::text('Bank reference.'),
                'balance'     => Schema::amount('Running balance after the movement, when printed.'),
            ]), 'Movements in statement order.'),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function instructions(): string
    {
        return 'Extract the bank statement in the attached document into the JSON schema, every movement in order. Copy values exactly as printed; use null for anything not printed or not legible, never guess. Debits are negative amounts. Amounts as decimal strings with a dot. Dates as YYYY-MM-DD.';
    }

    /**
     * {@inheritDoc}
     */
    public function findFields(string $text): array
    {
        return [
            'account'         => ['iban' => $this->findIban($text)],
            'currency'        => $this->findCurrency($text),
            'period_start'    => $this->findDate($text, 'desde|from|periodo|period'),
            'period_end'      => preg_match('/(?:hasta|to|al)\s+(\d{1,2}[\/.-]\d{1,2}[\/.-]\d{2,4})/iu', $text, $m) === 1 ? Coerce::date($m[1]) : null,
            'opening_balance' => $this->findAmountAfter($text, 'saldo\s+(?:inicial|anterior)|opening\s+balance|previous\s+balance'),
            'closing_balance' => $this->findAmountAfter($text, 'saldo\s+(?:final|actual)|closing\s+balance|new\s+balance'),
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function normalise(array $fields): array
    {
        return BankStatement::fromArray($fields)->toArray();
    }

    /**
     * {@inheritDoc}
     */
    public function validate(array $payload, array $engineConfidence, float $defaultConfidence): ValidationReport
    {
        $statement  = BankStatement::fromArray($payload);
        $confidence = $this->baseConfidence($payload, $engineConfidence, $defaultConfidence);
        $issues     = [];

        foreach (['opening_balance', 'closing_balance'] as $required) {
            if (($payload[$required] ?? null) === null) {
                $issues[] = Issue::error('FIELD_MISSING', $required);
            }
        }
        if ($statement->account->iban === null) {
            $issues[] = Issue::warning('FIELD_MISSING', 'account.iban');
        }
        if ($statement->currency === null) {
            $issues[] = Issue::warning('CURRENCY_MISSING', 'currency');
        }
        if ($statement->periodStart !== null && $statement->periodEnd !== null && $statement->periodStart > $statement->periodEnd) {
            $issues[] = Issue::error('PERIOD_INVALID', 'period_end');
        }

        $movements = $this->items($payload, 'movements');
        $sum       = $this->sum($movements, 'amount');
        if ($statement->openingBalance instanceof Decimal && $statement->closingBalance instanceof Decimal) {
            $expected = $statement->openingBalance->plus($sum ?? Decimal::zero());
            if (!$sum instanceof Decimal && $movements !== []) {
                $issues[] = Issue::error('FIELD_MISSING', 'movements');
            } elseif ($expected->near($statement->closingBalance, Decimal::of(self::CENT))) {
                $this->confirm($confidence, ['opening_balance', 'closing_balance']);
            } else {
                $issues[] = Issue::error('BALANCE_MISMATCH', 'closing_balance');
            }
        }

        $running = $statement->openingBalance;
        foreach ($statement->movements as $i => $movement) {
            if ($movement->amount === null) {
                $issues[] = Issue::error('FIELD_MISSING', "movements.{$i}.amount");
                $running  = null;
                continue;
            }
            $running = $running?->plus($movement->amount);
            if ($movement->balance !== null) {
                if ($running !== null && !$running->near($movement->balance, Decimal::of(self::CENT))) {
                    $issues[] = Issue::error('BALANCE_CONTINUITY', "movements.{$i}.balance");
                } elseif ($running !== null) {
                    $this->confirm($confidence, ["movements.{$i}.amount", "movements.{$i}.balance"]);
                }
                $running = $movement->balance;
            }
            if ($movement->date === null) {
                $issues[] = Issue::error('FIELD_MISSING', "movements.{$i}.date");
            } elseif (($statement->periodStart !== null && $movement->date < $statement->periodStart) || ($statement->periodEnd !== null && $movement->date > $statement->periodEnd)) {
                $issues[] = Issue::warning('MOVEMENT_OUT_OF_PERIOD', "movements.{$i}.date");
            }
        }
        if (count($movements) === 0) {
            $issues[] = Issue::warning('NO_MOVEMENTS', 'movements');
        }

        $issues = [...$issues, ...$this->checkParty($statement->account, 'account', $confidence)];

        return new ValidationReport($issues, $confidence);
    }

    /**
     * {@inheritDoc}
     */
    public function parties(array $payload): array
    {
        $statement = BankStatement::fromArray($payload);

        return array_filter(['account' => $statement->account], static fn (Party $p): bool => !$p->isEmpty());
    }

    /**
     * {@inheritDoc}
     */
    public function csvTables(): array
    {
        return [
            'header'    => ['account_name', 'account_tax_id', 'account_iban', 'account_email', 'account_country', 'bank', 'currency', 'period_start', 'period_end', 'opening_balance', 'closing_balance'],
            'movements' => ['position', 'date', 'value_date', 'amount', 'description', 'reference', 'balance'],
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function csvRows(string $table, array $payload): array
    {
        return match ($table) {
            'header' => [[
                ...$this->partyCells($payload, 'account'),
                'bank'            => $this->cell($payload['bank'] ?? null),
                'currency'        => $this->cell($payload['currency'] ?? null),
                'period_start'    => $this->cell($payload['period_start'] ?? null),
                'period_end'      => $this->cell($payload['period_end'] ?? null),
                'opening_balance' => $this->cell($payload['opening_balance'] ?? null),
                'closing_balance' => $this->cell($payload['closing_balance'] ?? null),
            ]],
            'movements' => $this->listRows($payload, 'movements', ['date', 'value_date', 'amount', 'description', 'reference', 'balance']),
            default     => [],
        };
    }

    /**
     * {@inheritDoc}
     */
    public function editableFields(): array
    {
        return [
            'account.name', 'account.tax_id', 'account.iban', 'account.email', 'account.country', 'bank', 'currency', 'period_start', 'period_end', 'opening_balance', 'closing_balance',
            'movements.*.date', 'movements.*.value_date', 'movements.*.amount', 'movements.*.description', 'movements.*.reference', 'movements.*.balance',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function editableCollections(): array
    {
        return ['movements' => BankStatement::MAX_MOVEMENTS];
    }

    /**
     * {@inheritDoc}
     */
    public function autoApprovalFields(): array
    {
        return ['account.iban', 'currency', 'opening_balance', 'closing_balance', 'movements.*.date', 'movements.*.amount'];
    }

    /**
     * {@inheritDoc}
     */
    public function hydrate(array $payload): BankStatement
    {
        return BankStatement::fromArray($payload);
    }
}
