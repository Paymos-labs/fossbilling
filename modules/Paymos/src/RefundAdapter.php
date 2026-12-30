<?php

declare(strict_types=1);

namespace PaymosFossBilling;

use Paymos\Client;
use Paymos\Exception\ApiException;
use Paymos\Plugin\AmountGuard;
use Paymos\Plugin\EnvironmentGuard;
use Paymos\Plugin\ExternalRefundObservation;
use Paymos\Plugin\NativeProjectionResult;
use Paymos\Plugin\NativeRefundProjectorInterface;
use Paymos\Plugin\RefundCoordinator;
use Paymos\Plugin\RefundCopy;
use Paymos\Plugin\RefundDiscovery;
use Paymos\Plugin\RefundIntent;
use Paymos\Plugin\RefundStates;
use Paymos\Plugin\VerifiedRefund;
use Paymos\Webhook\WebhookEvent;

final class RefundAdapter implements NativeRefundProjectorInterface
{
    private const DOCTRINE_INVOICE_ENTITY = 'Box\\Mod\\Invoice\\Entity\\Invoice';
    private const DOCTRINE_PAY_GATEWAY_ENTITY = 'Box\\Mod\\Invoice\\Entity\\PayGateway';
    private const PANEL_DISCOVERY_THROTTLE_SECONDS = 60;

    /** @var array<string, int> */
    private const ZERO_DECIMAL_CURRENCIES = [
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'HUF' => 0, 'ISK' => 0,
        'JPY' => 0, 'KMF' => 0, 'KRW' => 0, 'MGA' => 0, 'PYG' => 0, 'RWF' => 0,
        'TWD' => 0, 'UGX' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0, 'XOF' => 0, 'XPF' => 0,
    ];

    /** @var array<string, int> */
    private const THREE_DECIMAL_CURRENCIES = [
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'TND' => 3,
    ];

    /** @var array<int, string> */
    private const UNMANAGED_FIELDS = [
        'address',
        'destination_address',
        'network',
        'parts',
        'crypto_amount',
        'recipient',
        'wallet',
        'fee',
        'partial_amount',
        'custom_amount',
    ];

    private CredentialStore $credentialStore;
    private SnapshotStore $snapshotStore;
    private RefundIntentStore $store;

    /** @var callable(string, array<string, mixed>): array<string, mixed> */
    private $native;

    /** @var callable(string): Client|null */
    private $clientFactory;

    /** @var callable(): void */
    private $authorize;

    /** @var callable(): int */
    private $clock;

    /** @var callable(string, string, array<string, mixed>): void|null */
    private $logger;

    private ?Config $config;

    /**
     * @param callable(string, array<string, mixed>): array<string, mixed> $native
     * @param callable(string): Client|null $clientFactory
     * @param callable(): void|null $authorize
     * @param callable(): int|null $clock
     * @param callable(string, string, array<string, mixed>): void|null $logger
     */
    public function __construct(
        CredentialStore $credentialStore,
        SnapshotStore $snapshotStore,
        RefundIntentStore $store,
        callable $native,
        ?callable $clientFactory = null,
        ?callable $authorize = null,
        ?callable $clock = null,
        ?callable $logger = null,
        ?Config $config = null
    ) {
        $this->credentialStore = $credentialStore;
        $this->snapshotStore = $snapshotStore;
        $this->store = $store;
        $this->native = $native;
        $this->clientFactory = $clientFactory;
        $this->authorize = $authorize ?? static function (): void {
            throw new \RuntimeException('refund_admin_access_denied');
        };
        $this->clock = $clock ?? static function (): int {
            return time();
        };
        $this->logger = $logger;
        $this->config = $config;
    }

    /**
     * Submit an admin-authorized full or overpayment refund through SDK RefundCoordinator.
     *
     * @param array<string, mixed> $input
     */
    public function submit(array $input): RefundIntent
    {
        ($this->authorize)();

        foreach (self::UNMANAGED_FIELDS as $forbidden) {
            if (array_key_exists($forbidden, $input)) {
                throw new \RuntimeException('refund_managed_input_only');
            }
        }

        $rawPaymentKey = $input['invoice_id'] ?? ($input['invoiceid'] ?? '');
        $paymentKey = is_scalar($rawPaymentKey) ? trim((string) $rawPaymentKey) : '';
        $token = isset($input['request_token']) && is_string($input['request_token']) ? trim($input['request_token']) : '';
        $mode = isset($input['mode']) && is_string($input['mode']) ? trim($input['mode']) : '';

        if (!preg_match('/\A[1-9][0-9]*\z/', $paymentKey)) {
            throw new \RuntimeException('refund_payment_key_invalid');
        }
        if (!RefundIntentStore::isUuidV4($token)) {
            throw new \RuntimeException('refund_durable_token_required');
        }
        if (!in_array($mode, [RefundStates::FULL, RefundStates::OVERPAYMENT], true)) {
            throw new \RuntimeException('refund_mode_invalid');
        }

        return $this->store->withPaymentLock($paymentKey, function () use ($input, $paymentKey, $token, $mode): RefundIntent {
            $installation = $this->credentialStore->installationId();
            $existing = $this->store->findByRequestToken($installation, $token);

            if ($existing !== null) {
                if ($existing->paymentKey() !== $paymentKey || $existing->mode() !== $mode) {
                    throw new \RuntimeException('refund_request_conflict');
                }
                $this->assertRequestMatchesDraft($input, $existing->fullDraft());
                $intent = $existing;
            } else {
                $snapshot = $this->nativeCall('snapshot', ['invoice_id' => (int) $paymentKey]);
                $this->assertOriginalPaid($snapshot);
                $draft = $mode === RefundStates::FULL ? $this->buildFullDraft($snapshot) : null;
                $this->assertRequestMatchesDraft($input, $draft);
                $mapping = $snapshot['mapping'];

                $intent = new RefundIntent([
                    'operation_id' => RefundIntentStore::uuid(),
                    'request_token' => $token,
                    'installation_id' => $installation,
                    'platform' => 'fossbilling',
                    'native_payment_key' => $paymentKey,
                    'invoice_id' => (string) $mapping['paymos_invoice_id'],
                    'project_id' => (string) $mapping['project_id'],
                    'environment' => (string) $mapping['environment'],
                    'mode' => $mode,
                    'full_draft' => $draft,
                ]);

                $reason = $this->preflight($intent);
                if ($reason !== null) {
                    throw new \RuntimeException(
                        $reason === NativeRefundProjectorInterface::PREFLIGHT_RETRY
                            ? 'refund_preflight_unavailable'
                            : $reason
                    );
                }

                $intent = $this->store->createIntent($intent);
            }

            $this->coordinator($intent)->submit($intent->operationId());
            $this->store->assertOwned();
            $this->reconcile($intent->operationId());

            return $this->store->getIntent($intent->operationId());
        });
    }

    /**
     * NativeRefundProjectorInterface::preflight()
     */
    public function preflight(RefundIntent $intent): ?string
    {
        try {
            $snapshot = $this->nativeCall('snapshot', ['invoice_id' => (int) $intent->paymentKey()]);
            $this->assertMapping($snapshot, $intent);
            $this->assertOriginalPaid($snapshot);
            $this->store->assertNoExternalReview($intent->paymentKey(), $intent->invoiceId());

            if ($intent->mode() === RefundStates::FULL && $this->buildFullDraft($snapshot) !== $intent->fullDraft()) {
                return 'refund_native_draft_changed';
            }

            $config = $this->credentialStore->refundConfig($intent->environment());
            if (!in_array('invoice_refunds_v1', $config['capabilities'], true)
                || $config['refund_contract_version'] !== 1
            ) {
                return 'refund_reconnect_required';
            }

            try {
                $invoice = $this->client($intent->environment())->invoices()->get($intent->invoiceId());
            } catch (ApiException $error) {
                if ($error->statusCode() === 429 || $error->statusCode() >= 500) {
                    return NativeRefundProjectorInterface::PREFLIGHT_RETRY;
                }
                return $error->errorCode() !== '' ? $error->errorCode() : $error->getMessage();
            } catch (\RuntimeException $error) {
                return NativeRefundProjectorInterface::PREFLIGHT_RETRY;
            }

            $this->store->assertOwned();
            $this->assertApiInvoice($invoice, $snapshot, $intent);

            $summary = $this->invoiceSummary($invoice, $intent);
            $field = $intent->mode() === RefundStates::FULL ? 'can_refund_full' : 'can_refund_overpayment';
            $amountField = $intent->mode() === RefundStates::FULL ? 'full_refund_amount' : 'overpayment_refund_amount';

            if (($summary[$field] ?? false) !== true) {
                return 'refund_mode_unavailable';
            }
            if (array_key_exists('refund_summary', $invoice)) {
                $amountVal = $summary[$amountField] ?? null;
                if (!is_string($amountVal)
                    || preg_match('/\A(?:0|[1-9][0-9]*)(?:\.[0-9]+)?\z/', $amountVal) !== 1
                    || AmountGuard::normalizeDecimal($amountVal) === '0'
                ) {
                    return 'refund_mode_unavailable';
                }
            }

            return null;
        } catch (\Throwable $error) {
            return $error->getMessage();
        }
    }

    /**
     * NativeRefundProjectorInterface::inspect()
     */
    public function inspect(string $operationId): NativeProjectionResult
    {
        $intent = $this->store->getIntent($operationId);
        $snapshot = $this->nativeCall('snapshot', ['invoice_id' => (int) $intent->paymentKey()]);

        try {
            $this->assertMapping($snapshot, $intent);
        } catch (\RuntimeException $error) {
            return $this->ambiguous($intent, $error->getMessage());
        }

        if ($intent->mode() === RefundStates::OVERPAYMENT) {
            $marker = $this->nativeCall('marker', [
                'invoice_id' => (int) $intent->paymentKey(),
                'operation_id' => $intent->operationId(),
                'withdrawal_id' => $intent->withdrawalId() ?? '',
                'mode' => RefundStates::OVERPAYMENT,
            ]);
            if (empty($marker['found'])) {
                $storedProjection = $intent->toArray()['projection'];
                if ($storedProjection !== null) {
                    return $this->ambiguous($intent, 'refund_cash_note_missing');
                }
                try {
                    $this->assertOriginalPaid($snapshot);
                } catch (\RuntimeException $error) {
                    return $this->ambiguous($intent, $error->getMessage());
                }
                return new NativeProjectionResult(NativeProjectionResult::ABSENT, RefundStates::OVERPAYMENT);
            }

            $obs = $intent->observation();
            if ($obs === null
                || ($marker['withdrawal_id'] ?? '') !== $intent->withdrawalId()
                || !AmountGuard::amountsEqual((string) ($marker['amount'] ?? ''), $obs->principalDecimal())
                || (string) ($marker['asset'] ?? '') !== $obs->currency() . '/' . $obs->network()
            ) {
                return $this->ambiguous($intent, 'refund_cash_note_conflict');
            }

            return new NativeProjectionResult(
                NativeProjectionResult::EXACT_MATCH,
                RefundStates::OVERPAYMENT,
                (string) ($marker['native_id'] ?? ('paymos_overpayment_' . $intent->operationId())),
                null,
                null,
                $obs->principalDecimal(),
                $obs->currency() . '/' . $obs->network()
            );
        }

        // Mode === 'full'
        $marker = $this->nativeCall('marker', [
            'invoice_id' => (int) $intent->paymentKey(),
            'operation_id' => $intent->operationId(),
            'withdrawal_id' => $intent->withdrawalId() ?? '',
            'mode' => RefundStates::FULL,
        ]);

        if (empty($marker['found'])) {
            try {
                $this->assertOriginalPaid($snapshot);
                if ($this->buildFullDraft($snapshot) !== $intent->fullDraft()) {
                    throw new \RuntimeException('refund_native_draft_changed');
                }
            } catch (\RuntimeException $error) {
                return $this->ambiguous($intent, $error->getMessage());
            }
            return new NativeProjectionResult(NativeProjectionResult::ABSENT, RefundStates::FULL);
        }

        $draft = $intent->fullDraft();
        if (!is_array($draft)
            || (string) ($marker['invoice_id'] ?? '') !== $intent->paymentKey()
            || (string) ($marker['withdrawal_id'] ?? '') !== (string) $intent->withdrawalId()
            || (string) ($marker['amount_minor'] ?? '') !== $draft['amount_minor']
            || strtoupper((string) ($marker['currency'] ?? '')) !== $draft['currency']
        ) {
            return $this->ambiguous($intent, 'refund_native_marker_conflict');
        }

        $nativeId = isset($marker['native_id']) && is_scalar($marker['native_id']) && trim((string) $marker['native_id']) !== ''
            ? trim((string) $marker['native_id'])
            : 'paymos_refund_' . (string) $intent->withdrawalId();

        return new NativeProjectionResult(
            NativeProjectionResult::EXACT_MATCH,
            RefundStates::FULL,
            $nativeId,
            $draft['amount_minor'],
            $draft['currency']
        );
    }

    /**
     * NativeRefundProjectorInterface::applyCompleted()
     * Called STRICTLY after verified completed status; NEVER makes Paymos HTTP calls.
     */
    public function applyCompleted(RefundIntent $intent, VerifiedRefund $refund): NativeProjectionResult
    {
        $this->store->assertOwned();

        if ($refund->status() !== 'completed'
            || $refund->withdrawalId() !== $intent->withdrawalId()
            || $refund->invoiceId() !== $intent->invoiceId()
            || $refund->mode() !== $intent->mode()
        ) {
            return $this->ambiguous($intent, 'refund_completion_required');
        }

        $existing = $this->inspect($intent->operationId());
        if ($existing->kind() !== NativeProjectionResult::ABSENT) {
            return $existing;
        }

        if ($intent->mode() === RefundStates::OVERPAYMENT) {
            $asset = $refund->currency() . '/' . $refund->network();
            $note = RefundCopy::text('cash_note', 'en')
                . ' [pmrf:' . $intent->operationId() . '] '
                . $refund->principalDecimal() . ' ' . $asset
                . ' (' . $refund->withdrawalId() . ')';

            $this->store->outsideTransaction(function () use ($intent, $refund, $asset, $note): void {
                $this->nativeCall('record_overpayment_note', [
                    'invoice_id' => (int) $intent->paymentKey(),
                    'operation_id' => $intent->operationId(),
                    'withdrawal_id' => $refund->withdrawalId(),
                    'amount' => $refund->principalDecimal(),
                    'asset' => $asset,
                    'note' => $note,
                ]);
            });

            return $this->inspect($intent->operationId());
        }

        $draft = $intent->fullDraft();
        if (!is_array($draft)) {
            return $this->ambiguous($intent, 'refund_full_draft_missing');
        }

        $note = 'Full refund completed through Paymos (withdrawal ' . $refund->withdrawalId()
            . ', operation ' . $intent->operationId() . ').';

        $this->store->outsideTransaction(function () use ($intent, $refund, $draft, $note): void {
            $this->nativeCall('refund_invoice_full', [
                'invoice_id' => (int) $intent->paymentKey(),
                'operation_id' => $intent->operationId(),
                'withdrawal_id' => $refund->withdrawalId(),
                'paymos_invoice_id' => $intent->invoiceId(),
                'original_transaction_id' => (string) ($draft['original_transaction_id'] ?? ''),
                'amount_decimal' => $draft['amount_decimal'],
                'amount_minor' => $draft['amount_minor'],
                'currency' => $draft['currency'],
                'client_id' => $draft['client_id'],
                'note' => $note,
            ]);
        });

        return $this->inspect($intent->operationId());
    }

    public function reconcile(string $operationId): string
    {
        $intent = $this->store->getIntent($operationId);
        return $this->store->withPaymentLock($intent->paymentKey(), function () use ($operationId): string {
            $intent = $this->store->getIntent($operationId);
            $action = $this->coordinator($intent)->reconcile($operationId);
            $this->store->assertOwned();

            $fresh = $this->store->getIntent($operationId);
            if ($fresh->mode() === RefundStates::FULL
                && $fresh->cashState() === RefundStates::COMPLETED
                && $fresh->projectionState() === RefundStates::PROJECTION_APPLIED
            ) {
                if ($this->store->claimEffect($operationId, 'confirmation', 1)->kind() === 'claimed') {
                    $this->store->recordEffectOutcome($operationId, 'confirmation', 1, RefundStates::EFFECT_SKIPPED);
                }
            }

            return $action;
        });
    }

    public function callback(WebhookEvent $event, string $environment): void
    {
        $wire = $event->toArray()['data'] ?? [];
        if (!is_array($wire)
            || !isset($wire['withdrawal_id'], $wire['invoice_id'], $wire['project_id'], $wire['is_test'])
            || !is_string($wire['withdrawal_id']) || $wire['withdrawal_id'] === ''
            || !is_string($wire['invoice_id']) || $wire['invoice_id'] === ''
            || !is_string($wire['project_id']) || $wire['project_id'] === ''
            || !EnvironmentGuard::matchesIsTest($wire['is_test'], $environment)
        ) {
            throw new \RuntimeException('refund_callback_scope_missing');
        }

        $intent = $this->store->findByWithdrawalId($wire['withdrawal_id']);
        if ($intent === null && isset($wire['external_order_id']) && is_string($wire['external_order_id']) && $wire['external_order_id'] !== '') {
            $intent = $this->store->findByExternalId($wire['external_order_id']);
        }

        if ($intent === null) {
            // Check local snapshotStore BEFORE making outbound API calls so foreign-store
            // or manual-invoice withdrawal.* refunds on a shared Paymos project return HTTP 200
            // with 0 outbound API calls instead of 2x GET amplification + 409 retry storms.
            $localSnapshot = $this->snapshotStore->findByPaymosInvoiceId($wire['invoice_id']);
            if ($localSnapshot === null || !is_numeric($localSnapshot['platform_ref'] ?? null)) {
                return;
            }
            // Refund initiated directly in Paymos Dashboard/API for a local FOSSBilling invoice:
            // verify via GET and project cleanly.
            $this->observeExternal($wire, $environment);
            return;
        }

        if ($intent->environment() !== $environment
            || $wire['invoice_id'] !== $intent->invoiceId()
            || $wire['project_id'] !== $intent->projectId()
            || (isset($wire['mode']) && $wire['mode'] !== $intent->mode())
            || (isset($wire['refund_mode']) && $wire['refund_mode'] !== $intent->mode())
            || ($intent->withdrawalId() !== null && $intent->withdrawalId() !== $wire['withdrawal_id'])
        ) {
            throw new \RuntimeException('refund_callback_scope_conflict');
        }

        $this->reconcile($intent->operationId());
    }

    /**
     * Verify and project an externally initiated (Paymos Dashboard / API) refund via
     * fresh GET /v1/refunds/{id} + GET /v1/invoices/{id} without ever calling POST /v1/refunds.
     *
     * @param array<string, mixed> $signal
     */
    public function observeExternal(array $signal, string $environment): void
    {
        if (!isset($signal['withdrawal_id'], $signal['invoice_id'])
            || !is_string($signal['withdrawal_id']) || $signal['withdrawal_id'] === ''
            || !is_string($signal['invoice_id']) || $signal['invoice_id'] === ''
            || !EnvironmentGuard::matchesIsTest($signal['is_test'] ?? null, $environment)
        ) {
            throw new \RuntimeException('refund_callback_scope_missing');
        }

        $client = $this->client($environment);
        $wire = $client->refunds()->get($signal['withdrawal_id']);
        $invoice = $client->invoices()->get($signal['invoice_id']);
        $refund = VerifiedRefund::fromApi($wire, $invoice, new \DateTimeImmutable('@' . $this->now()));

        if ($refund->withdrawalId() !== $signal['withdrawal_id']
            || $refund->invoiceId() !== $signal['invoice_id']
            || $refund->environment() !== $environment
            || (isset($signal['project_id']) && is_string($signal['project_id']) && $signal['project_id'] !== $refund->projectId())
            || (isset($signal['mode']) && is_string($signal['mode']) && $signal['mode'] !== $refund->mode())
            || (isset($signal['external_order_id']) && is_string($signal['external_order_id']) && $signal['external_order_id'] !== $refund->externalOrderId())
        ) {
            throw new \RuntimeException('refund_callback_scope_conflict');
        }

        $localSnapshot = $this->snapshotStore->findByPaymosInvoiceId($refund->invoiceId());
        if ($localSnapshot === null) {
            $ext = isset($invoice['order']['external_id']) && is_string($invoice['order']['external_id'])
                ? $invoice['order']['external_id']
                : '';
            if ($ext !== '') {
                $localSnapshot = $this->snapshotStore->findByExternalOrderId($ext);
            }
        }
        if ($localSnapshot === null || !is_numeric($localSnapshot['platform_ref'] ?? null)) {
            throw new \RuntimeException('refund_unbound_review');
        }

        $paymentKey = (string) ((int) $localSnapshot['platform_ref']);
        $refundConfig = $this->credentialStore->refundConfig($environment);
        if (($localSnapshot['project_id'] ?? '') !== $refund->projectId()
            || ($localSnapshot['environment'] ?? '') !== $environment
            || ($refundConfig['project_id'] ?? '') !== $refund->projectId()
        ) {
            throw new \RuntimeException('refund_external_scope_conflict');
        }

        $this->store->withPaymentLock($paymentKey, function () use ($refund, $paymentKey, $environment): void {
            $old = $this->store->findExternalByWithdrawalId($refund->withdrawalId());
            $row = ExternalRefundObservation::fold($old, $refund, $paymentKey);

            if ($refund->status() === 'completed' && $row['note_id'] === null) {
                if ($refund->mode() === RefundStates::OVERPAYMENT) {
                    $asset = $refund->currency() . '/' . $refund->network();
                    $note = RefundCopy::text('cash_note', 'en')
                        . ' [pmrf:external:' . $refund->withdrawalId() . '] '
                        . $refund->principalDecimal() . ' ' . $asset;

                    $res = $this->nativeCall('record_overpayment_note', [
                        'invoice_id' => (int) $paymentKey,
                        'operation_id' => 'external_' . $refund->withdrawalId(),
                        'withdrawal_id' => $refund->withdrawalId(),
                        'amount' => $refund->principalDecimal(),
                        'asset' => $asset,
                        'note' => $note,
                    ]);
                    $row['note_id'] = (string) ($res['native_id'] ?? ('paymos_external_' . $refund->withdrawalId()));
                    $row['review_reason'] = null;
                } else {
                    // Contract 3: verify all 4 isolation conditions before any native full-refund projection.
                    $normalizedEnv = EnvironmentGuard::normalize($environment);
                    if (!EnvironmentGuard::isSettlementAllowed($environment, $this->activeEnvironment())) {
                        $row['review_reason'] = 'refund_external_environment_mismatch';
                    } elseif ($this->hasOppositeEnvironmentPaidSnapshot($paymentKey, $normalizedEnv)) {
                        $row['review_reason'] = 'refund_external_cross_environment_paid_snapshot';
                    } else {
                        $existingMarker = $this->nativeCall('marker', [
                            'invoice_id' => (int) $paymentKey,
                            'operation_id' => 'external_' . $refund->withdrawalId(),
                            'withdrawal_id' => $refund->withdrawalId(),
                            'mode' => RefundStates::FULL,
                        ]);

                        if (!empty($existingMarker['found'])) {
                            $row['note_id'] = (string) ($existingMarker['native_id'] ?? ('paymos_refund_' . $refund->withdrawalId()));
                            $row['review_reason'] = null;
                        } else {
                            try {
                                $snapshot = $this->nativeCall('snapshot', [
                                    'invoice_id' => (int) $paymentKey,
                                    'paymos_invoice_id' => $refund->invoiceId(),
                                    'environment' => $normalizedEnv,
                                ]);
                                $mapping = is_array($snapshot['mapping'] ?? null) ? $snapshot['mapping'] : [];
                                if ((string) ($mapping['platform_ref'] ?? $paymentKey) !== $paymentKey
                                    || (string) ($mapping['paymos_invoice_id'] ?? '') !== $refund->invoiceId()
                                    || EnvironmentGuard::normalize($mapping['environment'] ?? '') !== $normalizedEnv
                                ) {
                                    $row['review_reason'] = 'refund_external_snapshot_mismatch';
                                } elseif (!$this->nativeTransactionMatchesSnapshot($snapshot, $mapping, $refund)) {
                                    $row['review_reason'] = 'refund_external_native_tx_mismatch';
                                } else {
                                    $this->assertOriginalPaid($snapshot);
                                    $draft = $this->buildFullDraft($snapshot);
                                    $note = 'Full refund from Paymos Dashboard completed (withdrawal ' . $refund->withdrawalId() . ').';
                                    $res = $this->nativeCall('refund_invoice_full', [
                                        'invoice_id' => (int) $paymentKey,
                                        'operation_id' => 'external_' . $refund->withdrawalId(),
                                        'withdrawal_id' => $refund->withdrawalId(),
                                        'paymos_invoice_id' => $refund->invoiceId(),
                                        'original_transaction_id' => (string) ($draft['original_transaction_id'] ?? ''),
                                        'amount_decimal' => $draft['amount_decimal'],
                                        'amount_minor' => $draft['amount_minor'],
                                        'currency' => $draft['currency'],
                                        'client_id' => $draft['client_id'],
                                        'note' => $note,
                                    ]);
                                    $row['note_id'] = (string) ($res['native_id'] ?? ('paymos_refund_' . $refund->withdrawalId()));
                                    $row['review_reason'] = null;
                                }
                            } catch (\Throwable $e) {
                                $row['review_reason'] = 'refund_unbound_full_projection_review';
                            }
                        }
                    }
                }
            }

            $this->store->saveExternalObservation($refund->withdrawalId(), $paymentKey, $refund->invoiceId(), $row);
        });
    }

    /**
     * Sweep Paymos RefundDiscovery pages to detect refunds created outside FOSSBilling.
     */
    public function discoverExternal(?string $onlyEnvironment = null): int
    {
        $environments = $onlyEnvironment !== null ? [$onlyEnvironment] : ['sandbox', 'live'];
        $checked = 0;

        foreach ($environments as $environment) {
            try {
                $refundConfig = $this->credentialStore->refundConfig($environment);
                if ($refundConfig['project_id'] === '') {
                    continue;
                }
                $cursorKey = 'external_refund_cursor_' . $environment . '_' . substr(hash('sha256', $refundConfig['project_id']), 0, 16);
                $cursor = $this->credentialStore->getMetadata($cursorKey);

                $result = RefundDiscovery::page(
                    $this->client($environment),
                    $environment,
                    is_string($cursor) && $cursor !== '' ? $cursor : null,
                    function (array $signal, string $env): bool {
                        $intent = $this->store->findByWithdrawalId((string) $signal['withdrawal_id'])
                            ?? $this->store->findByExternalId((string) $signal['external_order_id']);
                        if ($intent !== null) {
                            return false;
                        }
                        $this->observeExternal($signal, $env);
                        return true;
                    }
                );

                $this->credentialStore->setMetadata(
                    $cursorKey,
                    isset($result['next_cursor']) && is_string($result['next_cursor']) ? $result['next_cursor'] : null
                );
                $checked += (int) ($result['checked'] ?? 0);
            } catch (\Throwable $error) {
                $this->log('error', 'Paymos external refund discovery failed: ' . $error->getMessage());
            }
        }

        return $checked;
    }

    /**
     * Build structured admin panel state for a FOSSBilling invoice, reconciling active
     * intents and running RefundDiscovery.
     *
     * @return array<string, mixed>
     */
    public function panel(int $invoiceId, string $locale = 'en'): array
    {
        ($this->authorize)();

        $paymentKey = (string) $invoiceId;
        if ($invoiceId <= 0) {
            throw new \InvalidArgumentException('Invalid FOSSBilling invoice ID.');
        }

        $snapshot = null;
        try {
            $snapshot = $this->nativeCall('snapshot', ['invoice_id' => $invoiceId]);
        } catch (\Throwable $e) {
            $snapshot = null;
        }

        $environment = is_array($snapshot) && isset($snapshot['mapping']['environment'])
            ? (string) $snapshot['mapping']['environment']
            : '';

        if ($environment !== '' && $this->isPanelDiscoveryDue($environment)) {
            $this->discoverExternal($environment);
        }

        return $this->store->withPaymentLock($paymentKey, function () use ($invoiceId, $paymentKey, $locale, $snapshot): array {
            foreach ($this->store->forPayment($paymentKey) as $existing) {
                if (!in_array($existing->cashState(), [RefundStates::COMPLETED, RefundStates::FAILED, RefundStates::CANCELLED], true)
                    || ($existing->cashState() === RefundStates::COMPLETED && $existing->projectionState() !== RefundStates::PROJECTION_APPLIED)
                ) {
                    try {
                        $this->reconcile($existing->operationId());
                    } catch (\Throwable $e) {
                        // Surface current persisted state even if Paymos is temporarily unreachable.
                    }
                }
            }

            // Reload snapshot after any reconciliation/discovery projection.
            try {
                $snapshot = $this->nativeCall('snapshot', ['invoice_id' => $invoiceId]);
            } catch (\Throwable $e) {
                // Keep prior snapshot.
            }

            $tokens = [
                RefundStates::FULL => RefundIntentStore::uuid(),
                RefundStates::OVERPAYMENT => RefundIntentStore::uuid(),
            ];
            $hasCompletedFull = false;
            $hasCompletedOverpayment = false;
            $hasBlocking = false;
            $intentViews = [];

            foreach ($this->store->forPayment($paymentKey) as $intent) {
                if ($this->store->blocksNewIntent($intent)) {
                    $hasBlocking = true;
                    $tokens[$intent->mode()] = (string) $intent->toArray()['request_token'];
                }
                if ($intent->mode() === RefundStates::FULL && $intent->cashState() === RefundStates::COMPLETED) {
                    $hasCompletedFull = true;
                }
                if ($intent->mode() === RefundStates::OVERPAYMENT && $intent->cashState() === RefundStates::COMPLETED) {
                    $hasCompletedOverpayment = true;
                }

                $obs = $intent->observation();
                $reason = $intent->toArray()['review_reason'];
                $intentViews[] = [
                    'operation_id' => $intent->operationId(),
                    'withdrawal_id' => $intent->withdrawalId(),
                    'mode' => $intent->mode(),
                    'cash_state' => $intent->cashState(),
                    'projection_state' => $intent->projectionState(),
                    'review_reason' => $reason,
                    'status_text' => RefundCopy::state($intent->cashState(), $intent->mode(), $intent->projectionState(), $reason, $locale),
                    'amount' => $obs !== null ? $obs->principalDecimal() : null,
                    'asset' => $obs !== null ? $obs->currency() . '/' . $obs->network() : null,
                ];
            }

            $mapping = is_array($snapshot) && isset($snapshot['mapping']) && is_array($snapshot['mapping']) ? $snapshot['mapping'] : [];
            $invoice = is_array($snapshot) && isset($snapshot['invoice']) && is_array($snapshot['invoice']) ? $snapshot['invoice'] : [];
            $activePaymosInvoiceId = trim((string) ($mapping['paymos_invoice_id'] ?? ''));

            $externalViews = [];
            foreach ($this->store->externalObservationsForPayment($paymentKey) as $row) {
                $obs = $row['observation'];
                $obsInvoiceId = trim((string) ($obs['invoice_id'] ?? ''));
                $isForeignCrossEnvBlocked = $activePaymosInvoiceId !== ''
                    && $obsInvoiceId !== ''
                    && $obsInvoiceId !== $activePaymosInvoiceId
                    && in_array($row['review_reason'] ?? null, ['refund_external_environment_mismatch', 'refund_external_cross_environment_paid_snapshot'], true);
                if (!$isForeignCrossEnvBlocked) {
                    if (($obs['mode'] ?? '') === RefundStates::FULL && ($obs['status'] ?? '') === 'completed') {
                        $hasCompletedFull = true;
                    }
                    if (($obs['mode'] ?? '') === RefundStates::OVERPAYMENT && ($obs['status'] ?? '') === 'completed') {
                        $hasCompletedOverpayment = true;
                    }
                    if (($row['review_reason'] ?? null) !== null) {
                        $hasBlocking = true;
                    }
                }
                $externalViews[] = [
                    'withdrawal_id' => $obs['withdrawal_id'],
                    'mode' => $obs['mode'],
                    'status' => $obs['status'],
                    'amount' => $obs['amount'],
                    'asset' => $obs['currency'] . '/' . $obs['network'],
                    'review_reason' => $row['review_reason'],
                    'note_id' => $row['note_id'],
                ];
            }
            $env = (string) ($mapping['environment'] ?? '');
            $refundsCapable = false;
            if (in_array($env, ['sandbox', 'live'], true)) {
                try {
                    $cfg = $this->credentialStore->refundConfig($env);
                    $refundsCapable = in_array('invoice_refunds_v1', $cfg['capabilities'], true)
                        && $cfg['refund_contract_version'] === 1
                        && $cfg['project_id'] === ($mapping['project_id'] ?? '');
                } catch (\Throwable $e) {
                    $refundsCapable = false;
                }
            }

            $invoiceStatus = strtolower(trim((string) ($invoice['status'] ?? '')));
            $mappingStatus = strtolower(trim((string) ($mapping['final_status'] ?? $mapping['status'] ?? '')));
            $isPaid = $invoiceStatus === 'paid' && in_array($mappingStatus, ['paid', 'paid_over'], true);

            $canFull = $isPaid && $refundsCapable && !$hasBlocking && !$hasCompletedFull;
            $canOverpayment = $canFull && $mappingStatus === 'paid_over' && !$hasCompletedOverpayment;

            return [
                'invoice_id' => $invoiceId,
                'environment' => $env,
                'paymos_invoice_id' => (string) ($mapping['paymos_invoice_id'] ?? ''),
                'invoice_status' => $invoiceStatus,
                'mapping_status' => $mappingStatus,
                'amount' => (string) ($invoice['total'] ?? ($mapping['amount'] ?? '')),
                'currency' => strtoupper((string) ($invoice['currency'] ?? ($mapping['currency'] ?? ''))),
                'refunds_capable' => $refundsCapable,
                'can_refund_full' => $canFull,
                'can_refund_overpayment' => $canOverpayment,
                'tokens' => $tokens,
                'intents' => $intentViews,
                'external_refunds' => $externalViews,
                'copy' => RefundCopy::labels($locale),
            ];
        });
    }

    /**
     * Cron pass: reconcile due refund intents + run RefundDiscovery.
     */
    public function run(?int $now = null): void
    {
        $timestamp = $now ?? $this->now();
        $cursor = $this->credentialStore->getMetadata('refund_cursor');
        $page = $this->store->listDue(
            new \DateTimeImmutable('@' . $timestamp),
            100,
            is_string($cursor) && $cursor !== '' ? $cursor : null
        );

        foreach ($page->items() as $intent) {
            try {
                if ($intent->cashState() === RefundStates::NOT_SUBMITTED
                    && $intent->projectionState() !== RefundStates::NATIVE_REVIEW
                ) {
                    $this->coordinator($intent)->submit($intent->operationId());
                }
                $this->reconcile($intent->operationId());
            } catch (\Throwable $error) {
                $this->log('error', 'Refund reconciliation failed: ' . $error->getMessage(), [
                    'operation_id' => $intent->operationId(),
                ]);
            } finally {
                try {
                    $this->store->withPaymentLock($intent->paymentKey(), function () use ($intent, $timestamp): void {
                        $this->store->defer($intent->operationId(), $timestamp);
                    });
                } catch (\Throwable $error) {
                    $this->log('error', 'Refund defer failed: ' . $error->getMessage(), [
                        'operation_id' => $intent->operationId(),
                    ]);
                }
            }
        }

        $this->credentialStore->setMetadata('refund_cursor', $page->nextCursor());
        $this->discoverExternal();
    }

    /**
     * Adapter entry point for FOSSBilling 2.0 Payment_Adapter_Paymos::refundPayment().
     * NEVER allows premature debit while refund is pending/processing/unknown.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function refundPaymentForAdapter(array $input, string $locale = 'en'): array
    {
        $input['mode'] = RefundStates::FULL;
        if (!isset($input['request_token']) || !is_string($input['request_token']) || trim($input['request_token']) === '') {
            $reusedToken = null;
            $rawInvoiceId = $input['invoice_id'] ?? $input['payment_key'] ?? 0;
            if (is_numeric($rawInvoiceId) && (int) $rawInvoiceId > 0) {
                $paymentKey = (string) (int) $rawInvoiceId;
                foreach ($this->store->forPayment($paymentKey) as $existing) {
                    if ($existing->mode() === RefundStates::FULL && $this->store->blocksNewIntent($existing)) {
                        $tokenCandidate = (string) ($existing->toArray()['request_token'] ?? '');
                        if ($tokenCandidate !== '') {
                            $reusedToken = $tokenCandidate;
                            break;
                        }
                    }
                }
            }
            $input['request_token'] = $reusedToken ?? RefundIntentStore::uuid();
        }

        $intent = $this->submit($input);

        if ($intent->cashState() === RefundStates::COMPLETED
            && $intent->projectionState() === RefundStates::PROJECTION_APPLIED
        ) {
            return [
                'status' => 'completed',
                'refund_id' => $intent->withdrawalId(),
                'withdrawal_id' => $intent->withdrawalId(),
                'operation_id' => $intent->operationId(),
                'cash_state' => $intent->cashState(),
                'projection_state' => $intent->projectionState(),
            ];
        }

        if (in_array($intent->cashState(), [RefundStates::FAILED, RefundStates::CANCELLED, RefundStates::REVIEW], true)) {
            $reason = $intent->toArray()['review_reason'] ?? $intent->cashState();
            throw new \RuntimeException(Translation::text('refund_native_failed', $locale) . ' (' . $reason . ')');
        }

        // Async refund still pending/processing/unknown: abort native immediate debit!
        throw new \RuntimeException(
            Translation::text('refund_native_in_progress', $locale) . ' [' . $intent->operationId() . ']'
        );
    }

    /**
     * Adapter entry point for FOSSBilling 2.0 Payment_Adapter_Paymos::listRefundsForTransaction().
     *
     * @return array<int, array<string, mixed>>
     */
    public function listRefundsForTransaction(string $transactionId, ?string $currency = null): array
    {
        $trimmed = trim($transactionId);
        if ($trimmed === '') {
            return [];
        }

        $snapshot = $this->snapshotStore->findByTransactionId($trimmed)
            ?? $this->snapshotStore->findByPaymosInvoiceId($trimmed);
        if ($snapshot === null || !is_numeric($snapshot['platform_ref'] ?? null)) {
            return [];
        }

        $invoiceId = (int) $snapshot['platform_ref'];
        $paymentKey = (string) $invoiceId;
        $fallbackCurrency = ($currency !== null && trim($currency) !== '')
            ? strtoupper(trim($currency))
            : strtoupper((string) ($snapshot['currency'] ?? ''));
        $items = [];

        foreach ($this->store->forPayment($paymentKey) as $intent) {
            $obs = $intent->observation();
            $draft = $intent->fullDraft();
            $withdrawalId = $intent->withdrawalId();
            $refundId = ($withdrawalId !== null && $withdrawalId !== '') ? $withdrawalId : $intent->operationId();
            $itemAmount = is_array($draft) && isset($draft['amount_decimal']) && is_numeric($draft['amount_decimal'])
                ? (float) $draft['amount_decimal']
                : ($obs !== null && is_numeric($obs->principalDecimal()) ? (float) $obs->principalDecimal() : null);
            $itemCurrency = is_array($draft) && isset($draft['currency']) && is_string($draft['currency']) && $draft['currency'] !== ''
                ? strtoupper($draft['currency'])
                : ($fallbackCurrency !== '' ? $fallbackCurrency : ($obs !== null ? $obs->currency() : null));

            $items[] = [
                'id' => $refundId,
                'invoice_id' => $invoiceId,
                'amount' => $itemAmount,
                'currency' => $itemCurrency,
                'status' => $intent->cashState(),
                'lines' => [],
                'source' => 'plugin',
                'operation_id' => $intent->operationId(),
                'withdrawal_id' => $withdrawalId,
                'mode' => $intent->mode(),
                'cash_state' => $intent->cashState(),
                'projection_state' => $intent->projectionState(),
                'crypto_amount' => $obs !== null ? $obs->principalDecimal() : null,
                'crypto_currency' => $obs !== null ? $obs->currency() : null,
                'network' => $obs !== null ? $obs->network() : null,
                'review_reason' => $intent->toArray()['review_reason'],
            ];
        }

        foreach ($this->store->externalObservationsForPayment($paymentKey) as $row) {
            $obs = $row['observation'];
            $isFull = ($obs['mode'] ?? '') === RefundStates::FULL;
            $itemAmount = $isFull && isset($snapshot['amount']) && is_numeric($snapshot['amount'])
                ? (float) $snapshot['amount']
                : (isset($obs['amount']) && is_numeric($obs['amount']) ? (float) $obs['amount'] : null);
            $itemCurrency = $isFull && $fallbackCurrency !== ''
                ? $fallbackCurrency
                : ($obs['currency'] ?? ($fallbackCurrency !== '' ? $fallbackCurrency : null));

            $items[] = [
                'id' => (string) $obs['withdrawal_id'],
                'invoice_id' => $invoiceId,
                'amount' => $itemAmount,
                'currency' => $itemCurrency,
                'status' => (string) $obs['status'],
                'lines' => [],
                'source' => 'external',
                'operation_id' => null,
                'withdrawal_id' => $obs['withdrawal_id'],
                'mode' => $obs['mode'],
                'cash_state' => $obs['status'],
                'projection_state' => $row['note_id'] !== null ? RefundStates::PROJECTION_APPLIED : RefundStates::PROJECTION_PENDING,
                'crypto_amount' => $obs['amount'],
                'crypto_currency' => $obs['currency'],
                'network' => $obs['network'],
                'review_reason' => $row['review_reason'],
            ];
        }

        return $items;
    }

    /**
     * Create the production FOSSBilling native handler bridging RefundAdapter to
     * FOSSBilling 2.0 Invoice\Service::refundInvoice(..., external_reversal) and 0.7 fallback.
     *
     * @param mixed $di
     * @param callable(): int|null $clock
     * @param callable(string, string, array<string, mixed>): void|null $logger
     * @return callable(string, array<string, mixed>): array<string, mixed>
     */
    public static function createFossBillingNativeHandler(
        $di,
        CredentialStore $credentialStore,
        SnapshotStore $snapshotStore,
        ?callable $clock = null,
        ?callable $logger = null
    ): callable {
        $callbacks = CallbackProcessor::createFossBillingCallbacks($di, null, null, $clock, $logger);

        return static function (string $command, array $input) use ($di, $credentialStore, $snapshotStore, $callbacks): array {
            if ($command === 'snapshot') {
                $invoiceId = (int) ($input['invoice_id'] ?? 0);
                $invoice = ($callbacks['loadInvoice'])($invoiceId);
                $requestedPaymosInvoiceId = isset($input['paymos_invoice_id']) && is_string($input['paymos_invoice_id'])
                    ? trim($input['paymos_invoice_id'])
                    : '';
                $requestedEnvironment = isset($input['environment']) && is_string($input['environment'])
                    ? EnvironmentGuard::normalize($input['environment'])
                    : '';

                if ($requestedPaymosInvoiceId !== '' || $requestedEnvironment !== '') {
                    $mapping = null;
                    if ($requestedPaymosInvoiceId !== '') {
                        $candidate = $snapshotStore->findByPaymosInvoiceId($requestedPaymosInvoiceId);
                        if (is_array($candidate)
                            && (string) ($candidate['platform_ref'] ?? '') === (string) $invoiceId
                            && ($requestedEnvironment === '' || EnvironmentGuard::normalize($candidate['environment'] ?? '') === $requestedEnvironment)
                        ) {
                            $mapping = $candidate;
                        }
                    }
                    if ($mapping === null) {
                        foreach ($snapshotStore->findAllPaidByPlatformRef((string) $invoiceId) as $candidate) {
                            if (($requestedPaymosInvoiceId === '' || (string) ($candidate['paymos_invoice_id'] ?? '') === $requestedPaymosInvoiceId)
                                && ($requestedEnvironment === '' || EnvironmentGuard::normalize($candidate['environment'] ?? '') === $requestedEnvironment)
                            ) {
                                $mapping = $candidate;
                                break;
                            }
                        }
                    }
                } else {
                    $mapping = $snapshotStore->findPaidByPlatformRef((string) $invoiceId)
                        ?? $snapshotStore->findLatestByPlatformRef((string) $invoiceId);
                }

                if (!is_array($invoice) || !is_array($mapping)) {
                    throw new \RuntimeException('refund_payment_mapping_missing');
                }
                return [
                    'invoice' => [
                        'id' => $invoiceId,
                        'status' => (string) ($invoice['status'] ?? ($invoice['paid'] ? 'paid' : 'unpaid')),
                        'total' => (string) ($invoice['amount'] ?? ''),
                        'currency' => strtoupper((string) ($invoice['currency'] ?? '')),
                        'client_id' => (string) ($invoice['client_id'] ?? ''),
                        'transaction_ids' => self::extractNativeTransactionIds($di, $invoiceId, $invoice),
                        'raw' => $invoice['raw'] ?? null,
                    ],
                    'mapping' => $mapping,
                ];
            }

            if ($command === 'marker') {
                $invoiceId = (int) ($input['invoice_id'] ?? 0);
                $mode = (string) ($input['mode'] ?? RefundStates::FULL);
                $withdrawalId = (string) ($input['withdrawal_id'] ?? '');
                $operationId = (string) ($input['operation_id'] ?? '');
                $key = 'refund_marker_' . $invoiceId . '_' . $mode . '_' . ($withdrawalId !== '' ? $withdrawalId : $operationId);
                $raw = $credentialStore->getMetadata($key);
                if (!is_string($raw) || $raw === '') {
                    return ['found' => false];
                }
                $decoded = json_decode($raw, true);
                return is_array($decoded) ? array_merge(['found' => true], $decoded) : ['found' => false];
            }

            if ($command === 'refund_invoice_full') {
                $invoiceId = (int) ($input['invoice_id'] ?? 0);
                $withdrawalId = (string) ($input['withdrawal_id'] ?? '');
                $operationId = (string) ($input['operation_id'] ?? '');
                $note = (string) ($input['note'] ?? '');
                $amountDecimal = (string) ($input['amount_decimal'] ?? '');
                $amountMinor = (string) ($input['amount_minor'] ?? '');
                $currency = strtoupper((string) ($input['currency'] ?? ''));

                $nativeId = 'paymos_refund_' . $withdrawalId;
                $modService = self::readDiKey($di, 'mod_service');
                $em = self::readDiKey($di, 'em');
                $db = self::readDiKey($di, 'db');
                $invoiceModel = null;
                $loadedViaDoctrine = false;

                if (is_object($em) && method_exists($em, 'find')) {
                    try {
                        $invoiceModel = $em->find(self::DOCTRINE_INVOICE_ENTITY, $invoiceId);
                        if (is_object($invoiceModel)) {
                            $loadedViaDoctrine = true;
                        }
                    } catch (\Throwable $e) {
                        $invoiceModel = null;
                    }
                }
                if (!is_object($invoiceModel) && is_object($db) && method_exists($db, 'getExistingModelById')) {
                    try {
                        $invoiceModel = $db->getExistingModelById('Invoice', $invoiceId);
                    } catch (\Throwable $e) {
                        $invoiceModel = null;
                    }
                }

                $projectedVia20 = false;
                $nativeRefundRecorded = false;
                if (is_callable($modService) && is_object($invoiceModel)) {
                    $invoiceService = $modService('invoice');
                    if (is_object($invoiceService) && method_exists($invoiceService, 'refundInvoice')) {
                        $ref = new \ReflectionMethod($invoiceService, 'refundInvoice');
                        if ($ref->getNumberOfParameters() < 4 && self::acceptsFirstArgument($ref, $invoiceModel)) {
                            // FOSSBilling 0.8.x refundInvoice($invoice, $note): writes the credit note or
                            // negative invoice per invoice_refund_logic and reverses income. It never
                            // calls a gateway, so the cash already returned by Paymos is not sent twice.
                            $invoiceService->refundInvoice($invoiceModel, $note);
                            $nativeRefundRecorded = true;
                        }
                        if ($ref->getNumberOfParameters() >= 4) {
                            // FOSSBilling 2.0 native external_reversal projection (no second gateway call).
                            $gatewayId = self::resolveGatewayId($di, $invoiceModel);
                            $paymentId = isset($input['original_transaction_id']) && is_scalar($input['original_transaction_id']) && trim((string) $input['original_transaction_id']) !== ''
                                ? trim((string) $input['original_transaction_id'])
                                : '';
                            if ($paymentId === '') {
                                $snap = $snapshotStore->findPaidByPlatformRef((string) $invoiceId)
                                    ?? $snapshotStore->findLatestByPlatformRef((string) $invoiceId);
                                if (is_array($snap)) {
                                    $paymentId = trim((string) ($snap['transaction_id'] ?? ''));
                                    if ($paymentId === '') {
                                        $paymentId = trim((string) ($snap['paymos_invoice_id'] ?? ''));
                                    }
                                }
                            }
                            if ($paymentId === '') {
                                $paymentId = isset($input['paymos_invoice_id']) && is_scalar($input['paymos_invoice_id']) && trim((string) $input['paymos_invoice_id']) !== ''
                                    ? trim((string) $input['paymos_invoice_id'])
                                    : $withdrawalId;
                            }

                            $invoiceService->refundInvoice($invoiceModel, $note, null, [
                                'gateway_returned' => true,
                                'gateway_refund' => false,
                                'external_reversal' => [
                                    'gateway_id' => $gatewayId,
                                    'reversal_id' => $nativeId,
                                    'payment_id' => $paymentId,
                                    'amount' => (float) $amountDecimal,
                                ],
                            ]);
                            $projectedVia20 = true;
                        }
                    }
                }

                if (!$projectedVia20) {
                    // FOSSBilling 0.7/0.8 fallback: mark invoice refunded/note safely without crediting wallet twice.
                    if (is_object($invoiceModel)) {
                        if (method_exists($invoiceModel, 'setStatus')) {
                            $invoiceModel->setStatus('refunded');
                        } elseif (property_exists($invoiceModel, 'status') || isset($invoiceModel->status)) {
                            $invoiceModel->status = 'refunded';
                        }
                        if ($loadedViaDoctrine && is_object($em) && method_exists($em, 'flush')) {
                            $em->flush();
                        } elseif (is_object($db) && method_exists($db, 'store')) {
                            $db->store($invoiceModel);
                        } elseif (is_object($em) && method_exists($em, 'flush')) {
                            $em->flush();
                        }
                    }
                    ($callbacks['addNote'])($invoiceId, $note);
                }

                $markerPayload = [
                    'native_id' => $nativeId,
                    'invoice_id' => (string) $invoiceId,
                    'withdrawal_id' => $withdrawalId,
                    'operation_id' => $operationId,
                    'amount_decimal' => $amountDecimal,
                    'amount_minor' => $amountMinor,
                    'currency' => $currency,
                    'mode' => RefundStates::FULL,
                    'via' => $projectedVia20
                        ? 'fossbilling_2_external_reversal'
                        : ($nativeRefundRecorded ? 'fossbilling_08_refund_invoice' : 'fossbilling_07_fallback'),
                ];
                $encoded = json_encode($markerPayload, JSON_UNESCAPED_SLASHES);
                if (is_string($encoded)) {
                    $credentialStore->setMetadata('refund_marker_' . $invoiceId . '_full_' . $withdrawalId, $encoded);
                }

                return $markerPayload;
            }

            if ($command === 'record_overpayment_note') {
                $invoiceId = (int) ($input['invoice_id'] ?? 0);
                $withdrawalId = (string) ($input['withdrawal_id'] ?? '');
                $operationId = (string) ($input['operation_id'] ?? '');
                $amount = (string) ($input['amount'] ?? '');
                $asset = (string) ($input['asset'] ?? '');
                $note = (string) ($input['note'] ?? '');

                ($callbacks['addNote'])($invoiceId, $note);

                $nativeId = 'paymos_overpayment_' . $withdrawalId;
                $markerPayload = [
                    'native_id' => $nativeId,
                    'invoice_id' => (string) $invoiceId,
                    'withdrawal_id' => $withdrawalId,
                    'operation_id' => $operationId,
                    'amount' => $amount,
                    'asset' => $asset,
                    'mode' => RefundStates::OVERPAYMENT,
                ];
                $encoded = json_encode($markerPayload, JSON_UNESCAPED_SLASHES);
                if (is_string($encoded)) {
                    $credentialStore->setMetadata('refund_marker_' . $invoiceId . '_overpayment_' . $withdrawalId, $encoded);
                }

                return $markerPayload;
            }

            throw new \RuntimeException('Unsupported native refund command: ' . $command);
        };
    }

    private function activeEnvironment(): string
    {
        if ($this->config !== null) {
            return $this->config->environment();
        }

        $settings = $this->credentialStore->loadSettings();
        return (string) ($settings['mode'] ?? 'sandbox');
    }

    private function hasOppositeEnvironmentPaidSnapshot(string $paymentKey, string $normalizedEnvironment): bool
    {
        foreach ($this->snapshotStore->findAllPaidByPlatformRef($paymentKey) as $paidRow) {
            $paidEnv = EnvironmentGuard::normalize($paidRow['environment'] ?? '');
            if ($paidEnv !== '' && $paidEnv !== $normalizedEnvironment) {
                return true;
            }
        }

        return false;
    }

    /**
     * Contract 3 condition 4: when the native invoice/transaction carries a transaction ID,
     * verify it matches the refund's bound snapshot (tx_hash or paymos_invoice_id).
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $mapping
     */
    private function nativeTransactionMatchesSnapshot(array $snapshot, array $mapping, VerifiedRefund $refund): bool
    {
        $nativeTxIds = [];
        $invoice = is_array($snapshot['invoice'] ?? null) ? $snapshot['invoice'] : [];
        foreach (['transaction_id', 'txn_id'] as $key) {
            if (isset($invoice[$key]) && is_scalar($invoice[$key]) && trim((string) $invoice[$key]) !== '') {
                $nativeTxIds[] = trim((string) $invoice[$key]);
            }
        }
        if (isset($invoice['transaction_ids']) && is_array($invoice['transaction_ids'])) {
            foreach ($invoice['transaction_ids'] as $id) {
                if (is_scalar($id) && trim((string) $id) !== '') {
                    $nativeTxIds[] = trim((string) $id);
                }
            }
        }
        if (isset($snapshot['transaction']) && is_object($snapshot['transaction'])) {
            $txObj = $snapshot['transaction'];
            foreach (['txn_id', 'transaction_id'] as $prop) {
                if (isset($txObj->{$prop}) && is_scalar($txObj->{$prop}) && trim((string) $txObj->{$prop}) !== '') {
                    $nativeTxIds[] = trim((string) $txObj->{$prop});
                }
            }
            if (method_exists($txObj, 'getTxnId')) {
                $val = $txObj->getTxnId();
                if (is_scalar($val) && trim((string) $val) !== '') {
                    $nativeTxIds[] = trim((string) $val);
                }
            }
        }

        $nativeTxIds = array_values(array_unique($nativeTxIds));
        if (count($nativeTxIds) === 0) {
            return true;
        }

        $expected = [];
        foreach ([
            $mapping['transaction_id'] ?? '',
            $mapping['paymos_invoice_id'] ?? '',
            $refund->invoiceId(),
        ] as $candidate) {
            if (is_scalar($candidate) && trim((string) $candidate) !== '') {
                $expected[] = trim((string) $candidate);
            }
        }
        $expected = array_values(array_unique($expected));
        if (count($expected) === 0) {
            return false;
        }

        foreach ($nativeTxIds as $actual) {
            if (in_array($actual, $expected, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Collect native FOSSBilling transaction IDs attached to the invoice (when available).
     *
     * @param mixed $di
     * @param array<string, mixed> $invoice
     * @return array<int, string>
     */
    private static function extractNativeTransactionIds($di, int $invoiceId, array $invoice): array
    {
        $ids = [];
        $push = static function ($val) use (&$ids): void {
            if (is_scalar($val) && trim((string) $val) !== '') {
                $ids[] = trim((string) $val);
            }
        };

        $raw = $invoice['raw'] ?? null;
        if (is_object($raw)) {
            foreach (['getTxnId', 'getTransactionId'] as $method) {
                if (method_exists($raw, $method)) {
                    try {
                        $push($raw->{$method}());
                    } catch (\Throwable $e) {
                        // Ignore.
                    }
                }
            }
            foreach (['txn_id', 'transaction_id'] as $prop) {
                if (isset($raw->{$prop})) {
                    $push($raw->{$prop});
                }
            }
            if (method_exists($raw, 'getTransactions')) {
                try {
                    $txs = $raw->getTransactions();
                    if (is_iterable($txs)) {
                        foreach ($txs as $tx) {
                            if (is_object($tx)) {
                                if (method_exists($tx, 'getTxnId')) {
                                    $push($tx->getTxnId());
                                } elseif (isset($tx->txn_id)) {
                                    $push($tx->txn_id);
                                }
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    // Ignore.
                }
            }
        } elseif (is_array($raw)) {
            $push($raw['txn_id'] ?? null);
            $push($raw['transaction_id'] ?? null);
        }

        $db = self::readDiKey($di, 'db');
        if (is_object($db) && method_exists($db, 'findAll')) {
            try {
                $rows = $db->findAll('Transaction', 'invoice_id = :invoice_id', [':invoice_id' => $invoiceId]);
                if (is_iterable($rows)) {
                    foreach ($rows as $tx) {
                        if (is_object($tx) && isset($tx->txn_id)) {
                            $push($tx->txn_id);
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Ignore in minimal mocks.
            }
        }

        $em = self::readDiKey($di, 'em');
        if (is_object($em) && method_exists($em, 'getConnection')) {
            try {
                $conn = $em->getConnection();
                $fetched = null;
                if (is_object($conn) && method_exists($conn, 'fetchFirstColumn')) {
                    $fetched = $conn->fetchFirstColumn('SELECT txn_id FROM transaction WHERE invoice_id = ?', [$invoiceId]);
                } elseif (is_object($conn) && method_exists($conn, 'executeQuery')) {
                    $res = $conn->executeQuery('SELECT txn_id FROM transaction WHERE invoice_id = ?', [$invoiceId]);
                    if (is_object($res) && method_exists($res, 'fetchFirstColumn')) {
                        $fetched = $res->fetchFirstColumn();
                    }
                } elseif ($conn instanceof \PDO || (is_object($conn) && method_exists($conn, 'getNativeConnection'))) {
                    $pdo = $conn instanceof \PDO ? $conn : $conn->getNativeConnection();
                    if ($pdo instanceof \PDO) {
                        $stmt = $pdo->prepare('SELECT txn_id FROM transaction WHERE invoice_id = ?');
                        $stmt->execute([$invoiceId]);
                        $fetched = $stmt->fetchAll(\PDO::FETCH_COLUMN);
                    }
                }
                if (is_array($fetched)) {
                    foreach ($fetched as $val) {
                        $push($val);
                    }
                }
            } catch (\Throwable $e) {
                // Ignore in minimal mocks.
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $draft
     */
    private function assertRequestMatchesDraft(array $input, ?array $draft): void
    {
        if ($draft === null) {
            if (array_key_exists('amount', $input) || array_key_exists('currency', $input)) {
                throw new \RuntimeException('refund_cash_only_input');
            }
            return;
        }

        if (array_key_exists('amount', $input)) {
            $raw = $input['amount'];
            if (!is_scalar($raw) || !AmountGuard::amountsEqual((string) $raw, (string) $draft['amount_decimal'])) {
                throw new \RuntimeException('refund_partial_or_changed_payment');
            }
        }
        if (array_key_exists('currency', $input)) {
            $raw = $input['currency'];
            if (!is_string($raw) || strtoupper(trim($raw)) !== $draft['currency']) {
                throw new \RuntimeException('refund_partial_or_changed_payment');
            }
        }
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function assertMapping(array $snapshot, RefundIntent $intent): void
    {
        $mapping = $snapshot['mapping'] ?? [];
        $invoice = $snapshot['invoice'] ?? [];
        $config = $this->credentialStore->refundConfig($intent->environment());

        if ((string) ($invoice['id'] ?? '') !== $intent->paymentKey()
            || ($mapping['paymos_invoice_id'] ?? '') !== $intent->invoiceId()
            || ($mapping['project_id'] ?? '') !== $intent->projectId()
            || ($config['project_id'] ?? '') !== $intent->projectId()
            || ($mapping['environment'] ?? '') !== $intent->environment()
            || empty($mapping['external_order_id'])
        ) {
            throw new \RuntimeException('refund_payment_mapping_conflict');
        }
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function assertOriginalPaid(array $snapshot): void
    {
        $invoice = $snapshot['invoice'] ?? [];
        $mapping = $snapshot['mapping'] ?? [];
        $invoiceStatus = strtolower(trim((string) ($invoice['status'] ?? '')));
        $mappingStatus = strtolower(trim((string) ($mapping['final_status'] ?? $mapping['status'] ?? '')));

        if ($invoiceStatus !== 'paid'
            || !in_array($mappingStatus, ['paid', 'paid_over'], true)
            || !isset($invoice['total'], $invoice['currency'], $mapping['amount'], $mapping['currency'])
            || !AmountGuard::amountsEqual((string) $invoice['total'], (string) $mapping['amount'])
            || strtoupper(trim((string) $invoice['currency'])) !== strtoupper(trim((string) $mapping['currency']))
        ) {
            throw new \RuntimeException('refund_original_full_paid_required');
        }
    }

    /**
     * ISO 4217 minor-unit decimal precision (0 for JPY/KRW/VND/etc., 3 for KWD/BHD/JOD/OMR/TND/etc., default 2).
     */
    public static function currencyMinorUnits(string $currency): int
    {
        $code = strtoupper(trim($currency));
        if (isset(self::ZERO_DECIMAL_CURRENCIES[$code])) {
            return 0;
        }
        if (isset(self::THREE_DECIMAL_CURRENCIES[$code])) {
            return 3;
        }

        return 2;
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function buildFullDraft(array $snapshot): array
    {
        $invoice = $snapshot['invoice'] ?? [];
        $mapping = $snapshot['mapping'] ?? [];
        $total = AmountGuard::normalizeDecimal((string) ($invoice['total'] ?? ''));
        $currency = strtoupper(trim((string) ($invoice['currency'] ?? '')));

        if ($total === null || $total === '0' || $currency === '') {
            throw new \RuntimeException('refund_native_precision_invalid');
        }

        $exponent = self::currencyMinorUnits($currency);
        $pattern = $exponent === 0
            ? '/\A[0-9]+\z/'
            : '/\A[0-9]+(?:\.[0-9]{1,' . $exponent . '})?\z/';
        if (preg_match($pattern, $total) !== 1) {
            throw new \RuntimeException('refund_native_precision_invalid');
        }

        $parts = explode('.', $total, 2);
        $frac = $exponent === 0 ? '' : str_pad($parts[1] ?? '', $exponent, '0');
        $minor = ltrim($parts[0] . $frac, '0');
        if ($minor === '' || preg_match('/\A[1-9][0-9]*\z/', $minor) !== 1) {
            throw new \RuntimeException('refund_native_precision_invalid');
        }

        return [
            'amount_decimal' => $total,
            'amount_minor' => $minor,
            'currency' => $currency,
            'client_id' => (string) ($invoice['client_id'] ?? ($mapping['client_id'] ?? '')),
            'original_transaction_id' => (string) ($mapping['transaction_id'] ?? ($mapping['paymos_invoice_id'] ?? '')),
            'send_email' => false,
        ];
    }

    private function isPanelDiscoveryDue(string $environment): bool
    {
        $key = 'panel_discovery_last_run_' . $environment;
        $now = $this->now();
        $rawLast = $this->credentialStore->getMetadata($key);
        $lastRun = is_string($rawLast) && is_numeric($rawLast) ? (int) $rawLast : 0;
        if ($lastRun > 0 && ($now - $lastRun) < self::PANEL_DISCOVERY_THROTTLE_SECONDS) {
            return false;
        }

        $this->credentialStore->setMetadata($key, (string) $now);
        return true;
    }

    /**
     * Resolve integer PayGateway ID for FOSSBilling 2.0 `external_reversal.gateway_id`.
     *
     * @param mixed $di
     */
    private static function resolveGatewayId($di, object $invoiceModel): int
    {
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

        $em = self::readDiKey($di, 'em');
        if (is_object($em)) {
            if (method_exists($em, 'getRepository') && class_exists(self::DOCTRINE_PAY_GATEWAY_ENTITY)) {
                try {
                    $gw = $em->getRepository(self::DOCTRINE_PAY_GATEWAY_ENTITY)->findOneBy(['gateway' => 'Paymos']);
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
                    $val = null;
                    if (is_object($conn) && method_exists($conn, 'fetchOne')) {
                        $val = $conn->fetchOne('SELECT id FROM pay_gateway WHERE gateway = ? LIMIT 1', ['Paymos']);
                    } elseif (is_object($conn) && method_exists($conn, 'executeQuery')) {
                        $res = $conn->executeQuery('SELECT id FROM pay_gateway WHERE gateway = ? LIMIT 1', ['Paymos']);
                        if (is_object($res) && method_exists($res, 'fetchOne')) {
                            $val = $res->fetchOne();
                        }
                    } elseif ($conn instanceof \PDO || (is_object($conn) && method_exists($conn, 'getNativeConnection'))) {
                        $pdo = $conn instanceof \PDO ? $conn : $conn->getNativeConnection();
                        if ($pdo instanceof \PDO) {
                            $stmt = $pdo->prepare('SELECT id FROM pay_gateway WHERE gateway = ? LIMIT 1');
                            $stmt->execute(['Paymos']);
                            $val = $stmt->fetchColumn();
                        }
                    }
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
                return 0;
            }
        }

        return 0;
    }

    /**
     * @param array<string, mixed> $invoice
     * @param array<string, mixed> $snapshot
     */
    private function assertApiInvoice(array $invoice, array $snapshot, RefundIntent $intent): void
    {
        $mapping = $snapshot['mapping'] ?? [];
        if (($invoice['invoice_id'] ?? '') !== $intent->invoiceId()
            || ($invoice['project_id'] ?? '') !== $intent->projectId()
            || ($invoice['is_test'] ?? null) !== ($intent->environment() === 'sandbox')
            || ($invoice['order']['external_id'] ?? '') !== ($mapping['external_order_id'] ?? '')
            || !AmountGuard::amountsEqual($invoice['order']['amount'] ?? '', $mapping['amount'] ?? '')
            || strtoupper(trim((string) ($invoice['order']['currency'] ?? ''))) !== strtoupper(trim((string) ($mapping['currency'] ?? '')))
        ) {
            throw new \RuntimeException('refund_invoice_scope_conflict');
        }
    }

    /**
     * @param array<string, mixed> $invoice
     * @return array<string, mixed>
     */
    private function invoiceSummary(array $invoice, RefundIntent $intent): array
    {
        if (array_key_exists('refund_summary', $invoice)) {
            return is_array($invoice['refund_summary']) ? $invoice['refund_summary'] : [];
        }

        $status = isset($invoice['status']) && is_string($invoice['status']) ? $invoice['status'] : '';
        $payment = isset($invoice['payment']) && is_array($invoice['payment']) ? $invoice['payment'] : [];
        $completedOverpayment = false;

        foreach ($this->store->forPayment($intent->paymentKey()) as $prior) {
            if ($prior->invoiceId() === $intent->invoiceId()
                && $prior->mode() === RefundStates::OVERPAYMENT
                && $prior->cashState() === RefundStates::COMPLETED
            ) {
                $completedOverpayment = true;
                break;
            }
        }
        if (!$completedOverpayment) {
            foreach ($this->store->externalObservationsForPayment($intent->paymentKey()) as $ext) {
                $obs = $ext['observation'];
                if ($obs['invoice_id'] === $intent->invoiceId()
                    && $obs['mode'] === RefundStates::OVERPAYMENT
                    && $obs['status'] === 'completed'
                ) {
                    $completedOverpayment = true;
                    break;
                }
            }
        }

        return [
            'can_refund_full' => in_array($status, ['paid', 'paid_over'], true),
            'can_refund_overpayment' => $status === 'paid_over' && !$completedOverpayment,
            'full_refund_amount' => null,
            'overpayment_refund_amount' => null,
            'refund_asset' => isset($payment['currency'], $payment['network'])
                ? ['currency' => $payment['currency'], 'network' => $payment['network']]
                : null,
        ];
    }

    private function coordinator(RefundIntent $intent): RefundCoordinator
    {
        $clockFn = function (): \DateTimeImmutable {
            return new \DateTimeImmutable('@' . $this->now());
        };
        return new RefundCoordinator($this->client($intent->environment()), $this->store, $this, $clockFn);
    }

    private function client(string $environment): Client
    {
        if ($this->clientFactory !== null) {
            return ($this->clientFactory)($environment);
        }

        $config = Config::fromCredentialStore($this->credentialStore, ['mode' => $environment]);
        return new Client($config->clientConfig($environment));
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function nativeCall(string $command, array $input): array
    {
        $result = ($this->native)($command, $input);
        return is_array($result) ? $result : [];
    }

    private function ambiguous(RefundIntent $intent, string $reason): NativeProjectionResult
    {
        return new NativeProjectionResult(NativeProjectionResult::AMBIGUOUS, $intent->mode(), null, null, null, null, null, $reason);
    }

    /**
     * Whether $argument fits the first parameter's declared type (a Doctrine entity is not a
     * RedBean \Model_Invoice).
     */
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
            ($this->logger)($level, Config::redactStatic($message), $context);
        }
    }

    private function now(): int
    {
        return (int) ($this->clock)();
    }
}
