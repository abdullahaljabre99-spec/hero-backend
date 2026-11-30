<?php

namespace App\Domain\Subscription\Services;

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Domain\Subscription\Models\Invoice;
use App\Domain\Subscription\Models\Payment;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PaymentService
{
    public function recordManualPayment(
        Company $company,
        Invoice $invoice,
        User $recordedBy,
        string $amount,
        string $paymentMethod,
        ?string $reference,
        string $idempotencyKey,
    ): Payment {
        $amountMinor = $this->toMinorUnits($amount, 'payment amount');
        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('Payment amount must be greater than zero.');
        }

        $paymentMethod = trim($paymentMethod);
        $idempotencyKey = trim($idempotencyKey);

        if ($paymentMethod === '' || strlen($paymentMethod) > 50) {
            throw new InvalidArgumentException('Payment method must contain between 1 and 50 characters.');
        }

        if ($reference !== null && strlen($reference) > 255) {
            throw new InvalidArgumentException('Payment reference cannot exceed 255 characters.');
        }

        if ($idempotencyKey === '' || strlen($idempotencyKey) > 100) {
            throw new InvalidArgumentException('Idempotency key must contain between 1 and 100 characters.');
        }

        if (! $recordedBy->exists || $recordedBy->getKey() === null) {
            throw new InvalidArgumentException('A persisted user is required to record a payment.');
        }

        try {
            return DB::transaction(function () use (
                $company,
                $invoice,
                $recordedBy,
                $amountMinor,
                $paymentMethod,
                $reference,
                $idempotencyKey,
            ): Payment {
                $lockedInvoice = $company->invoices()
                    ->whereKey($invoice->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $existing = Payment::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing !== null) {
                    $this->assertSameRequest(
                        $existing,
                        $lockedInvoice,
                        $recordedBy,
                        $amountMinor,
                        $paymentMethod,
                        $reference,
                    );

                    return $existing;
                }

                if (in_array($lockedInvoice->status, ['paid', 'void'], true)) {
                    throw new DomainException('Payments cannot be recorded for a paid or void invoice.');
                }

                if (! in_array($lockedInvoice->status, ['open', 'partially_paid', 'overdue'], true)) {
                    throw new DomainException(sprintf(
                        'Payments cannot be recorded for an invoice with status "%s".',
                        $lockedInvoice->status,
                    ));
                }

                $totalMinor = $this->toMinorUnits((string) $lockedInvoice->total, 'invoice total');
                $paidMinor = $this->toMinorUnits((string) $lockedInvoice->amount_paid, 'invoice amount paid');

                if ($totalMinor < 0 || $paidMinor < 0 || $paidMinor > $totalMinor) {
                    throw new DomainException('The invoice has an invalid total or paid amount.');
                }

                $remainingMinor = $totalMinor - $paidMinor;
                if ($amountMinor > $remainingMinor) {
                    throw new DomainException('Payment amount exceeds the invoice balance due.');
                }

                $currency = (string) $lockedInvoice->currency;
                $nextPaidMinor = $paidMinor + $amountMinor;
                $nextRemainingMinor = $totalMinor - $nextPaidMinor;
                $nextStatus = $nextRemainingMinor === 0
                    ? 'paid'
                    : ($nextPaidMinor === 0 ? 'open' : 'partially_paid');
                $paidAt = Carbon::now();

                $payment = $lockedInvoice->payments()->create([
                    'company_id' => $lockedInvoice->company_id,
                    'amount' => $this->fromMinorUnits($amountMinor),
                    'currency' => $currency,
                    'status' => 'succeeded',
                    'payment_method' => $paymentMethod,
                    'reference' => $reference,
                    'idempotency_key' => $idempotencyKey,
                    'paid_at' => $paidAt,
                    'recorded_by' => $recordedBy->getKey(),
                ]);

                $lockedInvoice->forceFill([
                    'amount_paid' => $this->fromMinorUnits($nextPaidMinor),
                    'status' => $nextStatus,
                    'paid_at' => $nextStatus === 'paid' ? $paidAt : null,
                ])->save();

                if ($nextStatus === 'paid') {
                    app(SubscriptionRenewalService::class)->renew($company, $lockedInvoice, $payment);
                }

                return $payment;
            });
        } catch (QueryException $exception) {
            if (! $this->isIdempotencyKeyUniqueViolation($exception)) {
                throw $exception;
            }

            $existing = Payment::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing === null) {
                throw $exception;
            }

            $invoiceForReplay = $company->invoices()
                ->whereKey($invoice->getKey())
                ->firstOrFail();

            $this->assertSameRequest(
                $existing,
                $invoiceForReplay,
                $recordedBy,
                $amountMinor,
                $paymentMethod,
                $reference,
            );

            return $existing;
        }
    }

    private function isIdempotencyKeyUniqueViolation(QueryException $exception): bool
    {
        $previous = $exception->getPrevious();
        $errorInfo = $exception->errorInfo ?? null;

        if (! is_array($errorInfo) && $previous instanceof \PDOException) {
            $errorInfo = $previous->errorInfo ?? null;
        }

        if (! is_array($errorInfo)) {
            return false;
        }

        $sqlState = (string) ($errorInfo[0] ?? '');
        $driverCode = (int) ($errorInfo[1] ?? 0);
        $message = strtolower(implode(' ', array_filter([
            (string) ($errorInfo[2] ?? ''),
            $previous instanceof \Throwable ? $previous->getMessage() : '',
            $exception->getMessage(),
        ])));
        $hasNamedConstraint = str_contains($message, 'payments_idempotency_key_unique');

        if ($sqlState === '23505') {
            return $hasNamedConstraint;
        }

        if ($sqlState === '23000' && in_array($driverCode, [1062, 2601, 2627], true)) {
            return $hasNamedConstraint;
        }

        return in_array($driverCode, [19, 2067], true)
            && in_array($sqlState, ['23000', 'HY000'], true)
            && preg_match('/unique constraint failed:\s*payments\.idempotency_key/i', $message) === 1;
    }

    private function assertSameRequest(
        Payment $payment,
        Invoice $invoice,
        User $recordedBy,
        int $amountMinor,
        string $paymentMethod,
        ?string $reference,
    ): void {
        $sameRequest = $payment->status === 'succeeded'
            && (string) $payment->company_id === (string) $invoice->company_id
            && (string) $payment->invoice_id === (string) $invoice->getKey()
            && (string) $payment->recorded_by === (string) $recordedBy->getKey()
            && (string) $payment->currency === (string) $invoice->currency
            && $this->toMinorUnits((string) $payment->amount, 'existing payment amount') === $amountMinor
            && $payment->payment_method === $paymentMethod
            && $payment->reference === $reference;

        if (! $sameRequest) {
            throw new DomainException('Idempotency key was already used with different payment data.');
        }
    }

    private function toMinorUnits(string $amount, string $field): int
    {
        $amount = trim($amount);

        if (! preg_match('/\A\d+(?:\.\d{1,2})?\z/', $amount)) {
            throw new InvalidArgumentException(sprintf('%s must be a non-negative decimal with at most two fraction digits.', ucfirst($field)));
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $whole = ltrim($whole, '0') ?: '0';

        if (strlen($whole) > 12) {
            throw new InvalidArgumentException(sprintf('%s exceeds the supported precision.', ucfirst($field)));
        }

        $fraction = str_pad($fraction, 2, '0');

        return ((int) $whole * 100) + (int) $fraction;
    }

    private function fromMinorUnits(int $amount): string
    {
        return intdiv($amount, 100).'.'.str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
    }
}
