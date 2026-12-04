<?php

declare(strict_types=1);

namespace Ronu\PaymentGateways\Orchestration\Laravel\Products;

/**
 * Optional (0.12.0) for a TableSubjectAdapter whose status column does not hold the status itself but a
 * reference to it: a foreign key to a master/catalog table (`status_id` → `masters.statuses.id`).
 *
 * `payments.product.status` keeps declaring LOGICAL codes (`payable: ['PENDING_PAYMENT']`, `paid: 'PAID'`);
 * this resolver says which value of the column stands for each code. The adapter writes the resolved
 * value and reads the row's value back to its code. Without a resolver the codes are the column values
 * (the behaviour before 0.12.0).
 *
 * Declared as `payments.product.status.resolver => YourResolver::class`, built by the container. The
 * library never knows how the project organises its masters: that is the project's (or its generator's)
 * business. Called once per code and cached for the adapter's lifetime.
 */
interface StatusResolver
{
    /**
     * The column value that stands for $code, or null when the code does not exist (the adapter then
     * reports itself not ready instead of writing a wrong status).
     */
    public function stored(string $code): string|int|null;
}
