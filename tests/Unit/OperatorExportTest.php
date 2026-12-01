<?php

declare(strict_types=1);

namespace Ronu\PaymentGateways\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ronu\PaymentGateways\Orchestration\{Operator, OperatorExport, PaymentError};

final class OperatorExportTest extends TestCase
{
    public function test_csv_has_a_bom_the_columns_iso_dates_and_crlf(): void
    {
        $csv = OperatorExport::csv([[
            'reference' => '8fdec4d4-0000-4000-8000-000000000001', 'createdAt' => 1796077754, 'subject' => 'invoice-a', 'attempt' => 2,
            'account' => 'mp-ar', 'amount' => '120.00', 'currency' => 'ARS', 'financialState' => 'captured', 'fulfillmentState' => 'delivered',
            'compensationState' => 'not_requested', 'capturedAmount' => '120.00', 'refundedAmount' => '0.00', 'secret' => 'never',
        ]]);
        self::assertStringStartsWith("\u{FEFF}reference,createdAt,subject,attempt,account,amount,currency,", $csv);
        self::assertStringEndsWith("\r\n", $csv);
        $lines = explode("\r\n", trim(substr($csv, 3)));
        self::assertCount(2, $lines);
        self::assertSame('8fdec4d4-0000-4000-8000-000000000001,'.gmdate('Y-m-d\TH:i:s\Z', 1796077754).',invoice-a,2,mp-ar,120.00,ARS,captured,delivered,not_requested,120.00,0.00', $lines[1]);
        self::assertStringNotContainsString('never', $csv);
    }

    public function test_a_cell_a_spreadsheet_would_run_is_neutralised_and_quotes_survive(): void
    {
        foreach (['=HYPERLINK("x")', '+1', '-1', '@SUM(A1)', "\tx"] as $subject) {
            $line = explode("\r\n", OperatorExport::csv([['subject' => $subject]]))[1];
            $cells = str_getcsv($line, ',', '"', '');
            self::assertSame("'".$subject, $cells[2], $subject);
        }
        $cells = str_getcsv(explode("\r\n", OperatorExport::csv([['subject' => 'a,"b"']]))[1], ',', '"', '');
        self::assertSame('a,"b"', $cells[2]);
        self::assertSame('', $cells[1], 'A missing creation date is an empty cell, not 1970.');
    }

    public function test_new_capabilities_are_explicit_and_has_needs_an_account(): void
    {
        $operator = new Operator('p', 't', 'u', ['a'], ['read', 'monitor', 'export', 'compensate']);
        self::assertTrue($operator->has('monitor'));
        self::assertTrue($operator->has('export'));
        self::assertFalse($operator->has('refund'));
        self::assertFalse((new Operator('p', 't', 'u', [], ['read', 'monitor']))->has('monitor'));
        $this->expectException(PaymentError::class);
        new Operator('p', 't', 'u', ['a'], ['read', 'delete']);
    }
}
