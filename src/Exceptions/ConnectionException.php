<?php

namespace AlexanderPoellmann\LaravelZendesk\Exceptions;

use Throwable;

/**
 * No response arrived: the host could not be resolved or reached, the connection broke, it timed
 * out, or the time limit of withTimeout() was used up before the request was sent.
 */
class ConnectionException extends ZendeskException
{
    /** cURL errors that end a request before it is sent: couldn't resolve host, couldn't connect. */
    private const array NOT_SENT_CURL_ERRORS = [6, 7];

    protected ?int $curlError = null;

    /** The package did not start the request at all. */
    protected bool $notSent = false;

    /**
     * @param  string  $transportMessage  The cURL or transport message, already sanitised.
     * @param  int|null  $curlError  The cURL error number from the Guzzle handler context, if known.
     * @param  string|null  $requestBody  The request body as printed, within ErrorMapper's limits; null for none.
     */
    public static function fromTransportFailure(
        string $operation,
        string $method,
        string $url,
        string $transportMessage,
        ?int $curlError,
        ?string $requestBody = null,
        ?Throwable $previous = null,
    ): static {
        $message = sprintf('Zendesk operation [%s] failed: %s %s got no response: %s', $operation, strtoupper($method), $url, $transportMessage);

        if ($requestBody !== null) {
            $message .= ' Request body: '.$requestBody;
        }

        $exception = new static($message, 0, $previous);
        $exception->forRequest($operation, $method, $url);
        $exception->curlError = $curlError;

        return $exception;
    }

    /**
     * The request was not sent: too little was left of the time limit given to withTimeout().
     *
     * @param  string|null  $method  Null when the request is not known yet, as for http().
     * @param  float  $seconds  The limit given to withTimeout().
     */
    public static function timeLimitUsedUp(string $operation, ?string $method, string $url, float $seconds): static
    {
        $method = $method === null ? null : strtoupper($method);
        $request = $method === null ? $url : "{$method} {$url}";

        $exception = new static("Zendesk operation [{$operation}] failed: {$request} was not sent: the time limit of withTimeout() ({$seconds} s) was used up.");
        $exception->operation = $operation;
        $exception->requestMethod = $method;
        $exception->requestUrl = $url;
        $exception->notSent = true;

        return $exception;
    }

    /**
     * Whether Zendesk may have received and processed the request.
     *
     * False only when the request was certainly not sent: cURL error 6 (couldn't resolve host),
     * 7 (couldn't connect), or the time limit of withTimeout() was used up before. A timeout (28)
     * and every other failure may have reached Zendesk, so check before resending a write.
     */
    public function outcomeUnknown(): bool
    {
        return ! $this->notSent && ! in_array($this->curlError, self::NOT_SENT_CURL_ERRORS, true);
    }
}
