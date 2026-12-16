<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Dbal;

use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineUsage;
use Nowo\DocumentExtractKitBundle\Domain\Port\BudgetDecision;
use Nowo\DocumentExtractKitBundle\Domain\Port\BudgetRequest;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionBudgetGuardInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;
use Psr\Clock\ClockInterface;

use function count;
use function ctype_digit;
use function explode;
use function preg_match;

/**
 * The default budget guard: per tenant and UTC day, at most `remote_daily_calls` remote calls and
 * `remote_daily_pages` pages. The reservation is one conditional `UPDATE … WHERE calls + 1 <= cap`, so two workers can
 * never both take the last unit (no read-then-write). A denial names the cap and retries at the next UTC midnight; a
 * release gives the call and its pages back.
 */
final readonly class DbalBudgetGuard implements ExtractionBudgetGuardInterface
{
    /**
     * Collaborators.
     */
    public function __construct(
        private Connection $connection,
        private TableNames $tables,
        private Settings $settings,
        private WriteRunnerInterface $writer,
        private ClockInterface $clock,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function reserve(BudgetRequest $request): BudgetDecision
    {
        $now   = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $retry = $now->modify('tomorrow');
        $calls = $this->settings->remoteDailyCalls($request->tenant);
        $pages = $this->settings->remoteDailyPages($request->tenant);
        if ($calls < 1) {
            return BudgetDecision::deny('tenant_day_calls', $retry);
        }
        if ($request->pages > $pages) {
            return BudgetDecision::deny('tenant_day_pages', $retry);
        }
        $day = $now->format('Y-m-d');

        // @igor-ignore - WriteRunnerInterface::write() runs the closure once inside a transaction and never keeps it.
        $granted = $this->writer->write(function () use ($request, $day, $calls, $pages): bool {
            DbalSql::insertIgnore($this->connection, $this->tables->usage(), ['tenant' => $request->tenant->value, 'usage_day' => $day, 'calls' => 0, 'pages' => 0], ['tenant', 'usage_day']);
            $changed = $this->connection->createQueryBuilder()->update($this->tables->usage())
                ->set('calls', 'calls + 1')
                ->set('pages', 'pages + :pages')
                ->where('tenant = :tenant')->andWhere('usage_day = :day')
                ->andWhere('calls + 1 <= :max_calls')->andWhere('pages + :pages <= :max_pages')
                ->setParameter('pages', $request->pages, ParameterType::INTEGER)
                ->setParameter('tenant', $request->tenant->value)
                ->setParameter('day', $day)
                ->setParameter('max_calls', $calls, ParameterType::INTEGER)
                ->setParameter('max_pages', $pages, ParameterType::INTEGER)
                ->executeStatement();

            return (int) $changed === 1;
        });

        return $granted
            ? BudgetDecision::grant($day . '|' . $request->pages . '|' . $request->tenant->value)
            : BudgetDecision::deny('tenant_day_quota', $retry);
    }

    /**
     * {@inheritDoc}
     *
     * The daily caps count calls and pages, which the reservation already holds: nothing to adjust.
     */
    public function settle(string $reservationId, EngineUsage $actual): void
    {
    }

    /**
     * {@inheritDoc}
     *
     * Gives the call and its pages back to the day of the reservation.
     */
    public function release(string $reservationId): void
    {
        $parts = explode('|', $reservationId, 3);
        if (count($parts) !== 3 || preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $parts[0]) !== 1 || !ctype_digit($parts[1]) || $parts[2] === '') {
            return;
        }
        [$day, $pages, $tenant] = $parts;
        $this->writer->write(fn (): int => (int) $this->connection->createQueryBuilder()->update($this->tables->usage())
            ->set('calls', 'calls - 1')
            ->set('pages', 'pages - :pages')
            ->where('tenant = :tenant')->andWhere('usage_day = :day')
            ->andWhere('calls >= 1')->andWhere('pages >= :pages')
            ->setParameter('pages', (int) $pages, ParameterType::INTEGER)
            ->setParameter('tenant', $tenant)
            ->setParameter('day', $day)
            ->executeStatement());
    }
}
