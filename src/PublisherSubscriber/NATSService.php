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
 * Core NATS pub/sub (no JetStream): fire-and-forget realtime messages,
 * as a replacement for PubNub.
 *
 * Channels map 1:1 to NATS subjects. Use "." for hierarchy
 * (e.g. "tour.123.updated"); subscribers can use wildcards
 * ("tour.*.updated", "tour.>") instead of PubNub channel groups.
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
    protected ?Client $client = null;

    protected const MAX_RETRIES = 3;
    protected const MAX_WAIT_INTERVAL = 6400;

    /** Concrete subject: tokens separated by ".", no whitespace or wildcards */
    protected const SUBJECT_PATTERN = '/^[^\s.*>]+(\.[^\s.*>]+)*$/';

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

            try {
                $configuration = new Configuration(
                    host: $parts['host'],
                    port: $parts['port'] ?? 4222,
                    user: $this->user,
                    pass: $this->password,
                    reconnect: false, // retries are handled in publish()
                    timeout: 2,
                );

                $this->client = new Client($configuration);
            } catch (\Throwable $e) {
                throw new PublisherSubscriberException("Couldn't create NATS client.", 0, $e);
            }
        }

        return $this->client;
    }

    /**
     * {@inheritdoc}
     *
     * Like the PubNub implementation, a failed publish is logged and does not
     * propagate to the caller (realtime updates must not break business logic).
     */
    public function publish(string $channel, array $message): void
    {
        $subject = $this->toSubject($channel);

        try {
            $payload = json_encode($message, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new PublisherSubscriberException("Couldn't encode message as JSON.", 0, $e);
        }

        for ($attempt = 0;; $attempt++) {
            try {
                $client = $this->getClient();
                $client->publish($subject, $payload);

                // Round trip to the server: guarantees the message left the socket buffer
                if (!$client->ping()) {
                    throw new PublisherSubscriberException('NATS server did not answer ping.');
                }

                return;
            } catch (\Throwable $e) {
                // Drop the broken connection, the next attempt reconnects
                $this->client = null;

                if ($attempt >= self::MAX_RETRIES) {
                    error_log(
                        sprintf(
                            "[%s] Failed to publish message via NATS on '%s': %s",
                            (new \DateTime())->format('c'),
                            $subject,
                            $e->getMessage()
                        )
                    );

                    return;
                }

                $waitTime = min(self::getWaitTimeExp($attempt), self::MAX_WAIT_INTERVAL);
                error_log(
                    sprintf(
                        "[%s] Backing off NATS for %s ms.",
                        (new \DateTime())->format('c'),
                        $waitTime
                    )
                );
                usleep($waitTime * 1000);
            }
        }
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

    /**
     * Returns the next wait interval, in milliseconds, using an exponential
     * backoff algorithm.
     *
     * @param int $retryCount
     * @return int
     */
    protected static function getWaitTimeExp(int $retryCount): int
    {
        return (int)(pow(2, $retryCount) * 100);
    }
}
