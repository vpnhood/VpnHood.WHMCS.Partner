<?php

namespace WHMCS\Module\Server\VpnHoodPartner;

use Exception;

/**
 * A failed Hub call. hubAnswered() tells a Hub rejection (its own JSON envelope, with an
 * optional machine-readable code and details) from a call whose outcome is unknown: a
 * timeout, a connection error, or a proxy's error page in front of the Hub. wasSent() is
 * false only when the connection never opened, so the Hub cannot have run the request.
 */
class HubApiException extends Exception
{
    private int $httpStatus;
    private string $errorCode;
    private array $details;
    private bool $answered;
    private bool $sent;
    private int $curlError;

    public function __construct(string $message, int $httpStatus, bool $answered, string $errorCode = '', array $details = [],
        bool $sent = true, int $curlError = 0)
    {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
        $this->answered = $answered;
        $this->errorCode = $errorCode;
        $this->details = $details;
        $this->sent = $sent;
        $this->curlError = $curlError;
    }

    /**
     * This failure of a retry, $note added to its message, and sent when either attempt was: the
     * first may have run at the Hub even when the second never went out.
     */
    public function afterRetry(self $first, string $note): self
    {
        return new self($this->getMessage() . $note, $this->httpStatus, $this->answered, $this->errorCode, $this->details,
            $this->sent || $first->sent, $this->curlError);
    }

    /** cURL's error number when the exchange failed; 0 when an HTTP answer arrived whole. */
    public function getCurlError(): int
    {
        return $this->curlError;
    }

    /** Whether the request (either attempt, after a retry) may have reached the Hub. */
    public function wasSent(): bool
    {
        return $this->sent;
    }

    /** 0 when no HTTP response arrived at all. */
    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function hubAnswered(): bool
    {
        return $this->answered;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getDetails(): array
    {
        return $this->details;
    }
}
