<?php

namespace WHMCS\Module\Server\VpnHoodPartner;

require_once __DIR__ . '/HubApiException.php';

use Exception;
use WHMCS\Database\Capsule;

/**
 * HTTP client for the upstream VpnHood Partner Hub API.
 *
 * Modeled on the vpnhoodstore AsyncApiClientFactory cURL pattern, but instead of
 * talking to the VpnHood access server it talks to the partner's upstream WHMCS
 * (where the "VpnHood! Partner Hub" addon is installed). Authentication is the
 * partner's API key + secret, sent as headers over HTTPS.
 */
class HubClient
{
    private string $endpoint;
    private string $apiKey;
    private string $apiSecret;
    private bool $insecure;
    private ?array $lastFeatures = null;

    /** The Hub lists the partner's brands (getBrands) and gives an order's keys the brand it names. */
    public const FEATURE_BRANDS = 'brands-v1';

    private const API_PATH = '/modules/addons/vpnhoodpartnerhub/api.php';

    /** tblconfiguration row: what the configured Hub last said it supports (X-Vpnhood-Hub-Features). */
    private const FEATURES_SETTING = 'VpnHoodPartnerHubFeatures';

    /** The Hub makes a repeated keyed order return the first one instead of charging again. */
    public const FEATURE_IDEMPOTENCY = 'idempotency-v1';

    /**
     * The whole call, its retry included: a payment that provisions on the spot waits for it, so
     * a retry gets only what the first attempt left of this.
     */
    private const CALL_SECONDS = 60;

    /** A healthy connection to the Hub opens in well under a second. */
    private const CONNECT_SECONDS = 10;

    /** The pause before the one retry: a web server's restart is over by then. */
    private const RETRY_DELAY_SECONDS = 3;

    /**
     * cURL errors that come before the request is written (name lookup, TCP connect, TLS
     * handshake, or the connect timeout during them).
     */
    private const PRE_REQUEST_ERRORS = [CURLE_COULDNT_RESOLVE_PROXY, CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT, CURLE_OPERATION_TIMEDOUT, CURLE_SSL_CONNECT_ERROR];

    /**
     * cURL errors of an exchange cut off after the request may have gone out: nothing came back,
     * a reset, an answer cut short, the time ran out. Any other error (a certificate the client
     * refuses, a malformed address) fails the same way every time, so it is never retried.
     */
    private const INTERRUPTED_ERRORS = [CURLE_GOT_NOTHING, CURLE_RECV_ERROR, CURLE_SEND_ERROR, CURLE_PARTIAL_FILE, CURLE_OPERATION_TIMEDOUT];

    /**
     * Actions the Hub answers the same when they come twice, so a request that may have run is
     * safe to send again: reads; renew answers `current` while a cycle is paid (Hub 1.2.25);
     * refund answers from the credit already returned (Hub 1.2.10); terminate is final. Not
     * suspend or unsuspend: a late repeat could undo the opposite action taken meanwhile. The
     * order actions are KEYED_ACTIONS. An action in neither list is never sent again once it may
     * have reached the Hub.
     */
    private const REPEATABLE_ACTIONS = ['getBalance', 'getProducts', 'getBrands', 'renew', 'refund', 'terminate'];

    /**
     * Orders: a repeat returns the first order only when it carries the service's idempotency key
     * and the Hub advertises idempotency-v1. The branded actions take the same key.
     */
    private const KEYED_ACTIONS = ['order', 'linkOrder', 'orderForBrand', 'linkOrderForBrand'];

    /** The Hub's "not yet": a request with this key, or another action of this account, still runs there. */
    private const STILL_RUNNING = ['in_progress', 'initializing'];

    /**
     * @param bool $secure   When the base URL has no scheme, choose https (true) or http (false).
     * @param bool $insecure DEV ONLY: skip TLS certificate verification (self-signed/loopback Hub).
     */
    public function __construct(string $baseUrl, string $apiKey, string $apiSecret, bool $secure = true, bool $insecure = false)
    {
        $base = rtrim(trim($baseUrl), '/');
        // Accept either a bare host or a full URL; normalize to a scheme.
        if (!preg_match('#^https?://#i', $base)) {
            $base = ($secure ? 'https://' : 'http://') . $base;
        }
        $this->endpoint = $base . self::API_PATH;
        $this->apiKey = $apiKey;
        $this->apiSecret = $apiSecret;
        $this->insecure = $insecure;
    }

    /**
     * Build a HubClient from the global connection settings stored by the
     * `vpnhoodpartnerconfig` addon (System Settings → Addon Modules).
     *
     * Dev/testing: enable "Skip TLS Verification" in that addon to accept
     * self-signed / loopback Hub certificates. Never use this in production.
     *
     * @throws Exception when the Hub URL has not been configured.
     */
    public static function fromConfig(): HubClient
    {
        $settings = \WHMCS\Database\Capsule::table('tbladdonmodules')
            ->where('module', 'vpnhoodpartnerconfig')
            ->pluck('value', 'setting');

        $url = trim((string) ($settings['HubUrl'] ?? ''));
        if ($url === '') {
            throw new Exception(
                'VpnHood Partner Hub is not configured. Set the Hub URL, API Key and API Secret in '
                . 'System Settings → Addon Modules → VpnHood! Partner Connector Configuration.'
            );
        }

        $insecure = in_array(
            strtolower((string) ($settings['SkipTlsVerify'] ?? '')),
            ['on', 'yes', '1'],
            true
        );

        return new HubClient(
            $url,
            (string) ($settings['ApiKey'] ?? ''),
            self::decryptSetting((string) ($settings['ApiSecret'] ?? '')),
            true,
            $insecure
        );
    }

    /**
     * Decrypt a WHMCS "password"-type addon setting, tolerating plaintext storage.
     *
     * Depending on the WHMCS version, addon password fields may be stored encrypted OR in
     * plaintext. DecryptPassword does not fail on a value that was never encrypted — it
     * reports success and returns BINARY GARBAGE. Sent as an HTTP header, those control
     * bytes make the whole request malformed, which Cloudflare-fronted Hubs reject with a
     * bare "400 (empty body)" that never reaches the Hub's PHP. So the decrypted value is
     * only trusted when it is printable ASCII (a real key/secret always is); anything else
     * means the stored value was already plaintext — use it as-is.
     */
    private static function decryptSetting(string $value): string
    {
        if ($value === '') {
            return '';
        }
        try {
            $result = localAPI('DecryptPassword', ['password2' => $value]);
            $plain = (string) ($result['password'] ?? '');
            if ($plain !== '' && !preg_match('/[^\x20-\x7E]/', $plain)) {
                return $plain;
            }
        } catch (\Throwable $e) {
            // Ignore and fall back to the raw value.
        }
        return $value;
    }

    /**
     * Call an API action and return the decoded "data" payload. A call the Hub never answered
     * is sent once more, RETRY_DELAY_SECONDS later, when worthRetry() finds that safe and enough
     * of CALL_SECONDS is left.
     *
     * @throws HubApiException on transport or API error (credentials: Exception).
     */
    public function call(string $action, array $params = []): array
    {
        // A non-printable byte in a credential corrupts the whole HTTP request; a
        // Cloudflare-fronted Hub then answers a bare "400 (empty body)" that is almost
        // impossible to trace. Fail here with an actionable message instead.
        foreach (['X-Vpnhood-Key' => $this->apiKey, 'X-Vpnhood-Secret' => $this->apiSecret] as $name => $credential) {
            if (preg_match('/[^\x20-\x7E]/', $credential)) {
                throw new Exception(
                    $name . ' contains non-printable characters; re-save the API credentials in '
                    . 'System Settings → Addon Modules → VpnHood! Partner Connector Configuration.'
                );
            }
        }

        // $action is what worthRetry() judges, so it is what goes out, whatever $params holds.
        $payload = json_encode(array_merge($params, ['action' => $action]));
        $deadline = self::now() + self::CALL_SECONDS;

        try {
            return $this->send($payload, self::CALL_SECONDS);
        } catch (HubApiException $e) {
            if (self::secondsLeft($deadline) - self::RETRY_DELAY_SECONDS < self::CONNECT_SECONDS
                || !$this->worthRetry($action, $params, $e)) {
                throw $e;
            }
            sleep(self::RETRY_DELAY_SECONDS);
            // Counted again after the pause, which may run long.
            $left = self::secondsLeft($deadline);
            if ($left < self::CONNECT_SECONDS) {
                throw $e;
            }
            logActivity('VpnHood Partner: the Hub call "' . $action . '" failed (' . $e->getMessage() . '); trying once more, '
                . self::RETRY_DELAY_SECONDS . ' s later.');
            try {
                return $this->send($payload, $left);
            } catch (HubApiException $second) {
                throw $second->afterRetry($e, ' (tried twice, ' . self::RETRY_DELAY_SECONDS . ' s apart)');
            }
        }
    }

    /** Seconds on a clock that never steps back (hrtime), as a float so 32-bit PHP counts it too. */
    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }

    /** Whole seconds until $deadline (a now() value). */
    private static function secondsLeft(float $deadline): int
    {
        return (int) floor($deadline - self::now());
    }

    /**
     * Whether a failed call is sent once more: only when the Hub itself never answered it. A
     * request that never went out reached nobody, so any action goes again. One that went out and
     * got a gateway's 5xx page instead of the Hub's JSON (a restart behind the proxy, a timeout at
     * it), or an exchange cut off (INTERRUPTED_ERRORS), may have run at the Hub, so only an action
     * it answers the same when repeated. A 4xx page (a WAF's block) or any other cURL error would
     * come again. The caller's error says what to do.
     */
    private function worthRetry(string $action, array $params, HubApiException $e): bool
    {
        if ($e->hubAnswered()) {
            return false;
        }
        if (!$e->wasSent()) {
            return true;
        }
        // A 4xx status settles it, even when its page was cut short (a 429 asks to wait longer).
        $status = $e->getHttpStatus();
        if ($status >= 400 && $status < 500) {
            return false;
        }
        // A connection error still counts here: after a lost answer, it is what the retry met.
        $curlError = $e->getCurlError();
        $transient = $curlError !== 0
            ? in_array($curlError, [...self::INTERRUPTED_ERRORS, ...self::PRE_REQUEST_ERRORS], true)
            : $status >= 500;
        if (!$transient) {
            return false;
        }
        if (in_array($action, self::KEYED_ACTIONS, true)) {
            $key = $params['idempotencyKey'] ?? null;
            return is_string($key) && $key !== '' && $this->supports(self::FEATURE_IDEMPOTENCY);
        }
        return in_array($action, self::REPEATABLE_ACTIONS, true);
    }

    /**
     * Whether an order() that failed with $e is worth sending again later as it is: the Hub never
     * answered it, or is still working on it, and a repeat cannot buy twice.
     */
    public function canOrderLater(array $request, Exception $e): bool
    {
        // order() checks the brand first and wraps that failure: nothing was ordered yet.
        $brandCheck = $e->getPrevious();
        if ($brandCheck instanceof HubApiException) {
            return $this->worthRetry('getBrands', [], $brandCheck);
        }
        return $e instanceof HubApiException
            && ($this->worthRetry('order', $request, $e) || in_array($e->getErrorCode(), self::STILL_RUNNING, true));
    }

    /**
     * One POST to the Hub, given $seconds in all; the decoded "data" payload, or HubApiException.
     *
     * @throws HubApiException
     */
    private function send(string $payload, int $seconds): array
    {
        $ch = curl_init($this->endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-Vpnhood-Key: ' . $this->apiKey,
            'X-Vpnhood-Secret: ' . $this->apiSecret,
        ]);
        // Identify the client. PHP cURL sends no User-Agent by default, and Cloudflare/WAFs
        // in front of the Hub commonly reject an empty User-Agent with a bare 400/403 before
        // the request ever reaches the Hub's PHP.
        curl_setopt($ch, CURLOPT_USERAGENT, 'VpnHoodPartnerConnector/1.0 (+WHMCS)');
        curl_setopt($ch, CURLOPT_TIMEOUT, $seconds);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(self::CONNECT_SECONDS, $seconds));
        if ($this->insecure) {
            // DEV ONLY: accept self-signed / loopback Hub certificates.
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        }

        $headers = [];
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, string $line) use (&$headers): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return strlen($line);
        });

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($response === false) {
            $err = curl_error($ch);
            // Nothing went out only when the error is one that comes before the request and cURL
            // never reached "pre-transfer" (the connection, TLS included, open and the request
            // about to be written). Anything unclear counts as sent.
            $curlError = curl_errno($ch);
            $preTransfer = curl_getinfo($ch, CURLINFO_PRETRANSFER_TIME);
            $sent = !(in_array($curlError, self::PRE_REQUEST_ERRORS, true) && is_float($preTransfer) && $preTransfer == 0.0);
            curl_close($ch);
            throw new HubApiException('Connection to VpnHood Partner Hub failed: ' . $err, $httpCode, false, '', [], $sent, $curlError);
        }
        curl_close($ch);

        $decoded = json_decode($response, true);
        if (!is_array($decoded)) {
            // Not the JSON envelope we expect — surface a snippet of the actual body so the
            // cause is visible (an HTML error page, a WAF/proxy block, a PHP error, or empty
            // body all otherwise look identical from a bare status code).
            throw new HubApiException(
                'Invalid response from Hub (HTTP ' . $httpCode . '): ' . self::responseSnippet($response),
                $httpCode,
                false
            );
        }

        // The Hub itself answered, success or error, so its answer says what it supports — and a
        // Hub that no longer sends the header (rolled back, or another Hub at the same address)
        // loses what an earlier one advertised. A proxy page or a timeout never gets here.
        $answered = array_key_exists('success', $decoded);
        if ($answered) {
            $this->recordFeatures($headers['x-vpnhood-hub-features'] ?? '');
        }

        if (empty($decoded['success'])) {
            $message = $decoded['error'] ?? ('Hub returned HTTP ' . $httpCode);
            throw new HubApiException(
                (string) $message,
                $httpCode,
                $answered,
                (string) ($decoded['code'] ?? ''),
                is_array($decoded['details'] ?? null) ? $decoded['details'] : []
            );
        }

        return $decoded['data'] ?? [];
    }

    /**
     * Whether the configured Hub last said it supports $feature. Unknown counts as no: never
     * answered yet, or the endpoint or API key changed since (the cache is keyed on both).
     */
    public function supports(string $feature): bool
    {
        $stored = $this->lastFeatures ?? $this->storedFeatures();
        return $stored !== null && in_array($feature, $stored, true);
    }

    /** @return string[]|null null when nothing is known about the configured Hub */
    private function storedFeatures(): ?array
    {
        try {
            $value = Capsule::table('tblconfiguration')->where('setting', self::FEATURES_SETTING)->value('value');
        } catch (\Throwable $e) {
            return null;
        }
        $stored = json_decode((string) $value, true);
        if (!is_array($stored) || ($stored['for'] ?? '') !== $this->fingerprint()) {
            return null;
        }
        return array_values(array_map('strval', (array) ($stored['features'] ?? [])));
    }

    private function recordFeatures(string $header): void
    {
        $features = array_values(array_filter(array_map('trim', explode(',', $header)), 'strlen'));
        $this->lastFeatures = $features;
        if ($this->storedFeatures() === $features) {
            return;
        }
        try {
            \WHMCS\Config\Setting::setValue(self::FEATURES_SETTING, json_encode([
                'for'      => $this->fingerprint(),
                'features' => $features,
                'at'       => gmdate('Y-m-d H:i:s'),
            ]));
        } catch (\Throwable $e) {
            // A cache: a call never fails over it.
        }
    }

    /** Which Hub, as whom: a changed endpoint or API key invalidates what is known. */
    private function fingerprint(): string
    {
        return hash('sha256', $this->endpoint . "\0" . $this->apiKey);
    }

    /** Returns the live brand contract, or null for a Hub that does not offer it. */
    public function brands(): ?array
    {
        try {
            $data = $this->call('getBrands');
        } catch (HubApiException $e) {
            if ($e->hubAnswered() && $e->getHttpStatus() === 404 && !$this->supports(self::FEATURE_BRANDS)) {
                return null;
            }
            throw $e;
        }

        $defaultBrandId = $data['defaultBrandId'] ?? null;
        if (!$this->supports(self::FEATURE_BRANDS) || !is_string($defaultBrandId) || trim($defaultBrandId) === '') {
            return null;
        }
        return $data;
    }

    /** Place or link an order. Older Hubs recognize only the actions for an implicit default. */
    public function order(array $request, ?int $linkOrderId): array
    {
        $branded = ($request['brandId'] ?? '') !== '';
        if ($branded) {
            try {
                $catalog = $this->brands();
            } catch (HubApiException $e) {
                throw new Exception('Could not verify the Hub’s brand support. No order was sent. ' . $e->getMessage(), 0, $e);
            }
            if ($catalog === null || !$this->supports(self::FEATURE_IDEMPOTENCY)) {
                throw new Exception('The Hub cannot safely provision this brand yet. No order was sent.');
            }
        }

        if ($linkOrderId !== null) {
            return $this->call($branded ? 'linkOrderForBrand' : 'linkOrder',
                $request + ['upstreamOrderId' => $linkOrderId]);
        }
        return $this->call($branded ? 'orderForBrand' : 'order', $request);
    }

    /** A short, single-line, tag-stripped snippet of a raw response body for error messages. */
    private static function responseSnippet(string $response): string
    {
        $text = trim(preg_replace('/\s+/', ' ', strip_tags($response)));
        if ($text === '') {
            return '(empty body)';
        }
        return mb_strlen($text) > 200 ? mb_substr($text, 0, 200) . '…' : $text;
    }
}
