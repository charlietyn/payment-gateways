<?php

declare(strict_types=1);

namespace Ronu\PaymentGateways\Orchestration;

use Ronu\PaymentGateways\Contracts\DisputeLookup;
use Ronu\PaymentGateways\Exceptions\UnsupportedOperation;
use Ronu\PaymentGateways\Orchestration\Contracts\DisputeEvidenceReader;

final class GatewayDisputeEvidenceReader implements DisputeEvidenceReader
{
    public function read(Account $account, string $paymentId, string $disputeId): ?DisputeEvidence
    {
        // A Checkout Pro intent records a PREFERENCE, not the payment the provider's case names: there is
        // no individual evidence to read it with. Said by name instead of failing as a generic outage after
        // two pointless provider calls (0.11). Orders accounts read disputes as before.
        if (!$account->gateway instanceof DisputeLookup || $account->apiFamily === 'checkout_pro') {
            throw new PaymentError('dispute_lookup_unsupported', 503);
        }
        try {
            $evidence = $account->gateway->getDispute($paymentId, $disputeId, $account->merchant);
        } catch (UnsupportedOperation) {
            throw new PaymentError('dispute_lookup_unsupported', 503);
        }
        return $evidence === null ? null : new DisputeEvidence($evidence->id, $evidence->paymentId, $evidence->amount, $evidence->state);
    }
}
