<?php

declare(strict_types=1);

namespace PaymosFossBilling;

use Paymos\Client;
use Paymos\Exception\ApiException;
use Paymos\Exception\DuplicateEventException;
use Paymos\Exception\EventInProgressException;
use Paymos\Exception\SignatureMismatchException;
use Paymos\Exception\TimestampSkewException;
use Paymos\Plugin\AmountGuard;
use Paymos\Plugin\EnvironmentGuard;
use Paymos\Plugin\InvoiceReverseVerifier;
use Paymos\Plugin\StatusMapper;
use Paymos\Webhook\MultiEnvironmentWebhookVerifier;
use Paymos\Webhook\WebhookEvent;

final class CallbackProcessor
{
    private const DOCTRINE_INVOICE_ENTITY = 'Box\\Mod\\Invoice\\Entity\\Invoice';
    private const DOCTRINE_CLIENT_ENTITY = 'Box\\Mod\\Client\\Entity\\Client';
    private const DOCTRINE_TRANSACTION_ENTITY = 'Box\\Mod\\Invoice\\Entity\\Transaction';

    private Config $config;
    private PdoEventStore $eventStore;
    private SnapshotStore $snapshotStore;

    /** @var callable(int): (?array<string, mixed>) */
    private $loadInvoice;

    /** @var callable(array<string, mixed>): void */
    private $applyPayment;

    /** @var callable(int, string): void */
    private $addNote;

    /** @var callable(string): Client|null */
    private $clientFactory;

    /** @var callable(WebhookEvent, string): void|null */
    private $refundCallback;

    /** @var callable(): int */
    private $clock;

    /** @var callable(string, string, array<string, mixed>): void|null */
    private $logger;

    /**
     * @param callable(int): (?array<string, mixed>) $loadInvoice
     * @param callable(array<string, mixed>): void $applyPayment
     * @param callable(int, string): void $addNote
     * @param callable(string): Client|null $clientFactory
     * @param callable(WebhookEvent, string): void|null $refundCallback
     * @param callable(): int|null $clock
     * @param callable(string, string, array<string, mixed>): void|null $logger
     */
    public function __construct(
        Config $config,
        PdoEventStore $eventStore,
        SnapshotStore $snapshotStore,
        callable $loadInvoice,
        callable $applyPayment,
        callable $addNote,
        ?callable $clientFactory = null,
        ?callable $refundCallback = null,
        ?callable $clock = null,
        ?callable $logger = null
    ) {
        $this->config = $config;
        $this->eventStore = $eventStore;
        $this->snapshotStore = $snapshotStore;
        $this->loadInvoice = $loadInvoice;
        $this->applyPayment = $applyPayment;
        $this->addNote = $addNote;
        $this->clientFactory = $clientFactory;
        $this->refundCallback = $refundCallback;
        $this->clock = $clock ?? static function (): int {
            return time();
        };
        $this->logger = $logger;
    }

    /**
     * Process an incoming Paymos webhook delivery and return an exact HTTP result envelope.
     *
     * @return array<string, mixed>
     */
    public function handle(string $rawBody, string $signatureHeader, ?int $now = null): array
    {
        $rememberedEventId = null;
        try {
            $secrets = $this->config->webhookSecrets();
            if (count($secrets) === 0) {
                return [
                    'http_status' => 500,
                    'status' => 'configuration_error',
                    'message' => 'Paymos webhook secret is not configured.',
                    'duplicate' => false,
                ];
            }

            $verified = (new MultiEnvironmentWebhookVerifier($secrets, $this->eventStore))
                ->process($signatureHeader, $rawBody, $now ?? $this->now());

            $environment = $verified->environment();
            $event = $verified->event();
            $rememberedEventId = $event->id();

            $eventType = strtolower($event->type());
            $data = $event->toArray()['data'] ?? [];

            if (strpos($eventType, 'withdrawal.') === 0) {
                if (is_array($data) && (($data['type'] ?? '') === 'refund' || !empty($data['invoice_id']))) {
                    if ($this->refundCallback !== null) {
                        ($this->refundCallback)($event, $environment);
                    }
                    $this->commitEvent($rememberedEventId);
                    return [
                        'http_status' => 200,
                        'status' => 'refund_processed',
                        'message' => 'OK',
                        'duplicate' => false,
                        'environment' => $environment,
                        'event_id' => $rememberedEventId,
                        'event_type' => $event->type(),
                    ];
                }

                $this->commitEvent($rememberedEventId);
                return [
                    'http_status' => 200,
                    'status' => 'ignored',
                    'message' => 'Non-refund withdrawal event ignored.',
                    'duplicate' => false,
                    'environment' => $environment,
                    'event_id' => $rememberedEventId,
                    'event_type' => $event->type(),
                ];
            }

            if (!$event->isInvoiceEvent()) {
                $this->commitEvent($rememberedEventId);
                return [
                    'http_status' => 200,
                    'status' => 'ignored',
                    'message' => 'Non-invoice event ignored.',
                    'duplicate' => false,
                    'environment' => $environment,
                    'event_id' => $rememberedEventId,
                    'event_type' => $event->type(),
                ];
            }

            $this->assertPayloadEnvironment($event, $environment);
            $outcome = $this->applyVerifiedEvent($event, $environment, true, false);
            $this->commitEvent($rememberedEventId);

            return [
                'http_status' => 200,
                'status' => (string) ($outcome['status'] ?? 'ok'),
                'message' => (string) ($outcome['message'] ?? 'OK'),
                'duplicate' => false,
                'environment' => $environment,
                'event_id' => $rememberedEventId,
                'event_type' => $event->type(),
                'applied' => (bool) ($outcome['applied'] ?? false),
                'transaction_id' => $outcome['transaction_id'] ?? null,
            ];
        } catch (DuplicateEventException $e) {
            return [
                'http_status' => 200,
                'status' => 'duplicate',
                'message' => 'Duplicate event ignored.',
                'duplicate' => true,
            ];
        } catch (EventInProgressException $e) {
            if ($rememberedEventId !== null) {
                // Thrown downstream (e.g., refund payment lock busy) after we claimed the event slot.
                $this->releaseEvent($rememberedEventId);
            }
            return [
                'http_status' => 409,
                'status' => 'in_progress',
                'message' => 'Event is currently being processed.',
                'duplicate' => false,
            ];
        } catch (SignatureMismatchException $e) {
            return [
                'http_status' => 401,
                'status' => 'bad_signature',
                'message' => 'Invalid webhook signature.',
                'duplicate' => false,
            ];
        } catch (TimestampSkewException $e) {
            return [
                'http_status' => 401,
                'status' => 'bad_timestamp',
                'message' => 'Webhook timestamp outside allowed tolerance.',
                'duplicate' => false,
            ];
        } catch (\PDOException $e) {
            $this->releaseEvent($rememberedEventId);
            $this->log('error', 'Storage error processing webhook: ' . $e->getMessage());
            return [
                'http_status' => 500,
                'status' => 'storage_error',
                'message' => 'Storage error while processing webhook.',
                'duplicate' => false,
            ];
        } catch (\InvalidArgumentException $e) {
            $this->releaseEvent($rememberedEventId);
            $this->log('error', 'Configuration error processing webhook: ' . $e->getMessage());
            return [
                'http_status' => 500,
                'status' => 'configuration_error',
                'message' => $this->config->redact($e->getMessage()),
                'duplicate' => false,
            ];
        } catch (ApiException $e) {
            $code = $e->statusCode();
            if ($code === 429 || $code >= 500 || $code === 408 || $code === 0) {
                $this->releaseEvent($rememberedEventId);
                $this->log('warning', 'Transient upstream Paymos API error during webhook: ' . $e->getMessage());
                return [
                    'http_status' => 503,
                    'status' => 'upstream_unavailable',
                    'message' => 'Upstream Paymos API temporarily unavailable.',
                    'duplicate' => false,
                ];
            }
            if ($code >= 400 && $code < 500) {
                if ($rememberedEventId !== null) {
                    try {
                        $this->commitEvent($rememberedEventId);
                    } catch (\Throwable $commitError) {
                        $this->releaseEvent($rememberedEventId);
                        $this->log('error', 'Storage error committing non-transient 4xx webhook event: ' . $commitError->getMessage());
                        return [
                            'http_status' => 500,
                            'status' => 'storage_error',
                            'message' => 'Storage error while processing webhook.',
                            'duplicate' => false,
                        ];
                    }
                }
                $this->log('warning', 'Non-transient Paymos API 4xx during webhook (manual review, no retry): ' . $e->getMessage(), [
                    'status_code' => $code,
                    'error_code' => $e->errorCode(),
                    'event_id' => $rememberedEventId,
                ]);
                return [
                    'http_status' => 200,
                    'status' => 'manual_review',
                    'message' => 'Non-transient upstream Paymos API error recorded for manual review.',
                    'duplicate' => false,
                    'event_id' => $rememberedEventId,
                ];
            }
            $this->releaseEvent($rememberedEventId);
            $this->log('error', 'Paymos API error during webhook: ' . $e->getMessage());
            return [
                'http_status' => 502,
                'status' => 'upstream_error',
                'message' => 'Upstream Paymos API error.',
                'duplicate' => false,
            ];
        } catch (\RuntimeException $e) {
            $this->releaseEvent($rememberedEventId);
            $msg = $e->getMessage();
            if (in_array($msg, [
                'refund_unbound_review',
                'refund_payment_busy',
                'refund_store_write_conflict',
                'refund_payment_lock_lost',
                'paymos_invoice_busy',
            ], true)) {
                $this->log('warning', 'Retryable webhook conflict/lock state: ' . $msg);
                return [
                    'http_status' => 409,
                    'status' => 'retry_required',
                    'message' => $msg,
                    'duplicate' => false,
                ];
            }
            if (strpos($msg, 'manual_review:') === 0) {
                $this->log('warning', $msg);
                return [
                    'http_status' => 400,
                    'status' => 'manual_review',
                    'message' => $this->config->redact($msg),
                    'duplicate' => false,
                ];
            }
            if (self::isTransientRuntimeMessage($msg)) {
                $this->log('warning', 'Transient runtime error during webhook: ' . $msg);
                return [
                    'http_status' => 503,
                    'status' => 'temporary_error',
                    'message' => 'Temporary error while processing webhook.',
                    'duplicate' => false,
                ];
            }
            $this->log('error', 'Webhook processing failed: ' . $msg);
            return [
                'http_status' => 400,
                'status' => 'processing_failed',
                'message' => $this->config->redact($msg),
                'duplicate' => false,
            ];
        } catch (\Throwable $e) {
            $this->releaseEvent($rememberedEventId);
            $this->log('error', 'Unexpected webhook error: ' . $e->getMessage());
            return [
                'http_status' => 500,
                'status' => 'internal_error',
                'message' => 'Internal error while processing webhook.',
                'duplicate' => false,
            ];
        }
    }

    /**
     * Apply an already-fetched invoice returned by GET /v1/invoices/{id} during cron reconciliation.
     *
     * @param array<string, mixed> $invoice
     * @param array<string, mixed> $snapshot
     */
    public function applyTrustedInvoice(array $invoice, array $snapshot, ?int $now = null): bool
    {
        $invoiceId = isset($invoice['invoice_id']) && is_scalar($invoice['invoice_id'])
            ? (string) $invoice['invoice_id']
            : (string) ($snapshot['paymos_invoice_id'] ?? '');
        $status = isset($invoice['status']) && is_scalar($invoice['status'])
            ? strtolower(trim((string) $invoice['status']))
            : '';

        if (!empty($invoice['paid_late_at'])) {
            $event = new WebhookEvent([
                'event_id' => 'reconcile_paid_late_' . $invoiceId,
                'event_type' => 'invoice.paid_late',
                'occurred_at' => $now ?? $this->now(),
                'data' => $invoice,
            ]);
            $this->applyVerifiedEvent($event, (string) $snapshot['environment'], false, true);
            return false;
        }

        $event = new WebhookEvent([
            'event_id' => 'reconcile_' . $invoiceId . '_' . $status,
            'event_type' => self::eventTypeForStatus($status),
            'occurred_at' => $now ?? $this->now(),
            'data' => $invoice,
        ]);

        $outcome = $this->applyVerifiedEvent($event, (string) $snapshot['environment'], false, true);
        return (bool) ($outcome['applied'] ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function applyVerifiedEvent(WebhookEvent $event, string $environment, bool $reverseVerify, bool $fromCron = false): array
    {
        $snapshot = null;
        if ($event->externalOrderId() !== '') {
            $snapshot = $this->snapshotStore->findByExternalOrderId($event->externalOrderId());
        }
        if ($snapshot === null && $event->invoiceId() !== '') {
            $snapshot = $this->snapshotStore->findByPaymosInvoiceId($event->invoiceId());
        }
        if ($snapshot === null) {
            if (!EnvironmentGuard::isSettlementAllowed($environment, $this->config->environment())) {
                $note = EnvironmentGuard::mismatchNote($event->invoiceId(), $environment, $this->config->environment());
                $this->log('warning', 'Ignored webhook for unmatched snapshot from inactive environment.', [
                    'invoice_id' => $event->invoiceId(),
                    'attempt_environment' => $environment,
                    'active_environment' => $this->config->environment(),
                    'event_type' => $event->type(),
                ]);
                return ['status' => 'environment_mismatch', 'applied' => false, 'message' => $note];
            }
            $this->log('info', 'Ignored foreign Paymos invoice webhook without a local FOSSBilling snapshot.', [
                'invoice_id' => $event->invoiceId(),
                'project_id' => $event->projectId(),
                'external_order_id' => $event->externalOrderId(),
                'environment' => $environment,
                'event_type' => $event->type(),
            ]);
            return [
                'status' => 'ignored_foreign_invoice',
                'applied' => false,
                'message' => 'Foreign invoice ignored.',
            ];
        }
        if (CheckoutService::isPendingIntent($snapshot)) {
            if (!EnvironmentGuard::isSettlementAllowed($environment, $this->config->environment())) {
                $note = EnvironmentGuard::mismatchNote($event->invoiceId(), $environment, $this->config->environment());
                $this->log('warning', 'Ignored webhook for unmatched snapshot from inactive environment.', [
                    'invoice_id' => $event->invoiceId(),
                    'attempt_environment' => $environment,
                    'active_environment' => $this->config->environment(),
                    'event_type' => $event->type(),
                ]);
                return ['status' => 'environment_mismatch', 'applied' => false, 'message' => $note];
            }
            throw new \RuntimeException('Paymos FOSSBilling invoice snapshot was not found.');
        }

        $this->assertSnapshotMatchesEvent($snapshot, $event, $environment);

        $billingInvoiceId = is_numeric($snapshot['platform_ref'] ?? null)
            ? (int) $snapshot['platform_ref']
            : (CheckoutService::parseInvoiceIdFromExternalOrderId((string) $snapshot['external_order_id']) ?? 0);
        if ($billingInvoiceId <= 0) {
            throw new \RuntimeException('Paymos snapshot is missing a valid FOSSBilling invoice ID.');
        }

        $action = StatusMapper::invoiceAction($event->type(), $event->status());

        $activeEnvironment = $this->config->environment();
        $snapshotEnvironment = (string) ($snapshot['environment'] ?? '');
        if (!EnvironmentGuard::isSettlementAllowed($environment, $activeEnvironment)
            || !EnvironmentGuard::isSettlementAllowed($snapshotEnvironment, $activeEnvironment)
        ) {
            return $this->handleEnvironmentMismatch($event, $snapshot, $billingInvoiceId, $environment, $activeEnvironment, $action, $fromCron);
        }

        // invoice.paid_late is note-only and arrives AFTER a terminal unpaid status by definition.
        if ($action === StatusMapper::ACTION_NOTE_PAID_LATE) {
            if ($reverseVerify) {
                $verifyFailure = $this->assertReverseVerified($event, $snapshot, $environment, $billingInvoiceId);
                if ($verifyFailure !== null) {
                    return [
                        'status' => 'manual_review',
                        'applied' => false,
                        'message' => 'Paymos reverse verification failed: ' . $verifyFailure,
                    ];
                }
            }

            $newlyNoted = $this->snapshotStore->recordPaidLateNote(
                (string) $snapshot['external_order_id'],
                $event->id() !== '' ? $event->id() : '1',
                $event->paidLateAt()
            );
            if ($newlyNoted) {
                ($this->addNote)(
                    $billingInvoiceId,
                    'Paymos: the customer finished paying after the invoice closed. Review stock and fulfil manually or refund the payment. Invoice: ' . $event->invoiceId()
                );
            }

            return ['status' => 'paid_late_noted', 'applied' => false];
        }

        if (self::recordedFinalStatus($snapshot) !== '') {
            return $this->ignoredAfterFinal($snapshot, $event, $billingInvoiceId);
        }

        if ($reverseVerify && $this->requiresReverseVerify($action)) {
            $verifyFailure = $this->assertReverseVerified($event, $snapshot, $environment, $billingInvoiceId);
            if ($verifyFailure !== null) {
                return [
                    'status' => 'manual_review',
                    'applied' => false,
                    'message' => 'Paymos reverse verification failed: ' . $verifyFailure,
                ];
            }
        }

        // The webhook, ipn.php and the cron reconciler can reach one invoice at the same time;
        // each must see what the previous one recorded before it reads the invoice as unpaid.
        $externalOrderId = (string) $snapshot['external_order_id'];
        return $this->snapshotStore->withInvoiceLock($billingInvoiceId, function () use ($event, $environment, $fromCron, $externalOrderId, $billingInvoiceId, $action): array {
            $snapshot = $this->snapshotStore->findByExternalOrderId($externalOrderId);
            if ($snapshot === null) {
                throw new \RuntimeException('Paymos FOSSBilling invoice snapshot was not found.');
            }
            if (self::recordedFinalStatus($snapshot) !== '') {
                return $this->ignoredAfterFinal($snapshot, $event, $billingInvoiceId);
            }

            return $this->settleLocked($event, $environment, $fromCron, $snapshot, $billingInvoiceId, $action);
        });
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function settleLocked(WebhookEvent $event, string $environment, bool $fromCron, array $snapshot, int $billingInvoiceId, string $action): array
    {
        $activeEnvironment = $this->config->environment();
        $snapshotEnvironment = (string) ($snapshot['environment'] ?? '');
        if (!EnvironmentGuard::isSettlementAllowed($environment, $activeEnvironment)
            || !EnvironmentGuard::isSettlementAllowed($snapshotEnvironment, $activeEnvironment)
        ) {
            return $this->handleEnvironmentMismatch($event, $snapshot, $billingInvoiceId, $environment, $activeEnvironment, $action, $fromCron);
        }

        $billingInvoice = ($this->loadInvoice)($billingInvoiceId);
        if (!is_array($billingInvoice)) {
            if ($fromCron) {
                $this->snapshotStore->updateStatus((string) $snapshot['paymos_invoice_id'], SnapshotStore::STATUS_INVOICE_MISSING);
                $this->log('warning', 'Reconcile: FOSSBilling invoice not found.', ['invoice_id' => $billingInvoiceId]);
                return ['status' => 'invoice_missing', 'applied' => false];
            }
            throw new \RuntimeException('FOSSBilling invoice #' . $billingInvoiceId . ' was not found.');
        }

        // Roll-back & double-payment guard: once FOSSBilling marks an invoice Paid,
        // never credit it again or roll it back.
        $isPaid = !empty($billingInvoice['paid']);
        if ($isPaid && $this->isCompleteOrDowngrade($action)) {
            return $this->applyToPaidInvoice($event, $snapshot, $billingInvoiceId, $action);
        }

        if ($action !== StatusMapper::ACTION_PAYMENT_COMPLETE) {
            $nextStatus = $this->recordObservedStatus($event, $snapshot, $action);
            ($this->addNote)($billingInvoiceId, 'Paymos invoice status updated: ' . $nextStatus . ' (' . $event->invoiceId() . ').');
            return ['status' => $nextStatus, 'applied' => false];
        }

        // Triangulated exact decimal AmountGuard across snapshot, current FOSSBilling invoice, and webhook event.
        $currentAmount = isset($billingInvoice['amount']) && is_scalar($billingInvoice['amount'])
            ? (string) $billingInvoice['amount']
            : '';
        $currentCurrency = isset($billingInvoice['currency']) && is_scalar($billingInvoice['currency'])
            ? (string) $billingInvoice['currency']
            : '';

        if (!AmountGuard::isSafeToComplete(
            (string) $snapshot['amount'],
            (string) $snapshot['currency'],
            $currentAmount,
            $currentCurrency,
            $event->orderAmount(),
            $event->orderCurrency()
        )) {
            $summary = AmountGuard::mismatchSummary(
                (string) $snapshot['amount'],
                (string) $snapshot['currency'],
                $currentAmount,
                $currentCurrency,
                $event->orderAmount(),
                $event->orderCurrency()
            );
            $this->addNoteOnce((string) $snapshot['external_order_id'], $billingInvoiceId, 'Manual review: ' . $summary);
            throw new \RuntimeException('manual_review: ' . $summary);
        }

        $externalOrderId = (string) $snapshot['external_order_id'];
        $credit = $this->snapshotStore->fundsCreditState($externalOrderId);

        $txId = self::extractConfirmedTransactionId($event);
        $finalStatus = $event->status() !== '' ? strtolower($event->status()) : 'paid';
        $paymentData = [
            'invoice_id' => $billingInvoiceId,
            'client_id' => $billingInvoice['client_id'] ?? ($snapshot['client_id'] !== null && is_numeric($snapshot['client_id']) ? (int) $snapshot['client_id'] : null),
            'amount' => (string) $snapshot['amount'],
            'currency' => strtoupper((string) $snapshot['currency']),
            'status' => $finalStatus,
            'transaction_id' => $txId,
            'paymos_invoice_id' => $event->invoiceId() !== '' ? $event->invoiceId() : (string) $snapshot['paymos_invoice_id'],
            'external_order_id' => (string) $snapshot['external_order_id'],
            'environment' => $environment,
            'billing_raw' => $billingInvoice['raw'] ?? null,
            // How far an earlier attempt got with the client balance; the settlement callback
            // never repeats addFunds for a credit that reached (or may have reached) the balance.
            'funds_credit_state' => $credit['state'],
            'funds_credited' => $credit['state'] === SnapshotStore::FUNDS_CREDITED,
            'funds_credit_tx_record' => $credit['tx_record'],
            'funds_credit_rel_id' => $credit['rel_id'],
            'funds_credit_rel_type' => $credit['rel_type'],
            'before_funds_credit' => function (string $transactionRecordId = '', string $relId = '', string $relType = '') use ($externalOrderId): void {
                $this->snapshotStore->recordFundsCredit($externalOrderId, SnapshotStore::FUNDS_CREDIT_PENDING, $transactionRecordId, $relId, $relType);
            },
            'after_funds_credit' => function (string $transactionRecordId = '', string $relId = '', string $relType = '') use ($externalOrderId): void {
                $this->snapshotStore->recordFundsCredit($externalOrderId, SnapshotStore::FUNDS_CREDITED, $transactionRecordId, $relId, $relType);
            },
            'reset_funds_credit' => function () use ($externalOrderId): void {
                $this->snapshotStore->recordFundsCredit($externalOrderId, '');
            },
        ];

        try {
            ($this->applyPayment)($paymentData);
        } catch (\RuntimeException $e) {
            if (strpos($e->getMessage(), 'manual_review:') === 0) {
                $this->addNoteOnce($externalOrderId, $billingInvoiceId, 'Manual review: ' . trim(substr($e->getMessage(), strlen('manual_review:'))));
            }
            throw $e;
        }
        $this->snapshotStore->markFinalStatus($externalOrderId, $finalStatus, $txId);

        return [
            'status' => $finalStatus,
            'applied' => true,
            'transaction_id' => $txId,
        ];
    }

    /**
     * FOSSBilling already shows the invoice as paid. A complete event is recorded with its
     * transaction (the Paymos money is real and stays refundable); other events only record
     * what Paymos reported, so a later real payment is not dropped as stale.
     *
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function applyToPaidInvoice(WebhookEvent $event, array $snapshot, int $billingInvoiceId, string $action): array
    {
        $externalOrderId = (string) $snapshot['external_order_id'];
        if ($action !== StatusMapper::ACTION_PAYMENT_COMPLETE) {
            $this->recordObservedStatus($event, $snapshot, $action);
            $this->addNoteOnce($externalOrderId, $billingInvoiceId, 'Paymos: ignored ' . ($event->type() ?: $event->status()) . ' because invoice is already paid.');
            return ['status' => 'ignored_already_paid', 'applied' => false];
        }

        $txId = self::extractConfirmedTransactionId($event);
        $finalStatus = $event->status() !== '' ? strtolower($event->status()) : 'paid';
        $creditedHere = $this->snapshotStore->fundsCreditState($externalOrderId)['state'] === SnapshotStore::FUNDS_CREDITED;
        $this->snapshotStore->markFinalStatus($externalOrderId, $finalStatus, $txId);
        if ($creditedHere) {
            // This plugin credited the payment; only the final status was missing.
            return ['status' => $finalStatus, 'applied' => false, 'transaction_id' => $txId];
        }

        $this->addNoteOnce(
            $externalOrderId,
            $billingInvoiceId,
            'Manual review: Paymos payment ' . $event->invoiceId() . ' (' . $txId . ') arrived for an invoice that was already paid another way. Refund it in Paymos Refunds or add it to the client balance.'
        );

        return ['status' => 'paid_elsewhere', 'applied' => false, 'transaction_id' => $txId];
    }

    /**
     * Hold or ignore events whose verified environment does not match the active gateway mode.
     *
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function handleEnvironmentMismatch(
        WebhookEvent $event,
        array $snapshot,
        int $billingInvoiceId,
        string $attemptEnvironment,
        string $activeEnvironment,
        string $action,
        bool $fromCron
    ): array {
        $invoiceId = $event->invoiceId() !== ''
            ? $event->invoiceId()
            : (string) ($snapshot['paymos_invoice_id'] ?? '');
        $note = EnvironmentGuard::mismatchNote($invoiceId, $attemptEnvironment, $activeEnvironment);

        if ($action === StatusMapper::ACTION_PAYMENT_COMPLETE) {
            $this->addNoteOnce((string) $snapshot['external_order_id'], $billingInvoiceId, $note);
            $this->log('warning', 'Blocked automatic settlement due to environment mismatch.', [
                'invoice_id' => $billingInvoiceId,
                'paymos_invoice_id' => $invoiceId,
                'attempt_environment' => $attemptEnvironment,
                'active_environment' => $activeEnvironment,
                'from_cron' => $fromCron,
            ]);
            return [
                'status' => 'environment_mismatch',
                'applied' => false,
                'message' => $note,
            ];
        }

        $this->log('warning', 'Ignored non-settlement event from inactive environment.', [
            'invoice_id' => $billingInvoiceId,
            'paymos_invoice_id' => $invoiceId,
            'attempt_environment' => $attemptEnvironment,
            'active_environment' => $activeEnvironment,
            'event_type' => $event->type(),
            'from_cron' => $fromCron,
        ]);

        return [
            'status' => 'environment_mismatch',
            'applied' => false,
            'message' => $note,
        ];
    }

    /**
     * Writes an admin note once per snapshot and text: a webhook retried 11 times and a cron pass
     * every 10 minutes must not pile up the same manual review note.
     */
    private function addNoteOnce(string $externalOrderId, int $billingInvoiceId, string $note): void
    {
        if ($this->snapshotStore->markNoteOnce($externalOrderId, substr(hash('sha256', $note), 0, 16))) {
            ($this->addNote)($billingInvoiceId, $note);
        }
    }

    /**
     * Records the status Paymos reported, final or not.
     *
     * @param array<string, mixed> $snapshot
     */
    private function recordObservedStatus(WebhookEvent $event, array $snapshot, string $action): string
    {
        $nextStatus = $event->status() !== '' ? strtolower($event->status()) : $action;
        if (StatusMapper::isFinalStatus($nextStatus)) {
            $this->snapshotStore->markFinalStatus((string) $snapshot['external_order_id'], $nextStatus);
        } else {
            $this->snapshotStore->updateStatus((string) $snapshot['paymos_invoice_id'], $nextStatus);
        }

        return $nextStatus;
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private static function recordedFinalStatus(array $snapshot): string
    {
        if (isset($snapshot['final_status']) && is_string($snapshot['final_status']) && $snapshot['final_status'] !== '') {
            return $snapshot['final_status'];
        }

        return isset($snapshot['status']) && StatusMapper::isFinalStatus((string) $snapshot['status']) ? (string) $snapshot['status'] : '';
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function ignoredAfterFinal(array $snapshot, WebhookEvent $event, int $billingInvoiceId): array
    {
        $this->log('info', 'Ignored stale status after final snapshot status.', [
            'invoice_id' => $billingInvoiceId,
            'recorded_final' => self::recordedFinalStatus($snapshot),
            'event_type' => $event->type(),
        ]);

        return ['status' => 'ignored_final', 'applied' => false];
    }

    /**
     * Extract confirmed tx_hash from data.payment.transfers[] (last confirmed),
     * falling back to data.invoice_id.
     */
    public static function extractConfirmedTransactionId(WebhookEvent $event): string
    {
        $payload = $event->toArray();
        $transfers = $payload['data']['payment']['transfers'] ?? null;
        $confirmedHash = '';
        if (is_array($transfers)) {
            foreach ($transfers as $transfer) {
                if (!is_array($transfer)) {
                    continue;
                }
                $status = isset($transfer['status']) && is_scalar($transfer['status'])
                    ? strtolower(trim((string) $transfer['status']))
                    : '';
                $hash = isset($transfer['tx_hash']) && is_scalar($transfer['tx_hash'])
                    ? trim((string) $transfer['tx_hash'])
                    : '';
                if ($status === 'confirmed' && $hash !== '') {
                    $confirmedHash = $hash;
                }
            }
        }

        if ($confirmedHash !== '') {
            return $confirmedHash;
        }

        $fallback = $event->invoiceId();
        return $fallback !== '' ? $fallback : 'paymos_' . $event->id();
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function extractRawBody(array $data): string
    {
        if (isset($data['http_raw_post_data']) && is_string($data['http_raw_post_data'])) {
            return $data['http_raw_post_data'];
        }
        if (isset($data['raw_body']) && is_string($data['raw_body'])) {
            return $data['raw_body'];
        }

        return '';
    }

    /**
     * Case-insensitive extraction of X-Webhook-Signature from $_SERVER or header arrays.
     *
     * @param array<string, mixed> $headers
     */
    public static function extractSignatureHeader(array $headers): string
    {
        foreach ($headers as $key => $value) {
            if (!is_string($key) || !is_scalar($value)) {
                continue;
            }
            $normalized = strtolower(str_replace('_', '-', trim($key)));
            if ($normalized === 'x-webhook-signature' || $normalized === 'http-x-webhook-signature') {
                return trim((string) $value);
            }
        }

        return '';
    }

    /**
     * Build reusable FOSSBilling 2.0 (Doctrine) + 0.7 (RedBean) callbacks for loading
     * invoices, booking payments (addFunds + payInvoiceWithCredits), and recording notes.
     *
     * @param mixed $di
     * @param mixed $apiAdmin
     * @param mixed $transactionRecordId
     * @param callable(): int|null $clock
     * @param callable(string, string, array<string, mixed>): void|null $logger
     * @return array{loadInvoice: callable, applyPayment: callable, addNote: callable}
     */
    public static function createFossBillingCallbacks(
        $di,
        $apiAdmin = null,
        $transactionRecordId = null,
        ?callable $clock = null,
        ?callable $logger = null
    ): array {
        $nowFn = $clock ?? static function (): int {
            return time();
        };

        $loadInvoice = static function (int $invoiceId) use ($di, $apiAdmin): ?array {
            $em = self::readDiKey($di, 'em');
            $doctrineInvoice = (is_object($em) && method_exists($em, 'find'))
                ? self::findDoctrineEntity($em, self::DOCTRINE_INVOICE_ENTITY, $invoiceId)
                : null;

            if (is_object($apiAdmin) && (method_exists($apiAdmin, 'invoice_get') || method_exists($apiAdmin, '__call'))) {
                try {
                    $raw = $apiAdmin->invoice_get(['id' => $invoiceId]);
                    if (is_array($raw)) {
                        $status = isset($raw['status']) && is_scalar($raw['status']) ? strtolower(trim((string) $raw['status'])) : '';
                        $total = isset($raw['total']) && is_scalar($raw['total']) ? (string) $raw['total'] : '';
                        $amount = ($status !== 'paid' && isset($raw['balance_due']) && is_scalar($raw['balance_due']) && trim((string) $raw['balance_due']) !== '')
                            ? (string) $raw['balance_due']
                            : $total;
                        $currency = isset($raw['currency']) && is_scalar($raw['currency']) ? (string) $raw['currency'] : '';
                        $clientId = null;
                        if (isset($raw['client']) && is_array($raw['client']) && isset($raw['client']['id']) && is_numeric($raw['client']['id'])) {
                            $clientId = (int) $raw['client']['id'];
                        } elseif (isset($raw['client_id']) && is_numeric($raw['client_id'])) {
                            $clientId = (int) $raw['client_id'];
                        }

                        return [
                            'id' => $invoiceId,
                            'amount' => $amount,
                            'total' => $total !== '' ? $total : $amount,
                            'currency' => $currency,
                            'paid' => $status === 'paid',
                            'status' => $status,
                            'client_id' => $clientId,
                            'raw' => is_object($doctrineInvoice) ? $doctrineInvoice : $raw,
                        ];
                    }
                } catch (\Throwable $e) {
                    // Fall through to Doctrine/RedBean lookup.
                }
            }

            if (is_object($doctrineInvoice)) {
                $status = self::invoiceModelStatus($doctrineInvoice) ?? '';
                $amount = self::extractEntityInvoiceAmount($di, $doctrineInvoice, $status);
                $currency = method_exists($doctrineInvoice, 'getCurrency')
                    ? (string) $doctrineInvoice->getCurrency()
                    : (isset($doctrineInvoice->currency) ? (string) $doctrineInvoice->currency : '');
                $clientId = self::extractEntityClientId($doctrineInvoice);

                return [
                    'id' => $invoiceId,
                    'amount' => $amount,
                    'currency' => $currency,
                    'paid' => $status === 'paid',
                    'status' => $status,
                    'client_id' => $clientId,
                    'raw' => $doctrineInvoice,
                ];
            }

            $db = self::readDiKey($di, 'db');
            if (is_object($db) && method_exists($db, 'getExistingModelById')) {
                try {
                    $model = $db->getExistingModelById('Invoice', $invoiceId);
                } catch (\Throwable $e) {
                    return null;
                }
                if (is_object($model)) {
                    $status = self::invoiceModelStatus($model) ?? '';
                    $amount = self::extractEntityInvoiceAmount($di, $model, $status);
                    $currency = isset($model->currency) ? (string) $model->currency : '';
                    $clientId = isset($model->client_id) && is_numeric($model->client_id) ? (int) $model->client_id : null;

                    return [
                        'id' => $invoiceId,
                        'amount' => $amount,
                        'currency' => $currency,
                        'paid' => $status === 'paid',
                        'status' => $status,
                        'client_id' => $clientId,
                        'raw' => $model,
                    ];
                }
            }

            return null;
        };

        $applyPayment = static function (array $payment) use ($di, $apiAdmin, $transactionRecordId, $nowFn): void {
            $txHash = (string) $payment['transaction_id'];
            $description = 'Paymos transaction ' . $txHash . ' (invoice ' . $payment['paymos_invoice_id'] . ')';
            $now = (int) $nowFn();
            $txUpdateFields = [
                'txn_id' => $txHash,
                'txn_status' => (string) $payment['status'],
                'status' => 'processed',
                'amount' => (string) $payment['amount'],
                'currency' => (string) $payment['currency'],
                'invoice_id' => (int) $payment['invoice_id'],
            ];

            // Hooks from CallbackProcessor record that the balance is (being) credited, so a retry
            // after a failed invoice payment never calls addFunds a second time.
            $creditState = isset($payment['funds_credit_state']) && is_string($payment['funds_credit_state'])
                ? $payment['funds_credit_state']
                : (!empty($payment['funds_credited']) ? SnapshotStore::FUNDS_CREDITED : '');
            $alreadyCredited = $creditState === SnapshotStore::FUNDS_CREDITED;
            $storedTxRecord = isset($payment['funds_credit_tx_record']) && is_scalar($payment['funds_credit_tx_record']) ? (string) $payment['funds_credit_tx_record'] : '';
            $storedRelId = isset($payment['funds_credit_rel_id']) && is_scalar($payment['funds_credit_rel_id']) ? (string) $payment['funds_credit_rel_id'] : '';
            $storedRelType = isset($payment['funds_credit_rel_type']) && is_string($payment['funds_credit_rel_type']) && trim($payment['funds_credit_rel_type']) !== ''
                ? trim($payment['funds_credit_rel_type'])
                : ($storedTxRecord !== '' ? 'transaction' : (str_starts_with($storedRelId, 'pm_') ? 'Paymos' : 'transaction'));
            $beforeCredit = isset($payment['before_funds_credit']) && is_callable($payment['before_funds_credit']) ? $payment['before_funds_credit'] : null;
            $afterCredit = isset($payment['after_funds_credit']) && is_callable($payment['after_funds_credit']) ? $payment['after_funds_credit'] : null;
            $resetCredit = isset($payment['reset_funds_credit']) && is_callable($payment['reset_funds_credit']) ? $payment['reset_funds_credit'] : null;

            $modService = self::readDiKey($di, 'mod_service');
            if (is_callable($modService)) {
                $clientService = $modService('client');
                $invoiceService = $modService('invoice');
                $em = self::readDiKey($di, 'em');
                $db = self::readDiKey($di, 'db');

                $invoiceModel = self::resolveInvoiceModel($payment, $em, $db);
                $clientModel = self::resolveClientModel($payment, $invoiceModel, $em, $db);

                if (!is_object($clientModel) || !is_object($invoiceModel)) {
                    throw new \RuntimeException('Unable to resolve FOSSBilling Client or Invoice entity for payment settlement.');
                }

                if ($creditState === SnapshotStore::FUNDS_CREDIT_PENDING) {
                    // An earlier attempt stopped inside addFunds. The client_balance row it would
                    // have written decides: there -> finish without crediting, absent -> credit now.
                    $onBalance = self::balanceHasCredit($di, $clientModel, $storedRelId, $storedRelType);
                    if ($onBalance === null) {
                        throw new \RuntimeException(
                            'manual_review: Paymos payment ' . (string) $payment['paymos_invoice_id']
                            . ' may already be on the client balance. Check the balance, then pay this invoice from it.'
                        );
                    }
                    if ($onBalance) {
                        if ($afterCredit !== null) {
                            $afterCredit($storedTxRecord, $storedRelId, $storedRelType);
                        }
                        $alreadyCredited = true;
                    }
                }

                if ($alreadyCredited) {
                    $effectiveTxId = $storedTxRecord;
                } else {
                    $effectiveTxId = ($transactionRecordId !== null && $transactionRecordId !== '')
                        ? (string) $transactionRecordId
                        : ($storedTxRecord !== '' ? $storedTxRecord : self::createTransactionRecord($di, $invoiceModel, $payment, $txUpdateFields, $now));

                    $ref = self::formatClientBalanceRef($effectiveTxId, $payment, $txHash);
                    $relType = $ref['type'];
                    $relId = $ref['rel_id'];
                    $txData = [
                        'type' => $relType,
                        'rel_id' => $relId,
                        'txn_id' => $txHash,
                    ];

                    if ($beforeCredit !== null) {
                        $beforeCredit($effectiveTxId, $relId, $relType);
                    }
                    try {
                        $clientService->addFunds($clientModel, (string) $payment['amount'], $description, $txData);
                    } catch (\Throwable $e) {
                        // FOSSBilling validates before it writes (e.g. no client currency): if nothing
                        // reached the balance the mark is cleared and the next delivery credits normally.
                        $onBalance = self::balanceHasCredit($di, $clientModel, $relId, $relType);
                        if ($onBalance === false && $resetCredit !== null) {
                            $resetCredit();
                        } elseif ($onBalance === true && $afterCredit !== null) {
                            $afterCredit($effectiveTxId, $relId, $relType);
                        }
                        throw $e;
                    }
                    if ($afterCredit !== null) {
                        $afterCredit($effectiveTxId, $relId, $relType);
                    }
                }

                self::payInvoiceFromBalance($invoiceService, $invoiceModel);
                $paidStatus = self::invoiceModelStatus($invoiceModel);
                if ($paidStatus !== null && $paidStatus !== 'paid') {
                    throw new \RuntimeException(
                        'manual_review: FOSSBilling did not mark invoice #' . (int) $payment['invoice_id']
                        . ' paid after the Paymos payment was added to the client balance.'
                    );
                }

                self::updateTransactionRecord($di, $apiAdmin, $effectiveTxId !== '' ? $effectiveTxId : $transactionRecordId, $txUpdateFields, $now, $invoiceModel);
                return;
            }

            if (is_object($apiAdmin)) {
                $txRecordStr = ($transactionRecordId !== null && $transactionRecordId !== '') ? (string) $transactionRecordId : '';
                $ref = self::formatClientBalanceRef($txRecordStr, $payment, $txHash);
                $relType = $ref['type'];
                $relId = $ref['rel_id'];
                $txData = [
                    'type' => $relType,
                    'rel_id' => $relId,
                    'txn_id' => $txHash,
                ];
                if ($creditState === SnapshotStore::FUNDS_CREDIT_PENDING) {
                    // The admin API offers no balance lookup: never risk a second credit.
                    throw new \RuntimeException(
                        'manual_review: Paymos payment ' . (string) $payment['paymos_invoice_id']
                        . ' may already be on the client balance. Check the balance, then pay this invoice from it.'
                    );
                }
                $credited = $alreadyCredited;
                $canAddFunds = method_exists($apiAdmin, 'client_balance_add_funds') || method_exists($apiAdmin, '__call');
                if (!$alreadyCredited && ($canAddFunds || method_exists($apiAdmin, 'addFunds'))) {
                    if ($beforeCredit !== null) {
                        $beforeCredit($txRecordStr, $relId, $relType);
                    }
                    if ($canAddFunds) {
                        $apiAdmin->client_balance_add_funds([
                            'id' => $payment['client_id'],
                            'amount' => (string) $payment['amount'],
                            'description' => $description,
                            'type' => $relType,
                            'rel_id' => $relId,
                        ]);
                    } else {
                        $apiAdmin->addFunds($payment['client_id'], (string) $payment['amount'], $description, $txData);
                    }
                    if ($afterCredit !== null) {
                        $afterCredit($txRecordStr, $relId, $relType);
                    }
                    $credited = true;
                }

                if (method_exists($apiAdmin, 'invoice_pay_with_credits') || method_exists($apiAdmin, '__call')) {
                    $apiAdmin->invoice_pay_with_credits(['id' => (int) $payment['invoice_id']]);
                } elseif (method_exists($apiAdmin, 'payInvoiceWithCredits')) {
                    $apiAdmin->payInvoiceWithCredits((int) $payment['invoice_id']);
                }

                if ($credited) {
                    self::updateTransactionRecord($di, $apiAdmin, $transactionRecordId, $txUpdateFields, $now);
                    return;
                }
            }

            throw new \RuntimeException('Unable to credit client funds in FOSSBilling.');
        };

        $addNote = static function (int $invoiceId, string $note) use ($di, $apiAdmin, $transactionRecordId, $logger): void {
            $safeNote = Config::redactStatic($note);
            $diLogger = self::readDiKey($di, 'logger');
            if (is_object($diLogger) && method_exists($diLogger, 'info')) {
                $diLogger->info('[Paymos][invoice #' . $invoiceId . '] ' . $safeNote);
            }
            if ($logger !== null) {
                $logger('note', $safeNote, ['invoice_id' => $invoiceId]);
            }
            self::appendInvoiceNote($di, $invoiceId, $safeNote);
            if ($transactionRecordId !== null && $transactionRecordId !== '' && is_object($apiAdmin)
                && (method_exists($apiAdmin, 'invoice_transaction_update') || method_exists($apiAdmin, '__call'))
            ) {
                $apiAdmin->invoice_transaction_update([
                    'id' => (int) $transactionRecordId,
                    'note' => $safeNote,
                ]);
            }
        };

        return [
            'loadInvoice' => $loadInvoice,
            'applyPayment' => $applyPayment,
            'addNote' => $addNote,
        ];
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return string|null Failure reason on permanent reverse-verification mismatch, or null when verified.
     */
    private function assertReverseVerified(WebhookEvent $event, array $snapshot, string $environment, int $billingInvoiceId): ?string
    {
        try {
            $result = (new InvoiceReverseVerifier($this->client($environment)))->verify($event, [
                'invoice_id' => (string) $snapshot['paymos_invoice_id'],
                'project_id' => (string) $snapshot['project_id'],
                'external_order_id' => (string) $snapshot['external_order_id'],
                'amount' => (string) $snapshot['amount'],
                'currency' => (string) $snapshot['currency'],
                'environment' => $environment,
            ]);
        } catch (ApiException $e) {
            $code = $e->statusCode();
            if ($code >= 400 && $code < 500 && $code !== 408 && $code !== 429) {
                $this->addNoteOnce(
                    (string) $snapshot['external_order_id'],
                    $billingInvoiceId,
                    'Manual review: Paymos reverse verification returned permanent API error HTTP ' . $code
                    . ' (' . ($e->errorCode() !== '' ? $e->errorCode() : 'api_error') . ').'
                );
            }
            throw $e;
        }

        if (!$result->isVerified()) {
            $reason = $result->reason() !== '' ? $result->reason() : 'reverse_verification_failed';
            $this->addNoteOnce((string) $snapshot['external_order_id'], $billingInvoiceId, 'Manual review: Paymos reverse verification failed (' . $reason . ').');
            return $reason;
        }

        return null;
    }

    private function requiresReverseVerify(string $action): bool
    {
        return in_array($action, [
            StatusMapper::ACTION_PAYMENT_COMPLETE,
            StatusMapper::ACTION_FAIL_ORDER,
            StatusMapper::ACTION_CANCEL_ORDER,
        ], true);
    }

    private function isCompleteOrDowngrade(string $action): bool
    {
        return in_array($action, [
            StatusMapper::ACTION_PAYMENT_COMPLETE,
            StatusMapper::ACTION_CONFIRMING,
            StatusMapper::ACTION_AWAITING_PAYMENT,
            StatusMapper::ACTION_FAIL_ORDER,
            StatusMapper::ACTION_CANCEL_ORDER,
        ], true);
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function assertSnapshotMatchesEvent(array $snapshot, WebhookEvent $event, string $environment): void
    {
        if ((string) $snapshot['environment'] !== $environment) {
            throw new \RuntimeException('Paymos event environment does not match FOSSBilling snapshot.');
        }
        if ((string) $snapshot['project_id'] !== '' && $event->projectId() !== '' && (string) $snapshot['project_id'] !== $event->projectId()) {
            throw new \RuntimeException('Paymos event project does not match FOSSBilling snapshot.');
        }
        if ((string) $snapshot['external_order_id'] !== '' && $event->externalOrderId() !== '' && (string) $snapshot['external_order_id'] !== $event->externalOrderId()) {
            throw new \RuntimeException('Paymos event external order does not match FOSSBilling snapshot.');
        }
        if ((string) $snapshot['paymos_invoice_id'] !== '' && $event->invoiceId() !== '' && (string) $snapshot['paymos_invoice_id'] !== $event->invoiceId()) {
            throw new \RuntimeException('Paymos event invoice ID does not match FOSSBilling snapshot.');
        }
    }

    private function assertPayloadEnvironment(WebhookEvent $event, string $environment): void
    {
        $payload = $event->toArray();
        $data = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : [];
        $rawIsTest = array_key_exists('is_test', $data) ? $data['is_test'] : null;

        if (!EnvironmentGuard::matchesIsTest($rawIsTest, $environment)) {
            throw new \RuntimeException('Paymos webhook payload is_test does not match verified environment.');
        }
    }

    private function client(string $environment): Client
    {
        if ($this->clientFactory !== null) {
            return ($this->clientFactory)($environment);
        }

        return new Client($this->config->clientConfig($environment));
    }

    private function commitEvent(string $eventId): void
    {
        if (!$this->eventStore->commit($eventId)) {
            throw new \PDOException('Failed to commit webhook deduplication event.');
        }
    }

    private function releaseEvent(?string $eventId): void
    {
        if ($eventId === null || $eventId === '') {
            return;
        }

        try {
            $this->eventStore->release($eventId);
        } catch (\Throwable $e) {
            // Preserve the original failure while the owner-fenced reservation expires safely.
        }
    }

    private static function eventTypeForStatus(string $status): string
    {
        switch (StatusMapper::invoiceAction('', $status)) {
            case StatusMapper::ACTION_CONFIRMING:
                return 'invoice.confirming';
            case StatusMapper::ACTION_AWAITING_PAYMENT:
                return $status === 'awaiting_payment' ? 'invoice.awaiting_payment' : 'invoice.underpaid_waiting';
            case StatusMapper::ACTION_PAYMENT_COMPLETE:
                return $status === 'paid_over' ? 'invoice.paid_over' : 'invoice.paid';
            case StatusMapper::ACTION_FAIL_ORDER:
                return 'invoice.underpaid';
            case StatusMapper::ACTION_CANCEL_ORDER:
                return $status === 'expired' ? 'invoice.expired' : 'invoice.cancelled';
        }

        return 'invoice.updated';
    }

    /**
     * Format a collision-free `(type, rel_id)` pair guaranteed to fit FOSSBilling's VARCHAR(20)
     * `client_balance.rel_id` column. Uses `type = 'transaction'` ONLY with a real Transaction ID;
     * otherwise scopes under `type = 'Paymos'` with a deterministic hash so it NEVER collides
     * with unrelated `type = 'transaction'` rows whose ID happens to equal the invoice ID.
     *
     * @param array<string, mixed> $payment
     * @return array{type: string, rel_id: string}
     */
    public static function formatClientBalanceRef(string $transactionRecordId, array $payment, string $txHash): array
    {
        $candidate = trim($transactionRecordId);
        if ($candidate !== '') {
            return [
                'type' => 'transaction',
                'rel_id' => substr($candidate, 0, 20),
            ];
        }

        $scope = '';
        foreach (['external_order_id', 'paymos_invoice_id'] as $key) {
            if (isset($payment[$key]) && is_scalar($payment[$key]) && trim((string) $payment[$key]) !== '') {
                $scope = trim((string) $payment[$key]);
                break;
            }
        }
        if ($scope === '') {
            $scope = trim($txHash);
        }
        if ($scope === '' && isset($payment['invoice_id']) && is_scalar($payment['invoice_id'])) {
            $scope = 'inv_' . trim((string) $payment['invoice_id']);
        }

        return [
            'type' => 'Paymos',
            'rel_id' => substr('pm_' . hash('sha256', $scope), 0, 20),
        ];
    }

    /**
     * Format a client_balance.rel_id value guaranteed to fit FOSSBilling's VARCHAR(20) column.
     *
     * @param array<string, mixed> $payment
     */
    public static function formatClientBalanceRelId(string $transactionRecordId, array $payment, string $txHash): string
    {
        return self::formatClientBalanceRef($transactionRecordId, $payment, $txHash)['rel_id'];
    }

    /**
     * Create a native FOSSBilling Transaction record (Doctrine 2.0 or RedBean 0.7/0.8) when
     * settlement arrives via the fixed /api/guest/paymos/webhook endpoint (where ipn.php has
     * not pre-created a row).
     *
     * @param mixed $di
     * @param array<string, mixed> $payment
     * @param array<string, mixed> $fields
     */
    private static function createTransactionRecord($di, object $invoiceModel, array $payment, array $fields, int $now): string
    {
        $em = self::readDiKey($di, 'em');
        $db = self::readDiKey($di, 'db');
        $ip = isset($_SERVER['REMOTE_ADDR']) && is_scalar($_SERVER['REMOTE_ADDR'])
            ? substr((string) $_SERVER['REMOTE_ADDR'], 0, 45)
            : null;

        $useDoctrine = is_object($em)
            && method_exists($em, 'persist')
            && method_exists($em, 'flush')
            && class_exists(self::DOCTRINE_TRANSACTION_ENTITY)
            && (is_a($invoiceModel, self::DOCTRINE_INVOICE_ENTITY) || !is_object($db) || !method_exists($db, 'dispense'));

        if ($useDoctrine) {
            try {
                $txClass = self::DOCTRINE_TRANSACTION_ENTITY;
                $tx = new $txClass();
                $createFields = [
                    'invoice_id' => (int) ($fields['invoice_id'] ?? ($payment['invoice_id'] ?? 0)),
                    'txn_id' => (string) ($fields['txn_id'] ?? ($payment['transaction_id'] ?? '')),
                    'txn_status' => (string) ($fields['txn_status'] ?? ($payment['status'] ?? 'paid')),
                    'status' => 'received',
                    'type' => 'payment',
                    'amount' => (string) ($fields['amount'] ?? ($payment['amount'] ?? '0')),
                    'currency' => (string) ($fields['currency'] ?? ($payment['currency'] ?? '')),
                    'validate_ipn' => true,
                    'ip' => $ip,
                    'created_at' => $now,
                ];
                self::applyDoctrineTransactionFields($tx, $createFields, $now, $invoiceModel);

                $gatewayObj = method_exists($invoiceModel, 'getGateway') ? $invoiceModel->getGateway() : null;
                if (is_object($gatewayObj) && method_exists($tx, 'setGateway') && self::acceptsFirstArgument(new \ReflectionMethod($tx, 'setGateway'), $gatewayObj)) {
                    $tx->setGateway($gatewayObj);
                } elseif (method_exists($tx, 'setGatewayId')) {
                    $gwId = self::resolveGatewayId($di, $invoiceModel);
                    if ($gwId !== null && $gwId > 0) {
                        $tx->setGatewayId($gwId);
                    }
                }

                $em->persist($tx);
                $em->flush();

                $id = method_exists($tx, 'getId') ? $tx->getId() : ($tx->id ?? null);
                if (is_numeric($id) && (int) $id > 0) {
                    return (string) (int) $id;
                }
            } catch (\Throwable $e) {
                // Fall through to RedBean if available.
            }
        }

        if (!is_object($db) || !method_exists($db, 'dispense') || !method_exists($db, 'store')) {
            return '';
        }

        try {
            $tx = $db->dispense('Transaction');
            if (!is_object($tx)) {
                return '';
            }

            $tx->invoice_id = (int) ($fields['invoice_id'] ?? ($payment['invoice_id'] ?? 0));
            $gatewayId = self::resolveGatewayId($di, $invoiceModel);
            if ($gatewayId !== null && $gatewayId > 0) {
                $tx->gateway_id = $gatewayId;
            }

            $tx->txn_id = (string) ($fields['txn_id'] ?? ($payment['transaction_id'] ?? ''));
            $tx->txn_status = (string) ($fields['txn_status'] ?? ($payment['status'] ?? 'paid'));
            $tx->status = 'received';
            $tx->type = 'payment';
            $tx->amount = (string) ($fields['amount'] ?? ($payment['amount'] ?? '0'));
            $tx->currency = (string) ($fields['currency'] ?? ($payment['currency'] ?? ''));
            $tx->validate_ipn = 1;
            $tx->ip = $ip;
            $timestamp = date('Y-m-d H:i:s', $now);
            $tx->created_at = $timestamp;
            $tx->updated_at = $timestamp;

            $id = $db->store($tx);
            if (is_numeric($id) && (int) $id > 0) {
                return (string) (int) $id;
            }
        } catch (\Throwable $e) {
            return '';
        }

        return '';
    }

    /**
     * @param mixed $di
     */
    private static function resolveGatewayId($di, ?object $invoiceModel): ?int
    {
        if (is_object($invoiceModel)) {
            if (method_exists($invoiceModel, 'getGateway')) {
                $gw = $invoiceModel->getGateway();
                if (is_object($gw)) {
                    $gwId = method_exists($gw, 'getId') ? $gw->getId() : ($gw->id ?? null);
                    if (is_numeric($gwId) && (int) $gwId > 0) {
                        return (int) $gwId;
                    }
                }
            }
            if (method_exists($invoiceModel, 'getGatewayId') && is_numeric($invoiceModel->getGatewayId()) && (int) $invoiceModel->getGatewayId() > 0) {
                return (int) $invoiceModel->getGatewayId();
            }
            if (isset($invoiceModel->gateway_id) && is_numeric($invoiceModel->gateway_id) && (int) $invoiceModel->gateway_id > 0) {
                return (int) $invoiceModel->gateway_id;
            }
        }

        $em = self::readDiKey($di, 'em');
        if (is_object($em)) {
            if (method_exists($em, 'getRepository') && class_exists('Box\\Mod\\Invoice\\Entity\\PayGateway')) {
                try {
                    $gw = $em->getRepository('Box\\Mod\\Invoice\\Entity\\PayGateway')->findOneBy(['gateway' => 'Paymos']);
                    if (is_object($gw)) {
                        $gwId = method_exists($gw, 'getId') ? $gw->getId() : ($gw->id ?? null);
                        if (is_numeric($gwId) && (int) $gwId > 0) {
                            return (int) $gwId;
                        }
                    }
                } catch (\Throwable $e) {
                    // Continue.
                }
            }
            if (method_exists($em, 'getConnection')) {
                try {
                    $conn = $em->getConnection();
                    $val = self::fetchSingleColumnFromConnection($conn, 'SELECT id FROM pay_gateway WHERE gateway = ? LIMIT 1', ['Paymos']);
                    if (is_numeric($val) && (int) $val > 0) {
                        return (int) $val;
                    }
                } catch (\Throwable $e) {
                    // Continue.
                }
            }
        }

        $db = self::readDiKey($di, 'db');
        if (is_object($db) && method_exists($db, 'findOne')) {
            try {
                $gw = $db->findOne('PayGateway', 'gateway = :gw', [':gw' => 'Paymos']);
                if (is_object($gw) && isset($gw->id) && is_numeric($gw->id) && (int) $gw->id > 0) {
                    return (int) $gw->id;
                }
            } catch (\Throwable $e) {
                return null;
            }
        }

        return null;
    }

    /**
     * Persist a redacted audit note onto the FOSSBilling Invoice record (Doctrine or RedBean).
     *
     * @param mixed $di
     */
    private static function appendInvoiceNote($di, int $invoiceId, string $safeNote): void
    {
        if ($invoiceId <= 0 || trim($safeNote) === '') {
            return;
        }

        $em = self::readDiKey($di, 'em');
        if (is_object($em) && method_exists($em, 'find')) {
            $entity = self::findDoctrineEntity($em, self::DOCTRINE_INVOICE_ENTITY, $invoiceId);
            if (is_object($entity) && method_exists($entity, 'setNotes')) {
                try {
                    $existing = method_exists($entity, 'getNotes') ? trim((string) $entity->getNotes()) : '';
                    if ($existing === '' || strpos($existing, $safeNote) === false) {
                        $entity->setNotes($existing !== '' ? ($existing . "\n" . $safeNote) : $safeNote);
                        if (method_exists($em, 'flush')) {
                            $em->flush();
                        }
                    }
                    return;
                } catch (\Throwable $e) {
                    // Fall back to RedBean below.
                }
            }
        }

        $db = self::readDiKey($di, 'db');
        if (is_object($db) && method_exists($db, 'getExistingModelById') && method_exists($db, 'store')) {
            try {
                $model = $db->getExistingModelById('Invoice', $invoiceId);
                if (is_object($model)) {
                    $existing = isset($model->notes) && is_scalar($model->notes) ? trim((string) $model->notes) : '';
                    if ($existing === '' || strpos($existing, $safeNote) === false) {
                        $model->notes = $existing !== '' ? ($existing . "\n" . $safeNote) : $safeNote;
                        $db->store($model);
                    }
                }
            } catch (\Throwable $e) {
                // Non-fatal in minimal test doubles.
            }
        }
    }

    /**
     * @param mixed $di
     * @param mixed $apiAdmin
     * @param mixed $transactionRecordId
     * @param array<string, mixed> $fields
     */
    private static function updateTransactionRecord($di, $apiAdmin, $transactionRecordId, array $fields, int $now, ?object $invoiceModel = null): void
    {
        if ($transactionRecordId === null || $transactionRecordId === '') {
            return;
        }

        $em = self::readDiKey($di, 'em');
        if (is_object($em) && method_exists($em, 'find')) {
            $tx = self::findDoctrineEntity($em, self::DOCTRINE_TRANSACTION_ENTITY, (int) $transactionRecordId);
            if (is_object($tx)) {
                $invoiceForTx = $invoiceModel;
                if ($invoiceForTx === null && isset($fields['invoice_id']) && is_numeric($fields['invoice_id'])) {
                    $invoiceForTx = self::findDoctrineEntity($em, self::DOCTRINE_INVOICE_ENTITY, (int) $fields['invoice_id']);
                }
                self::applyDoctrineTransactionFields($tx, $fields, $now, $invoiceForTx);
                if (method_exists($em, 'persist')) {
                    $em->persist($tx);
                }
                if (method_exists($em, 'flush')) {
                    $em->flush();
                }
                return;
            }
        }

        $db = self::readDiKey($di, 'db');
        if (is_object($db) && method_exists($db, 'getExistingModelById') && method_exists($db, 'store')) {
            try {
                $tx = $db->getExistingModelById('Transaction', (int) $transactionRecordId);
                if (is_object($tx)) {
                    foreach ($fields as $key => $value) {
                        $tx->{$key} = $value;
                    }
                    $tx->updated_at = date('Y-m-d H:i:s', $now);
                    $db->store($tx);
                    return;
                }
            } catch (\Throwable $e) {
                // Fall back to admin API update below.
            }
        }

        if (is_object($apiAdmin) && (method_exists($apiAdmin, 'invoice_transaction_update') || method_exists($apiAdmin, '__call'))) {
            $payload = $fields;
            $payload['id'] = (int) $transactionRecordId;
            $apiAdmin->invoice_transaction_update($payload);
        }
    }

    private static function findDoctrineEntity(object $em, string $entityClass, int $id): ?object
    {
        if ($id <= 0 || !method_exists($em, 'find')) {
            return null;
        }
        try {
            $entity = $em->find($entityClass, $id);
            return is_object($entity) ? $entity : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $payment
     * @param mixed $em
     * @param mixed $db
     */
    private static function resolveInvoiceModel(array $payment, $em, $db): ?object
    {
        $raw = $payment['billing_raw'] ?? null;
        if (is_object($raw)) {
            return $raw;
        }

        $invoiceId = (int) ($payment['invoice_id'] ?? 0);
        if (is_object($em) && method_exists($em, 'find')) {
            $entity = self::findDoctrineEntity($em, self::DOCTRINE_INVOICE_ENTITY, $invoiceId);
            if (is_object($entity)) {
                return $entity;
            }
        }

        if (is_object($db) && method_exists($db, 'getExistingModelById')) {
            try {
                $model = $db->getExistingModelById('Invoice', $invoiceId);
                return is_object($model) ? $model : null;
            } catch (\Throwable $e) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payment
     * @param mixed $em
     * @param mixed $db
     */
    private static function resolveClientModel(array $payment, ?object $invoiceModel, $em, $db): ?object
    {
        $clientId = isset($payment['client_id']) && is_numeric($payment['client_id'])
            ? (int) $payment['client_id']
            : null;

        if (is_object($em) && method_exists($em, 'find')) {
            if (is_object($invoiceModel) && method_exists($invoiceModel, 'getClient')) {
                $client = $invoiceModel->getClient();
                if (is_object($client)) {
                    return $client;
                }
            }
            if ($clientId === null && is_object($invoiceModel)) {
                $clientId = self::extractEntityClientId($invoiceModel);
            }
            if ($clientId !== null) {
                $client = self::findDoctrineEntity($em, self::DOCTRINE_CLIENT_ENTITY, $clientId);
                if (is_object($client)) {
                    return $client;
                }
            }
        }

        if (is_object($db) && method_exists($db, 'getExistingModelById')) {
            $resolvedId = $clientId;
            if ($resolvedId === null && is_object($invoiceModel) && isset($invoiceModel->client_id) && is_numeric($invoiceModel->client_id)) {
                $resolvedId = (int) $invoiceModel->client_id;
            }
            if ($resolvedId !== null && $resolvedId > 0) {
                try {
                    $model = $db->getExistingModelById('Client', $resolvedId);
                    return is_object($model) ? $model : null;
                } catch (\Throwable $e) {
                    return null;
                }
            }
        }

        return null;
    }

    /**
     * @param mixed $di
     */
    private static function extractEntityInvoiceAmount($di, object $model, string $status = ''): string
    {
        if ($status !== 'paid') {
            if (method_exists($model, 'getBalanceDue')) {
                $due = $model->getBalanceDue();
                if (is_scalar($due) && trim((string) $due) !== '') {
                    return (string) $due;
                }
            }
            if (isset($model->balance_due) && is_scalar($model->balance_due) && trim((string) $model->balance_due) !== '') {
                return (string) $model->balance_due;
            }
        }

        $modService = self::readDiKey($di, 'mod_service');
        if (is_callable($modService)) {
            $invoiceService = $modService('invoice');
            if ($status !== 'paid' && is_object($invoiceService) && method_exists($invoiceService, 'getBalanceDue')) {
                $due = $invoiceService->getBalanceDue($model);
                if (is_scalar($due) && trim((string) $due) !== '') {
                    return (string) $due;
                }
            }
            if (is_object($invoiceService) && method_exists($invoiceService, 'getTotalWithTax')) {
                return (string) $invoiceService->getTotalWithTax($model);
            }
        }

        if (method_exists($model, 'getTotal')) {
            return (string) $model->getTotal();
        }
        if (isset($model->total)) {
            return (string) $model->total;
        }

        return '';
    }

    /**
     * Close the FOSSBilling invoice from the client balance the way the bundled gateways do
     * (PayPalEmail 0.8.9 & FOSSBilling 2.0): an "Add funds" invoice is marked paid without
     * spending the balance it just topped up; any other invoice is issued/approved first
     * (tryPayWithCredits skips unissued/unapproved invoices) and then paid from the balance.
     *
     * @param mixed $invoiceService
     */
    private static function payInvoiceFromBalance($invoiceService, object $invoiceModel): void
    {
        if (!is_object($invoiceService)) {
            throw new \RuntimeException('FOSSBilling invoice service is unavailable for payment settlement.');
        }

        $isDeposit = method_exists($invoiceService, 'isInvoiceTypeDeposit')
            && $invoiceService->isInvoiceTypeDeposit($invoiceModel);
        if ($isDeposit) {
            if (method_exists($invoiceService, 'markAsPaid')) {
                $invoiceService->markAsPaid($invoiceModel);
            }
            return;
        }

        if (self::isInvoiceModelApproved($invoiceModel) === false) {
            if (method_exists($invoiceService, 'issueInvoice')) {
                $invoiceService->issueInvoice($invoiceModel, ['use_credits' => false]);
            } elseif (method_exists($invoiceService, 'approveInvoice')) {
                $invoiceService->approveInvoice($invoiceModel, ['use_credits' => false]);
            }
        }
        $invoiceService->payInvoiceWithCredits($invoiceModel);
    }

    /**
     * Whether addFunds() wrote the client_balance row for this credit `(client_id, type, rel_id)`.
     * Supports both RedBean (`$di['db']`) and Doctrine-only 2.0 (`$di['em']->getConnection()`).
     * Returns null when the ledger cannot be read.
     *
     * @param mixed $di
     */
    private static function balanceHasCredit($di, object $clientModel, string $relId, string $type = 'transaction'): ?bool
    {
        if ($relId === '' || trim($type) === '') {
            return null;
        }
        $clientId = method_exists($clientModel, 'getId') ? $clientModel->getId() : ($clientModel->id ?? null);
        if (!is_numeric($clientId)) {
            return null;
        }

        $db = self::readDiKey($di, 'db');
        if (is_object($db) && method_exists($db, 'findOne')) {
            try {
                $row = $db->findOne('ClientBalance', 'client_id = :client_id AND type = :type AND rel_id = :rel_id', [
                    ':client_id' => (int) $clientId,
                    ':type' => $type,
                    ':rel_id' => $relId,
                ]);
                return $row !== null && $row !== false;
            } catch (\Throwable $e) {
                return null;
            }
        }

        $em = self::readDiKey($di, 'em');
        if (is_object($em) && method_exists($em, 'getConnection')) {
            try {
                $conn = $em->getConnection();
                $found = self::fetchSingleColumnFromConnection(
                    $conn,
                    'SELECT 1 FROM client_balance WHERE client_id = ? AND type = ? AND rel_id = ? LIMIT 1',
                    [(int) $clientId, $type, $relId]
                );
                if ($found !== self::CONNECTION_UNSUPPORTED) {
                    return $found !== false && $found !== null;
                }
            } catch (\Throwable $e) {
                return null;
            }
        }

        return null;
    }

    private const CONNECTION_UNSUPPORTED = '__PAYMOS_CONN_UNSUPPORTED__';

    /**
     * @param mixed $conn
     * @param array<int, mixed> $params
     * @return mixed
     */
    private static function fetchSingleColumnFromConnection($conn, string $sql, array $params)
    {
        if (is_object($conn) && method_exists($conn, 'fetchOne')) {
            return $conn->fetchOne($sql, $params);
        }
        if (is_object($conn) && method_exists($conn, 'executeQuery')) {
            $result = $conn->executeQuery($sql, $params);
            if (is_object($result) && method_exists($result, 'fetchOne')) {
                return $result->fetchOne();
            }
            if (is_object($result) && method_exists($result, 'fetchColumn')) {
                return $result->fetchColumn();
            }
        }
        if ($conn instanceof \PDO) {
            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchColumn();
        }
        if (is_object($conn) && method_exists($conn, 'getNativeConnection')) {
            $native = $conn->getNativeConnection();
            if ($native instanceof \PDO) {
                $stmt = $native->prepare($sql);
                $stmt->execute($params);
                return $stmt->fetchColumn();
            }
        }

        return self::CONNECTION_UNSUPPORTED;
    }

    /**
     * null when the model does not expose its issued/approved flag.
     */
    private static function isInvoiceModelApproved(object $invoiceModel): ?bool
    {
        foreach (['isIssued', 'getIssued', 'isApproved', 'getApproved'] as $method) {
            if (method_exists($invoiceModel, $method)) {
                return (bool) $invoiceModel->{$method}();
            }
        }
        if (isset($invoiceModel->issued) && is_scalar($invoiceModel->issued)) {
            return (bool) (int) $invoiceModel->issued;
        }
        if (isset($invoiceModel->approved) && is_scalar($invoiceModel->approved)) {
            return (bool) (int) $invoiceModel->approved;
        }

        return null;
    }

    /**
     * Lower-case status of a FOSSBilling invoice model, or null when it does not expose one.
     */
    private static function invoiceModelStatus(object $invoiceModel): ?string
    {
        if (method_exists($invoiceModel, 'getStatus')) {
            $status = $invoiceModel->getStatus();
            if ($status instanceof \BackedEnum) {
                $status = $status->value;
            }
            return is_scalar($status) ? strtolower(trim((string) $status)) : null;
        }
        if (isset($invoiceModel->status) && is_scalar($invoiceModel->status)) {
            return strtolower(trim((string) $invoiceModel->status));
        }

        return null;
    }

    private static function extractEntityClientId(object $invoice): ?int
    {
        if (method_exists($invoice, 'getClient')) {
            $client = $invoice->getClient();
            if (is_object($client)) {
                if (method_exists($client, 'getId') && is_numeric($client->getId())) {
                    return (int) $client->getId();
                }
                if (isset($client->id) && is_numeric($client->id)) {
                    return (int) $client->id;
                }
            }
        }
        if (method_exists($invoice, 'getClientId') && is_numeric($invoice->getClientId())) {
            return (int) $invoice->getClientId();
        }
        if (isset($invoice->client_id) && is_numeric($invoice->client_id)) {
            return (int) $invoice->client_id;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private static function applyDoctrineTransactionFields(object $tx, array $fields, int $now, ?object $invoiceModel = null): void
    {
        if ($invoiceModel !== null && method_exists($tx, 'setInvoice')) {
            try {
                if (self::acceptsFirstArgument(new \ReflectionMethod($tx, 'setInvoice'), $invoiceModel)) {
                    $tx->setInvoice($invoiceModel);
                }
            } catch (\Throwable $e) {
                // Fall through to scalar setters.
            }
        }

        $setterMap = [
            'txn_id' => 'setTxnId',
            'txn_status' => 'setTxnStatus',
            'status' => 'setStatus',
            'type' => 'setType',
            'amount' => 'setAmount',
            'currency' => 'setCurrency',
            'invoice_id' => 'setInvoiceId',
            'ip' => 'setIp',
            'validate_ipn' => 'setValidateIpn',
            'note' => 'setNote',
        ];

        foreach ($setterMap as $field => $method) {
            if (!array_key_exists($field, $fields) || !method_exists($tx, $method)) {
                continue;
            }
            $value = $fields[$field];
            if ($value === null && in_array($field, ['ip', 'note'], true)) {
                continue;
            }
            if ($field === 'amount') {
                $value = self::coerceNumericSetterArg($tx, $method, $value);
            } elseif ($field === 'invoice_id') {
                $value = (int) $value;
            } elseif ($field === 'validate_ipn') {
                $value = self::coerceBoolOrIntSetterArg($tx, $method, (bool) $value);
            } else {
                $value = (string) $value;
            }
            $tx->{$method}($value);
        }

        if (isset($fields['created_at']) && method_exists($tx, 'setCreatedAt')) {
            $tx->setCreatedAt(self::coerceDateTimeSetterArg($tx, 'setCreatedAt', (int) $fields['created_at']));
        }
        if (method_exists($tx, 'setUpdatedAt')) {
            $tx->setUpdatedAt(self::coerceDateTimeSetterArg($tx, 'setUpdatedAt', $now));
        }
    }

    private static function acceptsFirstArgument(\ReflectionMethod $method, object $argument): bool
    {
        $params = $method->getParameters();
        if (!isset($params[0])) {
            return false;
        }
        $type = $params[0]->getType();
        if ($type === null) {
            return true;
        }
        if (!$type instanceof \ReflectionNamedType) {
            return false;
        }
        if ($type->isBuiltin()) {
            return in_array($type->getName(), ['object', 'mixed'], true);
        }

        return is_a($argument, $type->getName());
    }

    /**
     * @return bool|int
     */
    private static function coerceBoolOrIntSetterArg(object $entity, string $method, bool $value)
    {
        try {
            $ref = new \ReflectionMethod($entity, $method);
            $params = $ref->getParameters();
            if (isset($params[0])) {
                $type = $params[0]->getType();
                if ($type instanceof \ReflectionNamedType && $type->getName() === 'int') {
                    return $value ? 1 : 0;
                }
            }
        } catch (\Throwable $e) {
            // Default to bool.
        }

        return $value;
    }

    private static function isTransientRuntimeMessage(string $message): bool
    {
        if (strpos($message, 'Paymos HTTP error:') === 0) {
            return true;
        }

        $lower = strtolower($message);
        foreach ([
            'lock timeout',
            'timed out',
            'connection refused',
            'could not resolve host',
            'temporarily unavailable',
            'deadlock',
        ] as $needle) {
            if (strpos($lower, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function coerceNumericSetterArg(object $entity, string $method, $value)
    {
        try {
            $ref = new \ReflectionMethod($entity, $method);
            $params = $ref->getParameters();
            if (isset($params[0])) {
                $type = $params[0]->getType();
                if ($type instanceof \ReflectionNamedType && $type->getName() === 'float') {
                    return (float) $value;
                }
            }
        } catch (\Throwable $e) {
            // Default to string.
        }

        return (string) $value;
    }

    /**
     * @return mixed
     */
    private static function coerceDateTimeSetterArg(object $entity, string $method, int $timestamp)
    {
        try {
            $ref = new \ReflectionMethod($entity, $method);
            $params = $ref->getParameters();
            if (isset($params[0])) {
                $type = $params[0]->getType();
                $typeNames = [];
                if ($type instanceof \ReflectionNamedType) {
                    $typeNames[] = ltrim($type->getName(), '\\');
                } elseif ($type instanceof \ReflectionUnionType) {
                    foreach ($type->getTypes() as $member) {
                        if ($member instanceof \ReflectionNamedType) {
                            $typeNames[] = ltrim($member->getName(), '\\');
                        }
                    }
                }
                if (in_array('DateTimeImmutable', $typeNames, true) || in_array('DateTimeInterface', $typeNames, true)) {
                    return (new \DateTimeImmutable())->setTimestamp($timestamp);
                }
                if (in_array('DateTime', $typeNames, true)) {
                    return (new \DateTime())->setTimestamp($timestamp);
                }
            }
        } catch (\Throwable $e) {
            // Fall through to formatted string.
        }

        return date('Y-m-d H:i:s', $timestamp);
    }

    /**
     * @param mixed $di
     * @return mixed
     */
    private static function readDiKey($di, string $key)
    {
        if (is_array($di)) {
            return $di[$key] ?? null;
        }
        if ($di instanceof \ArrayAccess) {
            try {
                return $di->offsetExists($key) ? $di[$key] : null;
            } catch (\Throwable $e) {
                return null;
            }
        }
        if (is_object($di) && method_exists($di, 'has') && method_exists($di, 'get')) {
            try {
                return $di->has($key) ? $di->get($key) : null;
            } catch (\Throwable $e) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function log(string $level, string $message, array $context = []): void
    {
        if ($this->logger !== null) {
            ($this->logger)($level, $this->config->redact($message), $context);
        }
    }

    private function now(): int
    {
        return (int) ($this->clock)();
    }
}
