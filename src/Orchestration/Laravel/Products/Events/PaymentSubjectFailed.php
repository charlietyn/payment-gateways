<?php

declare(strict_types=1);

namespace Ronu\PaymentGateways\Orchestration\Laravel\Products\Events;

/**
 * The payment ended WITHOUT money (`state` in the payload: failed or canceled) while the subject was still
 * pending. Release what the project holds for it (stock, a seat, a quota) here.
 *
 * The row keeps its status: with a hosted checkout the buyer may retry and pay later, and then
 * PaymentSubjectDelivered follows as usual. A listener that released the hold and wants to refuse that
 * later payment moves the row out of its payable status; the money is then compensated.
 *
 * At least once, like every PaymentSubjectEvent (listeners idempotent by `eventId`), and only while the row
 * is still pending: a replay after a later attempt paid it is not announced.
 */
final class PaymentSubjectFailed extends PaymentSubjectEvent
{
}
