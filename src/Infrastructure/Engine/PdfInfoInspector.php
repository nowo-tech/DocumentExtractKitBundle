<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Engine;

use Nowo\DocumentExtractKitBundle\Domain\Port\PdfFacts;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfInspectorInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandRunnerInterface;

use function abs;
use function array_values;
use function is_executable;
use function is_file;
use function ksort;
use function max;
use function preg_match;
use function preg_match_all;

use const PREG_SET_ORDER;

/**
 * {@see PdfInspectorInterface} on `pdfinfo` (poppler-utils): reads the page count of the document (pages inside
 * compressed object streams included) and, with `-box`, the size and the MediaBox of the first pages. Runs with an
 * argument list and a total and an idle timeout; any failure or unreadable answer is `null` (callers refuse).
 */
final readonly class PdfInfoInspector implements PdfInspectorInterface
{
    /** Number in pdfinfo's output (`%g` may print an exponent). */
    private const NUMBER = '(-?[0-9]+(?:\.[0-9]+)?(?:e[+-]?[0-9]+)?)';

    /**
     * @param string $binary path of `pdfinfo` (env-only)
     */
    public function __construct(
        private CommandRunnerInterface $runner,
        private string $binary = '/usr/bin/pdfinfo',
        private float $timeout = 10.0,
        private float $idleTimeout = 10.0,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function inspect(string $path, int $sizes = 1): ?PdfFacts
    {
        $result = $this->runner->run([$this->binary, '-f', '1', '-l', (string) max(1, $sizes), '-box', $path], $this->timeout, $this->idleTimeout);
        if (!$result->succeeded()) {
            return null;
        }

        return self::parse($result->output);
    }

    /**
     * Whether the configured `pdfinfo` is an executable file (diagnostics and the intake refusal reason).
     */
    public function available(): bool
    {
        return is_file($this->binary) && is_executable($this->binary);
    }

    /**
     * Reads pdfinfo's answer: `Pages:` (required, exactly one such line, at least 1) and every `size:` / `MediaBox:`
     * line, single-page (`Page size:`) or numbered (`Page    2 size:`); each page keeps the largest width and height
     * found.
     *
     * pdfinfo prints the document's Info strings (Title, Subject, Author…) verbatim and BEFORE the real `Pages:`
     * line, so a string holding a newline can forge any line. A second line starting with `Pages:` (whatever
     * follows) therefore makes the count unknown (null, the caller refuses) instead of trusting the first or the last
     * one. A forged size line can only make a page larger (each page keeps the largest size), never smaller.
     */
    public static function parse(string $output): ?PdfFacts
    {
        if (preg_match_all('/^Pages:/m', $output) !== 1) {
            return null;
        }
        if (preg_match('/^Pages:[ \t]+([0-9]{1,9})[ \t]*$/m', $output, $match) !== 1 || (int) $match[1] < 1) {
            return null;
        }
        $sizes = [];
        preg_match_all('/^Page[ \t]+(?:([0-9]{1,9})[ \t]+)?size:[ \t]+' . self::NUMBER . ' x ' . self::NUMBER . ' pts/mi', $output, $lines, PREG_SET_ORDER);
        foreach ($lines as $line) {
            $sizes = self::keep($sizes, (int) ($line[1] !== '' ? $line[1] : 1), (float) $line[2], (float) $line[3]);
        }
        preg_match_all('/^(?:Page[ \t]+([0-9]{1,9})[ \t]+)?MediaBox:[ \t]+' . self::NUMBER . '[ \t]+' . self::NUMBER . '[ \t]+' . self::NUMBER . '[ \t]+' . self::NUMBER . '/mi', $output, $boxes, PREG_SET_ORDER);
        foreach ($boxes as $box) {
            $sizes = self::keep($sizes, (int) ($box[1] !== '' ? $box[1] : 1), abs((float) $box[4] - (float) $box[2]), abs((float) $box[5] - (float) $box[3]));
        }
        ksort($sizes);

        return new PdfFacts((int) $match[1], array_values($sizes));
    }

    /**
     * Keeps the largest width and height seen for a page.
     *
     * @param array<int, array{float, float}> $sizes
     *
     * @return array<int, array{float, float}>
     */
    private static function keep(array $sizes, int $page, float $width, float $height): array
    {
        [$w, $h]      = $sizes[$page] ?? [0.0, 0.0];
        $sizes[$page] = [max($w, $width), max($h, $height)];

        return $sizes;
    }
}
