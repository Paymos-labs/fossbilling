<?php

declare(strict_types=1);

namespace Box\Mod\Paymos;

require_once __DIR__ . '/src/Autoloader.php';
\PaymosFossBilling\Autoloader::register();

use PaymosFossBilling\CallbackProcessor;
use PaymosFossBilling\Config;
use PaymosFossBilling\CredentialStore;
use PaymosFossBilling\DbDriverInterface;
use PaymosFossBilling\PdoDbDriver;
use PaymosFossBilling\PdoEventStore;
use PaymosFossBilling\Reconciler;
use PaymosFossBilling\RefundAdapter;
use PaymosFossBilling\RefundIntentStore;
use PaymosFossBilling\SnapshotStore;

if (!interface_exists(__NAMESPACE__ . '\\ModuleDiInterface', false)) {
    if (interface_exists('\\FOSSBilling\\Core\\Container\\InjectionAwareInterface')) {
        class_alias('\\FOSSBilling\\Core\\Container\\InjectionAwareInterface', __NAMESPACE__ . '\\ModuleDiInterface');
    } elseif (interface_exists('\\FOSSBilling\\InjectionAwareInterface')) {
        class_alias('\\FOSSBilling\\InjectionAwareInterface', __NAMESPACE__ . '\\ModuleDiInterface');
    } else {
        interface ModuleDiInterface
        {
            /** @param mixed $di */
            public function setDi($di): void;

            public function getDi(): ?\Pimple\Container;
        }
    }
}

class Service implements ModuleDiInterface
{
    private const DOCTRINE_PAY_GATEWAY_ENTITY = 'Box\\Mod\\Invoice\\Entity\\PayGateway';
    private const REFUND_SYNC_LAST_RUN_KEY = 'refund_sync_last_run';

    /** @var mixed */
    protected $di = null;

    private ?DbDriverInterface $dbDriver = null;
    private ?CredentialStore $credentialStore = null;

    /** @var callable(string): \Paymos\Client|null */
    private $clientFactory = null;

    /** @var callable(): int|null */
    private $clock = null;

    /** @var callable(string, string, array<string, mixed>): void|null */
    private $logger = null;

    /** @param mixed $di */
    public function setDi($di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di instanceof \Pimple\Container ? $this->di : null;
    }

    public function setDbDriver(DbDriverInterface $dbDriver): void
    {
        $this->dbDriver = $dbDriver;
    }

    public function setCredentialStore(CredentialStore $credentialStore): void
    {
        $this->credentialStore = $credentialStore;
    }

    /**
     * @param callable(string): \Paymos\Client $clientFactory
     */
    public function setClientFactory(callable $clientFactory): void
    {
        $this->clientFactory = $clientFactory;
    }

    /**
     * @param callable(): int $clock
     */
    public function setClock(callable $clock): void
    {
        $this->clock = $clock;
    }

    /**
     * @param callable(string, string, array<string, mixed>): void $logger
     */
    public function setLogger(callable $logger): void
    {
        $this->logger = $logger;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getModulePermissions(): array
    {
        return [
            'manage_settings' => [
                'type' => 'bool',
                'display_name' => 'Configure Paymos connection and settings',
                'description' => 'Allows connecting Paymos and changing Sandbox/Live mode and button text.',
            ],
            'manage_refunds' => [
                'type' => 'bool',
                'display_name' => 'Manage Paymos refunds',
                'description' => 'Allows inspecting refund status and submitting full or overpayment refunds through Paymos.',
            ],
        ];
    }

    /**
     * Symfony / FOSSBilling 2.0 event subscriber map alongside FOSSBilling 0.6/0.7/0.8 Box_Event hook.
     *
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'onAfterAdminCronRun' => 'onAfterAdminCronRun',
            'Box\\Mod\\Cron\\Event\\AfterAdminCronRunEvent' => 'onCronRun',
            'FOSSBilling\\Core\\Event\\AfterAdminCronRunEvent' => 'handleAfterAdminCronRun',
        ];
    }

    public function install(): bool
    {
        $driver = $this->resolveDbDriver();
        if (!$driver->inTransaction()) {
            $this->resolveCredentialStore($driver)->ensureSchema();
            (new PdoEventStore($driver, $this->clock))->ensureSchema();
            (new SnapshotStore($driver, $this->clock))->ensureSchema();
            (new RefundIntentStore($driver, $this->clock))->ensureSchema();
        }

        return true;
    }

    public function uninstall(): bool
    {
        $driver = $this->resolveDbDriver();
        $refundStore = new RefundIntentStore($driver, $this->clock);
        $hasRefundTables = $driver->tableExists(RefundIntentStore::TABLE)
            || $driver->tableExists(RefundIntentStore::EXTERNAL_TABLE);
        if ($hasRefundTables && $refundStore->hasAnyRefundHistory()) {
            $message = 'Paymos cannot be uninstalled while refund history remains.';
            foreach ([
                '\\FOSSBilling\\InformationException',
                '\\FOSSBilling\\Core\\Exception\\InformationException',
                '\\Box_Exception',
            ] as $exceptionClass) {
                if (class_exists($exceptionClass)) {
                    throw new $exceptionClass($message);
                }
            }
            throw new \RuntimeException($message);
        }

        if (!$driver->inTransaction()) {
            $tables = [
                RefundIntentStore::EXTERNAL_TABLE,
                RefundIntentStore::TABLE,
                SnapshotStore::TABLE,
                PdoEventStore::TABLE,
                CredentialStore::TABLE,
            ];
            foreach ($tables as $table) {
                if ($driver->tableExists($table)) {
                    $driver->exec('DROP TABLE IF EXISTS ' . $table);
                }
            }
        } elseif ($driver->tableExists(CredentialStore::TABLE)) {
            $driver->execute('DELETE FROM ' . CredentialStore::TABLE);
        }

        return true;
    }

    /**
     * FOSSBilling 0.6/0.7/0.8 (`Box_Event`) cron hook listener.
     * Parameter MUST be typed `\Box_Event` so Hook\Service::canBeConnected() connects it.
     */
    public static function onAfterAdminCronRun(\Box_Event $event): void
    {
        $di = method_exists($event, 'getDi') ? $event->getDi() : null;
        if ($di === null) {
            return;
        }

        $service = new self();
        $service->setDi($di);
        $service->handleAfterAdminCronRun($event);
    }

    /**
     * FOSSBilling 2.0/main Symfony EventDispatcher listener for AfterAdminCronRunEvent.
     */
    #[\Symfony\Component\EventDispatcher\Attribute\AsEventListener]
    public function onCronRun(\Box\Mod\Cron\Event\AfterAdminCronRunEvent $event): void
    {
        $this->handleAfterAdminCronRun($event);
    }

    /**
     * Instance entry point for cron reconciliation of unpaid invoices (24h / 600s throttle)
     * and pending/external refunds.
     *
     * @param mixed $event
     * @return array{invoices_reconciled: int, refunds_ran: bool}
     */
    public function handleAfterAdminCronRun($event = null, ?int $now = null, bool $forceInvoiceReconcile = false): array
    {
        if ($this->di === null) {
            if (is_object($event) && method_exists($event, 'getDi')) {
                $this->di = $event->getDi();
            } elseif (is_array($event) && isset($event['di'])) {
                $this->di = $event['di'];
            }
        }

        $invoicesReconciled = 0;
        $refundsRan = false;

        try {
            $driver = $this->resolveDbDriver();
            $credentialStore = $this->resolveCredentialStore($driver);
            if (!$credentialStore->isConnected()) {
                return ['invoices_reconciled' => 0, 'refunds_ran' => false];
            }

            $eventStore = new PdoEventStore($driver, $this->clock);
            $snapshotStore = new SnapshotStore($driver, $this->clock);
            $refundStore = new RefundIntentStore($driver, $this->clock);
            $legacySettings = $credentialStore->hasSavedSettings() ? [] : self::readGatewaySettings($this->di);
            $config = Config::forWebhooks($credentialStore, $legacySettings);
            $callbacks = CallbackProcessor::createFossBillingCallbacks($this->di, null, null, $this->clock, $this->logger);

            $refundAdapter = $this->buildRefundAdapter($credentialStore, $snapshotStore, $refundStore);
            $processor = new CallbackProcessor(
                $config,
                $eventStore,
                $snapshotStore,
                $callbacks['loadInvoice'],
                $callbacks['applyPayment'],
                $callbacks['addNote'],
                $this->clientFactory,
                static function (\Paymos\Webhook\WebhookEvent $evt, string $env) use ($refundAdapter): void {
                    $refundAdapter->callback($evt, $env);
                },
                $this->clock,
                $this->logger
            );

            $reconciler = new Reconciler(
                $config,
                $credentialStore,
                $snapshotStore,
                $processor,
                $this->clientFactory,
                $this->clock,
                $this->logger
            );
            $invoicesReconciled = $reconciler->run($now, $forceInvoiceReconcile);
        } catch (\Throwable $e) {
            $this->logError('Paymos invoice cron reconciliation failed: ' . $e->getMessage());
        }

        try {
            $driver = $this->resolveDbDriver();
            $credentialStore = $this->resolveCredentialStore($driver);
            if ($credentialStore->isConnected() && ($forceInvoiceReconcile || $this->isRefundSyncDue($credentialStore, $now))) {
                $snapshotStore = new SnapshotStore($driver, $this->clock);
                $refundStore = new RefundIntentStore($driver, $this->clock);
                $refundAdapter = $this->buildRefundAdapter($credentialStore, $snapshotStore, $refundStore);
                $refundAdapter->run($now);
                $refundsRan = true;
            }
        } catch (\Throwable $e) {
            $this->logError('Paymos refund cron reconciliation failed: ' . $e->getMessage());
        }

        return [
            'invoices_reconciled' => $invoicesReconciled,
            'refunds_ran' => $refundsRan,
        ];
    }

    /**
     * FOSSBilling may run its cron every minute; the refund sync (due refunds + RefundDiscovery
     * for both environments) runs on the same 10-minute rhythm as the invoice sweep.
     */
    private function isRefundSyncDue(CredentialStore $credentialStore, ?int $now): bool
    {
        $timestamp = $now ?? ($this->clock !== null ? (int) ($this->clock)() : time());
        $rawLast = $credentialStore->getMetadata(self::REFUND_SYNC_LAST_RUN_KEY);
        $lastRun = is_string($rawLast) && is_numeric($rawLast) ? (int) $rawLast : 0;
        if ($lastRun > 0 && ($timestamp - $lastRun) < Reconciler::THROTTLE_SECONDS) {
            return false;
        }

        $credentialStore->setMetadata(self::REFUND_SYNC_LAST_RUN_KEY, (string) $timestamp);
        return true;
    }

    /**
     * `mode` / `button_text` an earlier build saved in the Paymos gateway form (pay_gateway.config).
     * They stay in force until the module page is saved once (see Payment_Adapter_Paymos).
     *
     * @param mixed $di
     * @return array{mode?: string, button_text?: string}
     */
    public static function readGatewaySettings($di): array
    {
        $raw = null;

        $db = self::readDiKey($di, 'db');
        if (is_object($db) && method_exists($db, 'findOne')) {
            try {
                $gateway = $db->findOne('PayGateway', 'gateway = :gw', [':gw' => 'Paymos']);
                if (is_object($gateway) && isset($gateway->config)) {
                    $raw = $gateway->config;
                }
            } catch (\Throwable $e) {
                $raw = null;
            }
        }

        if ($raw === null) {
            $em = self::readDiKey($di, 'em');
            if (is_object($em)) {
                if (method_exists($em, 'getRepository') && class_exists(self::DOCTRINE_PAY_GATEWAY_ENTITY)) {
                    try {
                        $repo = $em->getRepository(self::DOCTRINE_PAY_GATEWAY_ENTITY);
                        if (is_object($repo) && method_exists($repo, 'findOneBy')) {
                            $gateway = $repo->findOneBy(['gateway' => 'Paymos']);
                            if (is_object($gateway)) {
                                if (method_exists($gateway, 'getConfig')) {
                                    $raw = $gateway->getConfig();
                                } elseif (isset($gateway->config)) {
                                    $raw = $gateway->config;
                                }
                            }
                        }
                    } catch (\Throwable $e) {
                        $raw = null;
                    }
                }
                if ($raw === null && method_exists($em, 'getConnection')) {
                    try {
                        $conn = $em->getConnection();
                        if (is_object($conn) && method_exists($conn, 'fetchOne')) {
                            $fetched = $conn->fetchOne('SELECT config FROM pay_gateway WHERE gateway = ? LIMIT 1', ['Paymos']);
                            if ($fetched !== false && $fetched !== null) {
                                $raw = $fetched;
                            }
                        } elseif (is_object($conn) && method_exists($conn, 'executeQuery')) {
                            $result = $conn->executeQuery('SELECT config FROM pay_gateway WHERE gateway = ? LIMIT 1', ['Paymos']);
                            if (is_object($result) && method_exists($result, 'fetchOne')) {
                                $fetched = $result->fetchOne();
                                if ($fetched !== false && $fetched !== null) {
                                    $raw = $fetched;
                                }
                            }
                        } elseif ($conn instanceof \PDO || (is_object($conn) && method_exists($conn, 'getNativeConnection'))) {
                            $pdo = $conn instanceof \PDO ? $conn : $conn->getNativeConnection();
                            if ($pdo instanceof \PDO) {
                                $stmt = $pdo->prepare('SELECT config FROM pay_gateway WHERE gateway = ? LIMIT 1');
                                $stmt->execute(['Paymos']);
                                $fetched = $stmt->fetchColumn();
                                if ($fetched !== false && $fetched !== null) {
                                    $raw = $fetched;
                                }
                            }
                        }
                    } catch (\Throwable $e) {
                        $raw = null;
                    }
                }
            }
        }

        $config = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);
        if (!is_array($config)) {
            return [];
        }

        $settings = [];
        $mode = isset($config['mode']) && is_scalar($config['mode']) ? strtolower(trim((string) $config['mode'])) : '';
        if (in_array($mode, ['sandbox', 'live'], true)) {
            $settings['mode'] = $mode;
        }
        if (isset($config['button_text']) && is_scalar($config['button_text']) && trim((string) $config['button_text']) !== '') {
            $settings['button_text'] = trim((string) $config['button_text']);
        }

        return $settings;
    }

    /**
     * Resolve canonical FOSSBilling public installation URL from $di['config']['url'].
     *
     * @param mixed $di
     */
    public static function resolveStoreUrl($di): string
    {
        $config = self::readDiKey($di, 'config');
        if (is_array($config) && isset($config['url']) && is_scalar($config['url'])) {
            $url = rtrim(trim((string) $config['url']), '/');
            if ($url !== '') {
                return $url;
            }
        }
        if ($config instanceof \ArrayAccess) {
            try {
                if ($config->offsetExists('url') && is_scalar($config['url'])) {
                    $url = rtrim(trim((string) $config['url']), '/');
                    if ($url !== '') {
                        return $url;
                    }
                }
            } catch (\Throwable $e) {
                // Fall through to FOSSBilling 0.8+/2.0 Config::getProperty() / SYSTEM_URL.
            }
        }

        foreach (['\\FOSSBilling\\Core\\System\\Config', '\\FOSSBilling\\Config'] as $configClass) {
            if (class_exists($configClass) && method_exists($configClass, 'getProperty')) {
                try {
                    $configured = $configClass::getProperty('url', '');
                    if (is_scalar($configured) && trim((string) $configured) !== '') {
                        return rtrim(trim((string) $configured), '/');
                    }
                } catch (\Throwable $e) {
                    // Fall through to next Config class / SYSTEM_URL.
                }
            }
        }

        if (defined('SYSTEM_URL') && is_scalar(SYSTEM_URL) && trim((string) SYSTEM_URL) !== '') {
            return rtrim(trim((string) SYSTEM_URL), '/');
        }

        return '';
    }

    public function buildRefundAdapter(
        CredentialStore $credentialStore,
        SnapshotStore $snapshotStore,
        RefundIntentStore $refundStore,
        ?callable $authorize = null
    ): RefundAdapter {
        $native = RefundAdapter::createFossBillingNativeHandler(
            $this->di,
            $credentialStore,
            $snapshotStore,
            $this->clock,
            $this->logger
        );

        $config = null;
        if ($credentialStore->isConnected()) {
            $legacySettings = $credentialStore->hasSavedSettings() ? [] : self::readGatewaySettings($this->di);
            $config = Config::forWebhooks($credentialStore, $legacySettings);
        }

        return new RefundAdapter(
            $credentialStore,
            $snapshotStore,
            $refundStore,
            $native,
            $this->clientFactory,
            $authorize,
            $this->clock,
            $this->logger,
            $config
        );
    }

    public function resolveDbDriver(): DbDriverInterface
    {
        if ($this->dbDriver !== null) {
            return $this->dbDriver;
        }

        $this->dbDriver = PdoDbDriver::fromFossBillingDi($this->di);
        return $this->dbDriver;
    }

    public function resolveCredentialStore(?DbDriverInterface $driver = null): CredentialStore
    {
        if ($this->credentialStore !== null) {
            return $this->credentialStore;
        }

        $this->credentialStore = CredentialStore::fromDi($this->di, $driver ?? $this->resolveDbDriver(), $this->clock);
        return $this->credentialStore;
    }

    private function logError(string $message): void
    {
        $safe = Config::redactStatic($message);
        if ($this->logger !== null) {
            ($this->logger)('error', $safe, []);
            return;
        }
        $diLogger = self::readDiKey($this->di, 'logger');
        if (is_object($diLogger) && method_exists($diLogger, 'err')) {
            $diLogger->err('[Paymos] ' . $safe);
        } elseif (is_object($diLogger) && method_exists($diLogger, 'info')) {
            $diLogger->info('[Paymos][ERROR] ' . $safe);
        }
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
}
