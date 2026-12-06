<?php

namespace WHMCS\Database {
    class Capsule
    {
        public static array $properties = [];

        public static function connection(): self { return new self(); }
        public static function table(string $table): self { return new self(); }
        public function getDatabaseName(): string { return 'connector_test'; }
        public function selectOne(string $sql, array $args): object { return (object) ['acquired' => 1]; }
        public function join(string ...$args): self { return $this; }
        public function where(string ...$args): self { return $this; }

        public function whereRaw(string $sql, array $args): self
        {
            $this->property = $args[0];
            return $this;
        }

        private string $property;

        public function value(string $column): ?string { return self::$properties[$this->property] ?? null; }
    }
}

namespace {
    use WHMCS\Database\Capsule;
    use WHMCS\Module\Server\VpnHoodPartner\HubApiException;
    use WHMCS\Module\Server\VpnHoodPartner\HubClient;

    define('WHMCS', true);
    require __DIR__ . '/../../modules/servers/vpnhoodpartner/vpnhoodpartner.php';

    function expect(bool $ok, string $message): void
    {
        if (!$ok) {
            throw new RuntimeException($message);
        }
        echo "PASS $message\n";
    }

    function refused(callable $work): bool
    {
        try {
            $work();
        } catch (Exception) {
            return true;
        }
        return false;
    }

    class TestHub extends HubClient
    {
        public array $requests = [];

        public function __construct(private readonly string $mode) {}

        public function supports(string $feature): bool
        {
            return $this->mode !== 'legacy';
        }

        public function call(string $action, array $params = []): array
        {
            $this->requests[] = [$action, $params];
            if ($action !== 'getBrands') {
                if ($this->mode === 'rollback') {
                    throw new HubApiException('Unknown action', 404, true);
                }
                return [];
            }
            return match ($this->mode) {
                'legacy' => throw new HubApiException('Unknown action', 404, true),
                'not-ready' => ['brands' => []],
                'offline' => throw new HubApiException('No response', 0, false),
                default => ['defaultBrandId' => 'default', 'brands' => []],
            };
        }
    }

    $request = ['idempotencyKey' => 'existing-key', 'brandId' => 'brand-7'];
    foreach (['legacy', 'not-ready', 'offline'] as $mode) {
        $hub = new TestHub($mode);
        expect(refused(fn () => $hub->order($request, null)) && $hub->requests === [['getBrands', []]],
            "a $mode Hub receives no branded purchase");
        $hub = new TestHub($mode);
        expect(refused(fn () => $hub->order($request, 42)) && $hub->requests === [['getBrands', []]],
            "a $mode Hub receives no branded link");
    }

    $hub = new TestHub('current');
    $hub->order($request, null);
    $hub->order($request, 42);
    expect($hub->requests === [
        ['getBrands', []], ['orderForBrand', $request],
        ['getBrands', []], ['linkOrderForBrand', $request + ['upstreamOrderId' => 42]],
    ], 'explicit purchases and links require the live contract and use the brand-aware actions');

    $hub = new TestHub('rollback');
    expect(refused(fn () => $hub->order($request, null)) && $hub->requests === [['getBrands', []], ['orderForBrand', $request]],
        'a rollback between the probe and purchase never falls back to a default-brand order');

    // a gateway's 503 page after the request went out: an order is sent again only with its key, branded or not
    $worthRetry = new ReflectionMethod(HubClient::class, 'worthRetry');
    $gatewayPage = new HubApiException('Service Unavailable', 503, false);
    foreach (['order', 'linkOrder', 'orderForBrand', 'linkOrderForBrand'] as $action) {
        expect($worthRetry->invoke(new TestHub('current'), $action, $request, $gatewayPage)
            && !$worthRetry->invoke(new TestHub('current'), $action, ['brandId' => 'brand-7'], $gatewayPage)
            && !$worthRetry->invoke(new TestHub('legacy'), $action, $request, $gatewayPage),
            "$action is retried after a gateway page only with its idempotency key, on a Hub that keeps it");
    }

    $hub = new TestHub('legacy');
    $legacyRequest = ['idempotencyKey' => 'existing-key'];
    $hub->order($legacyRequest, null);
    expect($hub->requests === [['order', $legacyRequest]], 'a default-brand order works without a brand probe');

    $properties = new class {
        public function save(array $values): void
        {
            Capsule::$properties = array_change_key_case($values) + Capsule::$properties;
        }
    };
    $params = ['serviceid' => 7, 'model' => (object) ['serviceProperties' => $properties], 'configoption2' => 'brand-7'];
    $saved = vpnhoodpartner_orderIntent($params);
    $params['configoption2'] = 'brand-8';
    expect(vpnhoodpartner_orderIntent($params) === $saved && $saved['brandId'] === 'brand-7',
        'a retry sends the same brand and key after the product changes');
    unset(Capsule::$properties['huborderintent']);
    expect(refused(fn () => vpnhoodpartner_orderIntent($params)), 'a new key with a missing intent cannot place an order');

    Capsule::$properties['idempotencykey'] = 'legacy-key';
    expect(vpnhoodpartner_orderIntent($params) === ['key' => 'legacy-key', 'brandId' => ''],
        'a pre-upgrade key retains its original implicit default even if the product is branded');

    vpnhoodpartner_rotateIdempotencyKey($params);
    $replacement = vpnhoodpartner_orderIntent($params);
    expect($replacement['key'] !== $saved['key'] && $replacement['brandId'] === 'brand-8',
        'a deliberate replacement gets a new key and takes the current product brand');
}
