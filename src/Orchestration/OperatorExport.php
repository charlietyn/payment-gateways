<?php

declare(strict_types=1);

namespace Ronu\PaymentGateways\Orchestration;

/**
 * The CSV an operator downloads to reconcile with a provider (0.11). Pure: rows in, bytes out.
 *
 * - UTF-8 with a BOM, so a spreadsheet opens accents correctly; RFC 4180 quoting, CRLF line ends.
 * - Identifiers, states and amounts only: no personal data, no provider ids, no bodies.
 * - A cell that a spreadsheet would read as a formula (= + - @, tab, carriage return) is prefixed with
 *   an apostrophe. A subject is product data and may carry anything.
 * - Dates are ISO-8601 in UTC: a reconciliation compares instants, not the operator's wall clock.
 */
final class OperatorExport
{
    public const COLUMNS = ['reference', 'createdAt', 'subject', 'attempt', 'account', 'amount', 'currency', 'financialState', 'fulfillmentState', 'compensationState', 'capturedAmount', 'refundedAmount'];

    /** @param list<array<string, mixed>> $rows */
    public static function csv(array $rows): string
    {
        $lines = [self::line(self::COLUMNS)];
        foreach ($rows as $row) {
            $cells = [];
            foreach (self::COLUMNS as $column) {
                $value = $row[$column] ?? '';
                if ($column === 'createdAt') {
                    $value = is_int($value) ? gmdate('Y-m-d\TH:i:s\Z', $value) : '';
                }
                $cells[] = is_scalar($value) ? (string) $value : '';
            }
            $lines[] = self::line($cells);
        }
        return "\u{FEFF}".implode("\r\n", $lines)."\r\n";
    }

    /** @param list<string> $cells */
    private static function line(array $cells): string
    {
        return implode(',', array_map(static function (string $cell): string {
            if ($cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                $cell = "'".$cell;
            }
            return preg_match('/[",\r\n\']/', $cell) ? '"'.str_replace('"', '""', $cell).'"' : $cell;
        }, $cells));
    }
}
