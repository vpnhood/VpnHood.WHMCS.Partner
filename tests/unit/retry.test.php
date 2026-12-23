<?php

/**
 * Which failed orders the cron may send again later (HubClient::canOrderLater), and what a failed
 * Create stores and tells the admin (vpnhoodpartner_scheduleRetry). No WHMCS and no Hub needed:
 * `php tests/unit/retry.test.php`. The cron's part runs on a real WHMCS, in VpnHood.WHMCS's
 * tests/integration/connector-wait.test.sh.
 */

namespace WHMCS\Database {
    class Capsule
    {
        public static array $properties = [];

        private string $property;

        public static function table(string $table): self { return new self(); }
        public function join(string ...$args): self { return $this; }
        public function where(string ...$args): self { return $this; }

        public function whereRaw(string $sql, array $args): self
        {
            $this->property = $args[0];
            return $this;
        }

        public function value(string $column): ?string { return self::$properties[$this->property] ?? null; }
    }
}

namespace {
    use WHMCS\Database\Capsule;
    use WHMCS\Module\Server\VpnHoodPartner\HubApiException;
    use WHMCS\Module\Server\VpnHoodPartner\HubClient;

    define('WHMCS', true);
    require __DIR__ . '/../../modules/servers/vpnhoodpartner/vpnhoodpartner.php';

    $failed = 0;
    function expect(bool $ok, string $message): void
    {
        global $failed;
        $failed += $ok ? 0 : 1;
        echo ($ok ? 'PASS ' : 'FAIL ') . "$message\n";
    }

    /** A Hub that keeps idempotency keys, or an older one. */
    class TestHub extends HubClient
    {
        public function __construct(private readonly bool $keepsKeys = true) {}

        public function supports(string $feature): bool { return $this->keepsKeys; }
    }

    $request = ['idempotencyKey' => 'v2-key'];
    $timeout = new HubApiException('Connection timed out', 0, false, '', [], false, CURLE_OPERATION_TIMEDOUT);
    $lostAnswer = new HubApiException('Empty reply', 0, false, '', [], true, CURLE_GOT_NOTHING);
    $gatewayPage = new HubApiException('Service Unavailable', 503, false);
    $wafPage = new HubApiException('Forbidden', 403, false);
    $badCertificate = new HubApiException('Certificate refused', 0, false, '', [], true, 60);
    $noCredit = new HubApiException('Insufficient credit', 402, true, 'insufficient_credit');
    $stillRunning = new HubApiException('Still being processed', 409, true, 'in_progress');
    $brandCheck = fn (HubApiException $cause) => new Exception('No order was sent.', 0, $cause);

    $hub = new TestHub();
    expect($hub->canOrderLater($request, $timeout), 'an order whose connection never opened is sent again later');
    expect($hub->canOrderLater($request, $lostAnswer) && $hub->canOrderLater($request, $gatewayPage),
        'so is one whose answer was lost, or replaced by a gateway page');
    $refused = new HubApiException('Connection refused', 0, false, '', [], false, CURLE_COULDNT_CONNECT);
    $lostThenRefused = $refused->afterRetry($lostAnswer, ' (tried twice)');
    expect($hub->canOrderLater($request, $lostThenRefused), 'so is one whose answer was lost before the connection failed');
    expect($hub->canOrderLater($request, $stillRunning), 'so is one the Hub is still working on');
    expect(!$hub->canOrderLater($request, $noCredit), 'an order the Hub refused is not');
    expect(!$hub->canOrderLater($request, $wafPage) && !$hub->canOrderLater($request, $badCertificate),
        'nor one that would fail the same way again');
    expect(!$hub->canOrderLater($request, new Exception('Upstream order returned no key.')), 'nor any other failure');
    expect($hub->canOrderLater($request, $brandCheck($timeout)) && !$hub->canOrderLater($request, $brandCheck($noCredit)),
        'an order stopped at its brand check follows that check');

    $old = new TestHub(false);
    expect($old->canOrderLater($request, $timeout) && !$old->canOrderLater($request, $lostAnswer) && !$old->canOrderLater($request, $lostThenRefused),
        'a Hub that keeps no keys gets an order again only when the first never went out');

    $properties = new class {
        public function save(array $values): void
        {
            Capsule::$properties = array_change_key_case($values) + Capsule::$properties;
        }
    };
    $service = fn (string $status) => ['serviceid' => 7, 'model' => (object) ['serviceProperties' => $properties, 'domainstatus' => $status]];
    expect(vpnhoodpartner_scheduleRetry($service('Pending'), true) === '' && Capsule::$properties === [],
        'nothing is stored or promised while WHMCS does not load the hook that does the work');

    if (true) { // inside a block, so it exists only from here on
        function vpnhoodpartnerconfig_createWaitingServices(): void {}
    }

    expect(vpnhoodpartner_scheduleRetry($service('Terminated'), true) === '', 'nor for a service that is not Pending');
    $until = vpnhoodpartner_scheduleRetry($service('Pending'), true);
    $hours = (strtotime("$until UTC") - time()) / 3600;
    expect($hours > 71.9 && $hours <= 72 && Capsule::$properties['hubretryuntil'] === $until, 'the first failure sets 72 hours');
    Capsule::$properties['hubretryuntil'] = $early = gmdate('Y-m-d H:i', time() + 3600);
    expect(vpnhoodpartner_scheduleRetry($service('Pending'), true) === $early, 'a later failure keeps that time');
    expect(str_contains(vpnhoodpartner_createErrorMessage($timeout, $hub, $early), "until $early UTC"), 'the admin reads until when');
    Capsule::$properties['hubretryuntil'] = $over = gmdate('Y-m-d H:i', time() - 3600);
    expect(vpnhoodpartner_scheduleRetry($service('Pending'), true) === '' && Capsule::$properties['hubretryuntil'] === $over,
        'once it is over, a failure promises nothing and starts no new time');
    vpnhoodpartner_scheduleRetry($service('Pending'), false);
    expect(Capsule::$properties['hubretryuntil'] === '', 'a refusal ends it');

    exit($failed > 0 ? 1 : 0);
}
