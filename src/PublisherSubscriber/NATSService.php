<?php

/**
 * NATSService.php
 *
 * @date      01.12.2026
 * @author    Pascal Paulis <pascal.paulis@baywa-re.com>
 * @file      NATSService.php
 * @copyright Copyright (c) BayWa r.e. - All rights reserved
 * @license   Unauthorized copying of this source code, via any medium is strictly
 *            prohibited, proprietary and confidential.
 */

namespace BayWaReLusy\PublisherSubscriber;

use Basis\Nats\Client;
use Basis\Nats\Configuration;

/**
 * NATSService
 *
 * Core NATS publishing (no JetStream, no persistence): messages are delivered
 * to currently connected subscribers only. Replacement for PubNub.
 *
 * Fail-fast behaviour:
 * - Connect/read timeout of 1 second.
 * - One immediate retry only if a reused connection failed quickly
 *   (typical "stale connection" in long-running processes).
 * - After a failure, publishing is skipped for COOLDOWN_SECONDS (circuit breaker),
 *   so a NATS outage costs at most ~1 s per process instead of ~1 s per publish.
 * - Failures are logged and never propagate to the caller.
 *
 * @package     BayWaReLusy
 * @subpackage  PublisherSubscriber
 * @author      Pascal Paulis <pascal.paulis@baywa-re.com>
 * @copyright   Copyright (c) BayWa r.e. - All rights reserved
 * @license     Unauthorized copying of this source code, via any medium is strictly
 *              prohibited, proprietary and confidential.
 */
class NATSService implements PublisherInterface
{
    protected const TIMEOUT_SECONDS = 1;
    protected const COOLDOWN_SECONDS = 30;
    protected const FAST_FAILURE_SECONDS = 0.1;

    /** Concrete subject: tokens separated by ".", no whitespace or wildcards */
    protected const SUBJECT_PATTERN = '/^[^\s.*>]+(\.[^\s.*>]+)*$/';

    protected ?Client $client = null;
    protected float $unavailableUntil = 0.0;

    /**
     * @param string $url      e.g. "nats://nats.nats-staging.svc.cluster.local:4222" (NATS_URL)
     * @param string $user     NATS_USER
     * @param string $password NATS_PASSWORD
     */
    public function __construct(
        protected string $url,
        protected string $user,
        protected string $password
    ) {
    }

    /**
     * {@inheritdoc}
     *
     * @throws PublisherSubscriberException On invalid channel names or non-encodable messages
     *                                      (programming errors). Connection problems are only logged.
     */
    public function publish(string $channel, array $message): void
    {
        $subject = $this->toSubject($channel);

        try {
            $payload = json_encode($message, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new PublisherSubscriberException("Couldn't encode message as JSON.", 0, $e);
        }

        // Circuit open: NATS failed recently, don't wait for it again
        if (microtime(true) < $this->unavailableUntil) {
            return;
        }

        $reusedConnection = !is_null($this->client);
        $start = microtime(true);

        try {
            $this->send($subject, $payload);
            return;
        } catch (\Throwable $e) {
            $this->client = null;
        }

        // A reused connection that failed immediately was most likely stale: reconnect once
        if ($reusedConnection && (microtime(true) - $start) < self::FAST_FAILURE_SECONDS) {
            try {
                $this->send($subject, $payload);
                return;
            } catch (\Throwable $e) {
                $this->client = null;
            }
        }

        $this->unavailableUntil = microtime(true) + self::COOLDOWN_SECONDS;

        error_log(
            sprintf(
                "[%s] NATS publish to '%s' failed, skipping publishes for %d s: %s",
                (new \DateTime())->format(\DateTimeInterface::RFC3339),
                $subject,
                self::COOLDOWN_SECONDS,
                $e->getMessage()
            )
        );
    }

    /**
     * @param string $subject
     * @param string $payload
     * @return void
     * @throws \Throwable
     */
    protected function send(string $subject, string $payload): void
    {
        $client = $this->getClient();
        $client->publish($subject, $payload);

        // Round trip to the server: guarantees the message left the socket buffer
        if (!$client->ping()) {
            throw new PublisherSubscriberException('NATS server did not answer ping.');
        }
    }

    /**
     * @return Client
     * @throws PublisherSubscriberException
     */
    protected function getClient(): Client
    {
        if (is_null($this->client)) {
            $parts = parse_url($this->url);

            if (!is_array($parts) || !isset($parts['host'])) {
                throw new PublisherSubscriberException(sprintf("Invalid NATS URL '%s'.", $this->url));
            }

            $this->client = new Client(new Configuration(
                host: $parts['host'],
                port: $parts['port'] ?? 4222,
                user: $this->user,
                pass: $this->password,
                reconnect: false, // reconnects are handled in publish()
                timeout: self::TIMEOUT_SECONDS,
            ));
        }

        return $this->client;
    }

    /**
     * @param string $channel
     * @return string
     * @throws PublisherSubscriberException
     */
    protected function toSubject(string $channel): string
    {
        if (!preg_match(self::SUBJECT_PATTERN, $channel)) {
            throw new PublisherSubscriberException(sprintf("Invalid channel name '%s'.", $channel));
        }

        return $channel;
    }
}
