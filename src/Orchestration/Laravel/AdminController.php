<?php

declare(strict_types=1);

namespace Ronu\PaymentGateways\Orchestration\Laravel;

use Illuminate\Http\{JsonResponse, Request, Response};
use Ronu\PaymentGateways\Money;
use Ronu\PaymentGateways\Orchestration\Contracts\FailureReporter;
use Ronu\PaymentGateways\Orchestration\{Operator, OperatorConsole, OperatorExport, PaymentError};

/**
 * Back-office payment API (0.10.0). Mount it on the application's authenticated ADMIN channel.
 *
 * Every action resolves the operator through the project's OperatorAdapter first, so authorization
 * never depends on a route middleware being enabled. Visibility is project + tenant + accounts; a
 * payment outside it answers 404 exactly like an unknown reference. There is no CRUD on the inbox,
 * outbox or the financial state, and no console command is reachable from here: the only writes are
 * an operator refund (Idempotency-Key, never retried here), bringing a pending reconciliation
 * forward (never resetting an exhausted one) and (0.11) recording the evidence of a requested
 * compensation's resolution, which moves no money.
 *
 * 0.11 also serves the queue health scoped to the operator (health), the CSV of the filtered list
 * (export) and the filters createdFrom / createdTo (epoch seconds) and attention=1.
 */
final class AdminController
{
    private const FILTER_RULES = [
        'state' => null,
        'fulfillment' => null,
        'account' => '/^[a-z][a-z0-9_-]{0,62}$/D',
        'reference' => '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D',
        'subject' => '/^[A-Za-z0-9_.:\/-]{1,128}$/D',
    ];

    /** The widest creation range one request may ask for (filters and export). */
    private const MAX_RANGE_SECONDS = 366 * 86400;

    public function __construct(private PaymentRuntime $runtime)
    {
    }

    public function index(Request $request): JsonResponse
    {
        return $this->respond($request, function (Operator $operator) use ($request): array {
            $query = $request->query->all();
            $filters = self::filters($query, ['page', 'perPage']);
            $page = self::integer($query['page'] ?? '1', 1, 10000);
            $perPage = self::integer($query['perPage'] ?? '25', 1, 100);
            return $this->runtime->console()->list($operator, $filters, $page, $perPage) + ['httpStatus' => 200];
        });
    }

    /**
     * The filtered list as CSV (0.11), at most OperatorConsole::EXPORT_LIMIT rows; `X-Export-Truncated`
     * says when there were more. Errors answer JSON like every other action.
     */
    public function export(Request $request): Response|JsonResponse
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            $operator = $this->runtime->operators()->operator($request);
            $result = $this->runtime->console()->export($operator, self::filters($request->query->all(), []));
            $this->runtime->recordOperatorAction(new Events\OperatorActionRecorded($operator->auditId(), 'export', '*', 'rows:'.count($result['rows']).($result['truncated'] ? ':truncated' : '')));
            return new Response(OperatorExport::csv($result['rows']), 200, $headers + [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="payments-'.gmdate('Ymd-His').'.csv"',
                'X-Export-Rows' => (string) count($result['rows']),
                'X-Export-Truncated' => $result['truncated'] ? 'true' : 'false',
            ]);
        } catch (PaymentError $error) {
            return new JsonResponse(['error' => $error->reason], $error->httpStatus, $headers);
        } catch (\Throwable $error) {
            try {
                $this->runtime->failures()->report(FailureReporter::REQUEST, $error, array_filter(['route' => $request->route()?->getName()], 'is_string'));
            } catch (\Throwable) {
            }
            return new JsonResponse(['error' => 'payment_unavailable'], 503, $headers);
        }
    }

    /** Queue health scoped to the operator (0.11): conditions and counts, never an action to run. */
    public function health(Request $request): JsonResponse
    {
        return $this->respond($request, fn (Operator $operator): array => ['data' => $this->runtime->console()->health($operator), 'httpStatus' => 200]);
    }

    /**
     * Records the business resolution of a requested compensation (0.11): `{ "evidence": "<ticket>" }`
     * and an Idempotency-Key. Never retried here; the same key answers the same receipt.
     */
    public function compensation(Request $request, string $reference): JsonResponse
    {
        return $this->respond($request, function (Operator $operator) use ($request, $reference): array {
            self::reference($reference);
            if (!$request->isJson() || strlen($request->getContent()) > 1024) {
                throw new PaymentError('invalid_request', 422);
            }
            $input = $request->json()->all();
            if (array_diff(array_keys($input), ['evidence']) || !is_string($input['evidence'] ?? null) || !preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $input['evidence'])) {
                throw new PaymentError('invalid_request', 422);
            }
            $key = $request->header('Idempotency-Key');
            if (!is_string($key)) {
                throw new PaymentError('invalid_idempotency_key', 422);
            }
            $result = $this->runtime->console()->resolveCompensation($operator, $reference, $input['evidence'], $key, $this->runtime->compensations());
            $this->runtime->recordOperatorAction(new Events\OperatorActionRecorded($operator->auditId(), 'compensation', $reference, (string) $result['compensationState'], (string) $result['receiptId']));
            return $result;
        });
    }

    /**
     * Validated operator filters. `extra` names the query keys the action also accepts (paging).
     *
     * @param array<string, mixed> $query
     * @param list<string> $extra
     * @return array<string, mixed>
     */
    private static function filters(array $query, array $extra): array
    {
        if (array_diff(array_keys($query), [...array_keys(self::FILTER_RULES), 'createdFrom', 'createdTo', 'attention', ...$extra])) {
            throw new PaymentError('invalid_request', 422);
        }
        $filters = [];
        foreach (self::FILTER_RULES as $key => $pattern) {
            if (!array_key_exists($key, $query) || $query[$key] === '') {
                continue;
            }
            $value = $query[$key];
            $valid = is_string($value) && match ($key) {
                'state' => in_array($value, OperatorConsole::FINANCIAL_STATES, true),
                'fulfillment' => in_array($value, OperatorConsole::FULFILLMENT_STATES, true),
                default => is_string($pattern) && (bool) preg_match($pattern, $value),
            };
            if (!$valid) {
                throw new PaymentError('invalid_request', 422);
            }
            $filters[$key] = $value;
        }
        foreach (['createdFrom', 'createdTo'] as $key) {
            if (array_key_exists($key, $query) && $query[$key] !== '') {
                if (!is_string($query[$key]) || !preg_match('/^(?:0|[1-9][0-9]{0,10})$/D', $query[$key])) {
                    throw new PaymentError('invalid_request', 422);
                }
                $filters[$key] = (int) $query[$key];
            }
        }
        if (isset($filters['createdFrom'], $filters['createdTo'])
            && ($filters['createdFrom'] > $filters['createdTo'] || $filters['createdTo'] - $filters['createdFrom'] > self::MAX_RANGE_SECONDS)) {
            throw new PaymentError('invalid_date_range', 422);
        }
        if (array_key_exists('attention', $query) && $query['attention'] !== '') {
            if ($query['attention'] !== '1') {
                throw new PaymentError('invalid_request', 422);
            }
            $filters['attention'] = true;
        }
        return $filters;
    }

    public function show(Request $request, string $reference): JsonResponse
    {
        return $this->respond($request, function (Operator $operator) use ($reference): array {
            self::reference($reference);
            return ['data' => $this->runtime->console()->detail($operator, $reference), 'httpStatus' => 200];
        });
    }

    public function refund(Request $request, string $reference): JsonResponse
    {
        return $this->respond($request, function (Operator $operator) use ($request, $reference): array {
            self::reference($reference);
            if (!$request->isJson() || strlen($request->getContent()) > 4096) {
                throw new PaymentError('invalid_request', 422);
            }
            $input = $request->json()->all();
            if (array_diff(array_keys($input), ['amount', 'currency']) || !is_string($input['amount'] ?? null) || !is_string($input['currency'] ?? null)
                || !preg_match('/^(?:0|[1-9][0-9]{0,17})(?:\.[0-9]{1,3})?$/D', $input['amount'])) {
                throw new PaymentError('invalid_request', 422);
            }
            $key = $request->header('Idempotency-Key');
            if (!is_string($key)) {
                throw new PaymentError('invalid_idempotency_key', 422);
            }
            try {
                $amount = Money::fromDecimal($input['amount'], $input['currency']);
            } catch (\Throwable) {
                throw new PaymentError('invalid_request', 422);
            }
            $result = $this->runtime->refunds()->requestAsOperator($operator, $reference, $amount, $key);
            $this->runtime->recordOperatorAction(new Events\OperatorActionRecorded($operator->auditId(), 'refund', $reference, $result['operationState'], $result['operationReference'], $result['amount'], $result['currency']));
            return $result;
        }, 'refund');
    }

    public function refundShow(Request $request, string $reference): JsonResponse
    {
        return $this->respond($request, function (Operator $operator) use ($reference): array {
            self::reference($reference);
            return $this->runtime->refunds()->viewForOperator($operator, $reference);
        });
    }

    public function reconcile(Request $request, string $reference): JsonResponse
    {
        return $this->respond($request, function (Operator $operator) use ($reference): array {
            self::reference($reference);
            $result = $this->runtime->console()->requestReconciliation($operator, $reference);
            $this->runtime->recordOperatorAction(new Events\OperatorActionRecorded($operator->auditId(), 'reconcile', $reference, $result['reconciliation']));
            return $result;
        }, 'reconcile');
    }

    private static function integer(mixed $value, int $min, int $max): int
    {
        if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,5}$/D', $value) || (int) $value < $min || (int) $value > $max) {
            throw new PaymentError('invalid_request', 422);
        }
        return (int) $value;
    }

    private static function reference(string $value): void
    {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $value)) {
            throw new PaymentError('not_found', 404);
        }
    }

    /** @param callable(Operator): array<string, mixed> $work */
    private function respond(Request $request, callable $work, ?string $write = null): JsonResponse
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            $data = $work($this->runtime->operators()->operator($request));
            $status = $data['httpStatus'];
            unset($data['httpStatus']);
            return new JsonResponse($data, $status, $headers);
        } catch (PaymentError $error) {
            return new JsonResponse(['error' => $error->reason], $error->httpStatus, $headers);
        } catch (\Throwable $error) {
            try {
                $this->runtime->failures()->report($write === null ? FailureReporter::REQUEST : FailureReporter::REFUND, $error, array_filter(['route' => $request->route()?->getName()], 'is_string'));
            } catch (\Throwable) {
            }
            // A write that failed here may still have reached the provider: the client must read, never resend.
            return new JsonResponse(['error' => 'payment_unavailable'], 503, $headers);
        }
    }
}
