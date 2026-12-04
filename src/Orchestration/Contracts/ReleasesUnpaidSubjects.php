<?php

declare(strict_types=1);

namespace Ronu\PaymentGateways\Orchestration\Contracts;

/**
 * Optional (0.11.0): a product that holds something while a payment is open (stock, a seat, a venue's
 * capacity) and wants it back as soon as the provider says the payment ended WITHOUT money.
 *
 * The worker calls it for the outbox event `payment.failed`, emitted once when an unpaid payment
 * becomes `failed` or `canceled`. A product that does not implement this interface is not called:
 * the event is acknowledged and nothing happens (its hold simply expires as before).
 *
 * Not a guarantee that no money will ever arrive: with a hosted checkout (Mercado Pago Checkout Pro)
 * the buyer may retry on the same page after a decline, and a later capture is still delivered. A
 * product that released its hold must then refuse that delivery (`deliver()` → false), and the
 * payment is compensated (refunded) by the usual path.
 */
interface ReleasesUnpaidSubjects
{
    /**
     * Idempotent per eventId: persist the effect and the eventId together. Delivery can be repeated.
     *
     * @param array{version: int, reference: string, subject: string, minor: string, currency: string, state: 'failed'|'canceled'} $payload
     */
    public function release(string $eventId, string $subject, array $payload): void;
}
