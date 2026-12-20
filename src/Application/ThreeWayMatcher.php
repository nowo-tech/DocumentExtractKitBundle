<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use Normalizer;
use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Document\DeliveryNote;
use Nowo\DocumentExtractKitBundle\Domain\Document\Invoice;
use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Document\PurchaseOrder;
use Nowo\DocumentExtractKitBundle\Domain\Exception\ExtractionNotFoundException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\InvalidReviewDataException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\StaleExtractionException;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\MatchDecision;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ThreeWayMatch;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ThreeWayMatchStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;
use Nowo\DocumentExtractKitBundle\Domain\Support\PanMasker;
use Nowo\DocumentExtractKitBundle\Domain\Type\DeliveryNoteType;
use Nowo\DocumentExtractKitBundle\Domain\Type\InvoiceType;
use Nowo\DocumentExtractKitBundle\Domain\Type\PurchaseOrderType;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SensitiveParameter;
use Throwable;
use UnexpectedValueException;

use function array_diff;
use function array_keys;
use function array_values;
use function count;
use function hash_hmac;
use function in_array;
use function is_string;
use function ksort;
use function mb_strtolower;
use function mb_strtoupper;
use function preg_replace;
use function str_contains;
use function strlen;

/**
 * The three-way match (0.2.1, slice S8, `three_way_match.enabled`, off by default): proposes links between the
 * invoices, purchase orders and delivery notes of one tenant that name the same purchase order, and compares their
 * lines. Proposals only: a reviewer confirms or rejects each one; nothing is approved, changed or linked to host
 * records.
 *
 * - **Order key.** Each invoice (`order_number`), purchase order (`number`) and delivery note (`order_number`) pending
 *   review or approved gets the HMAC-SHA256, under the env-only `three_way_match.key_secret`, of the tenant and the
 *   normalised purchase order number (NFC, Unicode digits as ASCII, full upper case, then letters and digits of any
 *   script only; ZNV-L2: without the secret a database reader cannot test guesses). A number holding any `*` (the
 *   bundle masks card numbers with it) gets no key. Documents of one
 *   tenant with the same key form a group (at most `max_group`, oldest first).
 * - **Pairs.** Two documents of the group of different types are proposed when their suppliers agree (invoice issuer,
 *   order and delivery note supplier): the same tax id when both have one, else the same name (case, spacing and
 *   punctuation ignored) when both have one; anything else is not proposed.
 * - **Lines.** Lines pair by item code when both have one, then by description (case, spacing and punctuation
 *   ignored), then, when both lists are as long, the lines left over in order (unless their codes or descriptions
 *   differ). Pairing goes through hash maps, so it is linear in the lines (ZNV-L1); a document with more than
 *   `max_lines` lines is not compared line by line: each of its pairs gets the single issue `too_many_lines`, and as a
 *   delivery note it counts as nothing delivered.
 * - **Issues** (codes and line positions only, never values): an invoice line not on the order or a delivery note
 *   line on neither is `not_ordered`; an invoice unit price that differs from the order by more than
 *   `price_tolerance` (or another currency) is `price_mismatch`; more invoiced than ordered is `quantity_mismatch`.
 *   Against delivery notes the delivered quantity of a line is the sum over every delivery note of the group whose
 *   proposal with that document is not rejected (computed once per document and group): nothing delivered is
 *   `not_delivered`; more invoiced than delivered, or more delivered than ordered (beyond `quantity_tolerance`), is
 *   `quantity_mismatch`. The sum covers notes the viewer may not see (ZNV-I1, SECURITY).
 *
 * {@see self::refresh()} runs inside the write unit of every write of an extraction (pipeline outcome, review), so the
 * proposals follow the documents; a document that is rejected, failed, purged or no longer names an order drops out
 * of its group. Decisions survive a refresh as long as the pair is still proposed. Stateless.
 */
final readonly class ThreeWayMatcher
{
    /** The document types matched. */
    public const TYPES = [InvoiceType::NAME, PurchaseOrderType::NAME, DeliveryNoteType::NAME];

    /** Default largest group (documents of one order key). */
    public const DEFAULT_MAX_GROUP = 20;

    /** Largest `max_group`. */
    public const MAX_GROUP = 50;

    /** Default most lines of a document compared line by line. */
    public const DEFAULT_MAX_LINES = 200;

    /** Largest `max_lines` (the line cap of the matched types). */
    public const MAX_LINES = 500;

    /** Shortest accepted `key_secret`, in bytes. */
    public const MIN_SECRET = 32;

    /** Domain separation label of the order key (v2: keyed, ZNV-L2). */
    private const KEY_LABEL = 'document-extract/order-key/v2';

    /**
     * @param bool $enabled `three_way_match.enabled`
     * @param string $priceTolerance `three_way_match.price_tolerance`, a decimal string
     * @param string $quantityTolerance `three_way_match.quantity_tolerance`, a decimal string
     * @param int $maxGroup `three_way_match.max_group`
     * @param string|null $keySecret `three_way_match.key_secret` (env-only, at least {@see self::MIN_SECRET} bytes;
     *                               required when enabled)
     * @param int $maxLines `three_way_match.max_lines`
     *
     * @throws UnexpectedValueException when enabled without a secret of at least {@see self::MIN_SECRET} bytes
     */
    public function __construct(
        private ExtractionStoreInterface $store,
        private ThreeWayMatchStoreInterface $matches,
        private WriteRunnerInterface $writer,
        private Auditor $audit,
        private ClockInterface $clock,
        private bool $enabled = false,
        private string $priceTolerance = '0.01',
        private string $quantityTolerance = '0',
        private int $maxGroup = self::DEFAULT_MAX_GROUP,
        private LoggerInterface $logger = new NullLogger(),
        #[SensitiveParameter]
        private ?string $keySecret = null,
        private int $maxLines = self::DEFAULT_MAX_LINES,
    ) {
        // An %env()% secret is checked here, when the container first builds the matcher (literals at container build).
        if ($enabled && strlen((string) $keySecret) < self::MIN_SECRET) {
            throw new UnexpectedValueException('The three-way match needs three_way_match.key_secret of at least ' . self::MIN_SECRET . ' bytes.');
        }
    }

    /**
     * Whether the three-way match is on.
     */
    public function enabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Brings the order key and the proposals of a document just written up to date (inside the caller's write unit):
     * its old group and its new group are matched again. Does nothing when off or for another document type.
     */
    public function refresh(Extraction $doc): void
    {
        if (!$this->enabled || !in_array($doc->documentType, self::TYPES, true)) {
            return;
        }
        $old = $this->matches->orderKeyOf($doc->tenant, $doc->id);
        $new = self::eligible($doc) ? $this->orderKey($doc->tenant, self::orderNumber($doc)) : null;
        if ($old !== $new) {
            $this->matches->writeOrderKey($doc->tenant, $doc->id, $doc->documentType, $new);
        }
        if ($new === null) {
            foreach ($this->matches->matchesOf($doc->tenant, $doc->id) as $match) {
                $this->matches->delete($doc->tenant, $match->extractionId, $match->relatedId);
            }
        }
        if ($old !== null && $old !== $new) {
            $this->rematch($doc->tenant, $old);
        }
        if ($new !== null) {
            $this->rematch($doc->tenant, $new);
        }
    }

    /**
     * The proposals of a document with the other document of each, both of the tenant (empty when off). The caller
     * shows only those whose other document the viewer may see.
     *
     * @return list<array{match: ThreeWayMatch, related: Extraction}>
     */
    public function matchesFor(TenantId $tenant, Extraction $doc): array
    {
        if (!$this->enabled) {
            return [];
        }
        $out = [];
        foreach ($this->matches->matchesOf($tenant, $doc->id) as $match) {
            $related = $this->load($tenant, $match->other($doc->id));
            if ($related instanceof Extraction) {
                $out[] = ['match' => $match, 'related' => $related];
            }
        }

        return $out;
    }

    /**
     * Records a reviewer's decision on the proposal between a document (at the version the reviewer saw) and another
     * document of the tenant, then matches the group again (a rejected delivery note no longer counts as delivered).
     * Audited as `match` with the related id and the decision. The caller checks that the actor may review the
     * document and view the other one.
     *
     * @throws ExtractionNotFoundException when off, or the document or the proposal does not exist in the tenant
     * @throws StaleExtractionException when the document changed since that version, or the write lost
     * @throws InvalidReviewDataException for the `proposed` decision
     */
    public function decide(TenantId $tenant, DocumentId $id, int $version, ActorId $actor, DocumentId $related, MatchDecision $decision): ThreeWayMatch
    {
        if (!$this->enabled) {
            throw new ExtractionNotFoundException();
        }
        if ($decision === MatchDecision::Proposed) {
            throw new InvalidReviewDataException(['decision']);
        }
        $doc = $this->store->findForTenant($tenant, $id) ?? throw new ExtractionNotFoundException();
        if ($doc->version !== $version) {
            throw new StaleExtractionException();
        }
        $match = $this->matches->find($tenant, $id, $related) ?? throw new ExtractionNotFoundException();
        $next  = $match->decided($decision, $this->clock->now());
        $saved = $this->writer->write(fn (): bool => $this->storeDecision($tenant, $doc->id, $next));
        if (!$saved) {
            throw new StaleExtractionException();
        }
        $this->audit->record(AuditEntry::MATCH, AuditEntry::OUTCOME_ALLOWED, $tenant, $actor, $id, null, ['related_id' => $related->value, 'decision' => $decision->value]);

        return $this->matches->find($tenant, $id, $related) ?? $next;
    }

    /**
     * Stores a decision and matches the group of the document again (inside the write unit).
     */
    private function storeDecision(TenantId $tenant, DocumentId $id, ThreeWayMatch $decided): bool
    {
        $this->matches->save($decided);
        $key = $this->matches->orderKeyOf($tenant, $id);
        if ($key !== null) {
            $this->rematch($tenant, $key);
        }

        return true;
    }

    /**
     * The order key of a purchase order number in a tenant: `HMAC-SHA256(key_secret, label ‖ 0x00 ‖ tenant ‖ 0x00 ‖
     * normalised number)`, hex (null for an empty number, or one holding any `*`).
     */
    public function orderKey(TenantId $tenant, ?string $number): ?string
    {
        if ($number === null || str_contains($number, '*')) {
            return null;
        }
        // ZNV-v-I4: NFC (composed and decomposed letters alike; symfony/string brings the polyfill), Unicode digits
        // as ASCII, full upper case (ß => SS, ı => I), then letters and digits only.
        $composed = Normalizer::normalize($number, Normalizer::FORM_C);
        $normal   = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtoupper(PanMasker::folded(is_string($composed) ? $composed : $number)));

        return $normal === '' ? null : hash_hmac('sha256', self::KEY_LABEL . "\0" . $tenant->value . "\0" . $normal, (string) $this->keySecret);
    }

    /**
     * Matches the documents of one order key again and stores the proposals: new pairs are proposed, pairs that no
     * longer hold are removed, the others get their new issues and keep their decision.
     */
    private function rematch(TenantId $tenant, string $key): void
    {
        $docs = [];
        foreach ($this->matches->withOrderKey($tenant, $key, $this->maxGroup) as $id) {
            $doc = $this->load($tenant, $id);
            if ($doc instanceof Extraction && in_array($doc->documentType, self::TYPES, true) && self::eligible($doc)) {
                $docs[$doc->id->value] = $doc;
            }
        }
        ksort($docs);
        $lines = [];
        $index = [];
        foreach ($docs as $id => $doc) {
            $lines[$id] = self::linesOf($doc);
            $index[$id] = self::index($lines[$id]);
        }
        $existing = [];
        foreach ($docs as $doc) {
            foreach ($this->matches->matchesOf($tenant, $doc->id) as $match) {
                $existing[$match->key()] = $match;
            }
        }
        $pairs = [];
        $ids   = array_keys($docs);
        foreach ($ids as $i => $a) {
            for ($j = $i + 1, $n = count($ids); $j < $n; ++$j) {
                $b = $ids[$j];
                if ($docs[$a]->documentType !== $docs[$b]->documentType && self::sameSupplier($docs[$a], $docs[$b])) {
                    $pairs[ThreeWayMatch::keyOf($docs[$a]->id, $docs[$b]->id)] = [$docs[$a], $docs[$b]];
                }
            }
        }
        $deliveries = $this->deliveries($docs, $pairs, $existing, $lines, $index);
        $now        = $this->clock->now();
        foreach ($pairs as $pairKey => [$a, $b]) {
            $issues = $this->compare($a, $b, $lines, $index, $deliveries);
            $prev   = $existing[$pairKey] ?? null;
            if ($prev === null) {
                $this->matches->save(ThreeWayMatch::pair($tenant, $a->id, $a->documentType, $b->id, $b->documentType, $issues, $now));
            } elseif ($prev->issues !== $issues) {
                $this->matches->save($prev->withIssues($issues, $now));
            }
        }
        foreach ($existing as $pairKey => $match) {
            if (!isset($pairs[$pairKey])) {
                $this->matches->delete($tenant, $match->extractionId, $match->relatedId);
            }
        }
    }

    /**
     * What every delivery note of the group delivered against each invoice and purchase order, computed once per group
     * (ZNV-L1): per document id, the delivered sum of each of its lines and, per delivery note, the line pairing. Notes
     * whose proposal with the document is rejected, and documents above `max_lines`, are left out.
     *
     * @param array<string, Extraction> $docs
     * @param array<string, array{Extraction, Extraction}> $pairs
     * @param array<string, ThreeWayMatch> $existing
     * @param array<string, list<array{string, string, Decimal|null, Decimal|null}>> $lines
     * @param array<string, array<int, array<string, list<int>>>> $index
     *
     * @return array<string, array{sums: array<int, Decimal>, paired: array<string, array<int, int>>}>
     */
    private function deliveries(array $docs, array $pairs, array $existing, array $lines, array $index): array
    {
        $out = [];
        foreach ($docs as $id => $doc) {
            if ($doc->documentType === DeliveryNoteType::NAME || $this->tooLong($lines[$id])) {
                continue;
            }
            $sums   = [];
            $paired = [];
            foreach ($docs as $noteId => $note) {
                $pairKey = ThreeWayMatch::keyOf($doc->id, $note->id);
                if ($note->documentType !== DeliveryNoteType::NAME || !isset($pairs[$pairKey]) || $this->tooLong($lines[$noteId]) || ($existing[$pairKey] ?? null)?->decision === MatchDecision::Rejected) {
                    continue;
                }
                $paired[$noteId] = self::pairLines($lines[$id], $lines[$noteId], $index[$noteId]);
                foreach ($paired[$noteId] as $i => $k) {
                    $qty      = $lines[$noteId][$k][2];
                    $sums[$i] = ($sums[$i] ?? Decimal::zero())->plus($qty instanceof Decimal ? $qty : Decimal::zero());
                }
            }
            $out[$id] = ['sums' => $sums, 'paired' => $paired];
        }

        return $out;
    }

    /**
     * Whether a document has more lines than are compared (`max_lines`).
     *
     * @param list<array{string, string, Decimal|null, Decimal|null}> $lines
     */
    private function tooLong(array $lines): bool
    {
        return count($lines) > $this->maxLines;
    }

    /**
     * The issues of a pair (`$a` has the lower id), from the point of view of `$a`.
     *
     * @param array<string, list<array{string, string, Decimal|null, Decimal|null}>> $lines
     * @param array<string, array<int, array<string, list<int>>>> $index
     * @param array<string, array{sums: array<int, Decimal>, paired: array<string, array<int, int>>}> $deliveries
     *
     * @return list<array{code: string, line: int|null, related_line: int|null}>
     */
    private function compare(Extraction $a, Extraction $b, array $lines, array $index, array $deliveries): array
    {
        if ($this->tooLong($lines[$a->id->value]) || $this->tooLong($lines[$b->id->value])) {
            return [self::issue('too_many_lines', null, null)];
        }
        $note  = $a->documentType === DeliveryNoteType::NAME ? $a : ($b->documentType === DeliveryNoteType::NAME ? $b : null);
        $other = $note === $a ? $b : $a;
        if (!$note instanceof Extraction) {
            // Invoice and purchase order.
            [$invoice, $order] = $a->documentType === InvoiceType::NAME ? [$a, $b] : [$b, $a];
            $issues            = $this->invoiceAgainstOrder($invoice, $order, $lines[$invoice->id->value], $lines[$order->id->value], $index[$order->id->value]);

            return $invoice === $a ? $issues : self::turned($issues);
        }
        $delivered = $deliveries[$other->id->value] ?? ['sums' => [], 'paired' => []];
        $issues    = $this->againstDeliveries($other, $lines[$other->id->value], $index[$other->id->value], $lines[$note->id->value], $delivered['sums'], $delivered['paired'][$note->id->value] ?? []);

        return $other === $a ? $issues : self::turned($issues);
    }

    /**
     * Invoice lines against order lines: `not_ordered`, `price_mismatch`, `quantity_mismatch` (invoice first).
     *
     * @param list<array{string, string, Decimal|null, Decimal|null}> $invoiced
     * @param list<array{string, string, Decimal|null, Decimal|null}> $ordered
     * @param array<int, array<string, list<int>>> $orderIndex
     *
     * @return list<array{code: string, line: int|null, related_line: int|null}>
     */
    private function invoiceAgainstOrder(Extraction $invoiceDoc, Extraction $orderDoc, array $invoiced, array $ordered, array $orderIndex): array
    {
        $invoice = Invoice::fromArray($invoiceDoc->payload);
        $order   = PurchaseOrder::fromArray($orderDoc->payload);
        $issues  = [];
        if ($invoice->currency !== null && $order->currency !== null && $invoice->currency !== $order->currency) {
            $issues[] = self::issue('price_mismatch', null, null);
        }
        $price    = Decimal::of($this->priceTolerance);
        $quantity = Decimal::of($this->quantityTolerance);
        $paired   = self::pairLines($invoiced, $ordered, $orderIndex);
        foreach ($invoiced as $i => [, , $qty, $unitPrice]) {
            $j = $paired[$i] ?? null;
            if ($j === null) {
                $issues[] = self::issue('not_ordered', $i, null);
                continue;
            }
            [, , $orderedQty, $orderedPrice] = $ordered[$j];
            if ($unitPrice instanceof Decimal && $orderedPrice instanceof Decimal && !$unitPrice->near($orderedPrice, $price)) {
                $issues[] = self::issue('price_mismatch', $i, $j);
            }
            if ($qty instanceof Decimal && $orderedQty instanceof Decimal && $qty->minus($orderedQty)->units > $quantity->units) {
                $issues[] = self::issue('quantity_mismatch', $i, $j);
            }
        }

        return $issues;
    }

    /**
     * An invoice or purchase order against one delivery note of its group (the invoice or order first): delivery note
     * lines on neither are `not_ordered`; each line of the invoice or order is compared with what every delivery note
     * whose proposal with it is not rejected delivered (`not_delivered`, `quantity_mismatch`).
     *
     * @param list<array{string, string, Decimal|null, Decimal|null}> $lines the invoice or order lines
     * @param array<int, array<string, list<int>>> $index their index
     * @param list<array{string, string, Decimal|null, Decimal|null}> $noteLines
     * @param array<int, Decimal> $delivered the delivered sum of each line ({@see self::deliveries()})
     * @param array<int, int> $here the pairing of its lines with this note (empty when the proposal is rejected)
     *
     * @return list<array{code: string, line: int|null, related_line: int|null}>
     */
    private function againstDeliveries(Extraction $doc, array $lines, array $index, array $noteLines, array $delivered, array $here): array
    {
        $issues  = [];
        $reverse = self::pairLines($noteLines, $lines, $index);
        foreach ($noteLines as $k => $unused) {
            if (!isset($reverse[$k])) {
                $issues[] = self::issue('not_ordered', null, $k);
            }
        }
        $tolerance = Decimal::of($this->quantityTolerance);
        $invoice   = $doc->documentType === InvoiceType::NAME;
        foreach ($lines as $i => [, , $qty]) {
            $sum = $delivered[$i] ?? null;
            if (!$sum instanceof Decimal || $sum->units === 0) {
                $issues[] = self::issue('not_delivered', $i, $here[$i] ?? null);
                continue;
            }
            if ($qty instanceof Decimal && ($invoice ? $qty->minus($sum) : $sum->minus($qty))->units > $tolerance->units) {
                $issues[] = self::issue('quantity_mismatch', $i, $here[$i] ?? null);
            }
        }

        return $issues;
    }

    /**
     * The lines of an invoice, order or delivery note as `[code, description, quantity, unit price]`, code and
     * description already folded ({@see self::word()}; '' for none). Read once per document and group.
     *
     * @return list<array{string, string, Decimal|null, Decimal|null}>
     */
    private static function linesOf(Extraction $doc): array
    {
        $out = [];
        if ($doc->documentType === InvoiceType::NAME) {
            foreach (Invoice::fromArray($doc->payload)->lines as $line) {
                $out[] = ['', self::word($line->description), $line->quantity, $line->unitPrice];
            }
        } elseif ($doc->documentType === PurchaseOrderType::NAME) {
            foreach (PurchaseOrder::fromArray($doc->payload)->lines as $line) {
                $out[] = [self::word($line->code), self::word($line->description), $line->quantity, $line->unitPrice];
            }
        } else {
            foreach (DeliveryNote::fromArray($doc->payload)->lines as $line) {
                $out[] = [self::word($line->code), self::word($line->description), $line->quantity, null];
            }
        }

        return $out;
    }

    /**
     * The positions of the lines by folded code (0) and folded description (1), in order.
     *
     * @param list<array{string, string, Decimal|null, Decimal|null}> $lines
     *
     * @return array<int, array<string, list<int>>>
     */
    private static function index(array $lines): array
    {
        $index = [0 => [], 1 => []];
        foreach ($lines as $j => $line) {
            foreach ([0, 1] as $field) {
                if ($line[$field] !== '') {
                    $index[$field][$line[$field]][] = $j;
                }
            }
        }

        return $index;
    }

    /**
     * Pairs the lines of `$left` with those of `$right` (left index => right index): by code when both have one, then
     * by description, then, when both lists are as long, the lines left over in order, unless both have a code or a
     * description and they differ. Each right line is used once: the first unused one with the same code or
     * description, found through the index of `$right` ({@see self::index()}), so the cost is linear in the lines.
     *
     * @param list<array{string, string, Decimal|null, Decimal|null}> $left
     * @param list<array{string, string, Decimal|null, Decimal|null}> $right
     * @param array<int, array<string, list<int>>> $index the index of `$right`
     *
     * @return array<int, int>
     */
    private static function pairLines(array $left, array $right, array $index): array
    {
        $paired = [];
        $used   = [];
        $next   = [0 => [], 1 => []];
        foreach ([0, 1] as $field) {
            foreach ($left as $i => $line) {
                $value = $line[$field];
                if (isset($paired[$i]) || $value === '') {
                    continue;
                }
                $bucket = $index[$field][$value] ?? [];
                $at     = $next[$field][$value] ?? 0;
                while (isset($bucket[$at]) && isset($used[$bucket[$at]])) {
                    ++$at;
                }
                if (isset($bucket[$at])) {
                    $paired[$i]         = $bucket[$at];
                    $used[$bucket[$at]] = true;
                    ++$at;
                }
                $next[$field][$value] = $at;
            }
        }
        if (count($left) === count($right)) {
            $rest = array_values(array_diff(array_keys($right), array_keys($used)));
            foreach (array_values(array_diff(array_keys($left), array_keys($paired))) as $n => $i) {
                $j = $rest[$n];
                if (self::compatible($left[$i], $right[$j])) {
                    $paired[$i] = $j;
                }
            }
        }

        return $paired;
    }

    /**
     * Whether two lines may be the same: no code and no description that both have and that differ.
     *
     * @param array{string, string, Decimal|null, Decimal|null} $a
     * @param array{string, string, Decimal|null, Decimal|null} $b
     */
    private static function compatible(array $a, array $b): bool
    {
        foreach ([0, 1] as $field) {
            $p = $a[$field];
            $q = $b[$field];
            if ($p !== '' && $q !== '' && $p !== $q) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether two documents name the same supplier: the same tax id when both have one, else the same name when both
     * have one.
     */
    private static function sameSupplier(Extraction $a, Extraction $b): bool
    {
        $p = self::supplierOf($a);
        $q = self::supplierOf($b);
        if ($p->taxId !== null && $q->taxId !== null) {
            return $p->taxId === $q->taxId;
        }

        return self::word($p->name) !== '' && self::word($p->name) === self::word($q->name);
    }

    /**
     * The supplier of a document: the invoice issuer, the order or delivery note supplier.
     */
    private static function supplierOf(Extraction $doc): Party
    {
        return match ($doc->documentType) {
            InvoiceType::NAME       => Invoice::fromArray($doc->payload)->issuer,
            PurchaseOrderType::NAME => PurchaseOrder::fromArray($doc->payload)->supplier,
            default                 => DeliveryNote::fromArray($doc->payload)->supplier,
        };
    }

    /**
     * The purchase order number a document carries.
     */
    private static function orderNumber(Extraction $doc): ?string
    {
        return match ($doc->documentType) {
            InvoiceType::NAME       => Invoice::fromArray($doc->payload)->orderNumber,
            PurchaseOrderType::NAME => PurchaseOrder::fromArray($doc->payload)->number,
            default                 => DeliveryNote::fromArray($doc->payload)->orderNumber,
        };
    }

    /**
     * Whether a document takes part in the match: pending review or approved, with its data.
     */
    private static function eligible(Extraction $doc): bool
    {
        return in_array($doc->status, [ExtractionStatus::PendingReview, ExtractionStatus::Approved], true) && !$doc->isDataPurged() && $doc->payload !== [];
    }

    /**
     * A document of the tenant, or null when it is gone or its data cannot be read.
     */
    private function load(TenantId $tenant, DocumentId $id): ?Extraction
    {
        try {
            return $this->store->findForTenant($tenant, $id);
        } catch (Throwable $e) {
            $this->logger->warning('Document extract: a document of a three-way match cannot be read; it is left out.', ['document_id' => $id->value, 'exception_class' => $e::class]);

            return null;
        }
    }

    /**
     * Text compared case-, spacing- and punctuation-blind ('' for none).
     */
    private static function word(?string $text): string
    {
        return $text === null ? '' : (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text));
    }

    /**
     * One issue.
     *
     * @return array{code: string, line: int|null, related_line: int|null}
     */
    private static function issue(string $code, ?int $line, ?int $related): array
    {
        return ['code' => $code, 'line' => $line, 'related_line' => $related];
    }

    /**
     * Issues seen from the other document.
     *
     * @param list<array{code: string, line: int|null, related_line: int|null}> $issues
     *
     * @return list<array{code: string, line: int|null, related_line: int|null}>
     */
    private static function turned(array $issues): array
    {
        $out = [];
        foreach ($issues as $issue) {
            $out[] = self::issue($issue['code'], $issue['related_line'], $issue['line']);
        }

        return $out;
    }
}
