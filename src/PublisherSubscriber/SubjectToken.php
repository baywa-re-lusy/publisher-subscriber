<?php

/**
 * SubjectToken.php
 *
 * @date      01.12.2026
 * @author    Pascal Paulis <pascal.paulis@baywa-re.com>
 * @file      SubjectToken.php
 * @copyright Copyright (c) BayWa r.e. - All rights reserved
 * @license   Unauthorized copying of this source code, via any medium is strictly
 *            prohibited, proprietary and confidential.
 */

namespace BayWaReLusy\PublisherSubscriber;

/**
 * SubjectToken
 *
 * Turns an arbitrary value (e.g. "john.doe") into a single, unambiguous NATS
 * subject token by percent-encoding the characters NATS treats specially.
 *
 *   "john.doe"  -> "john%2Edoe"
 *   "john_doe"  -> "john_doe"   (no collision with the above)
 *
 * The encoding is one-way by design: the frontend builds the same token with
 * the same rule and never needs to decode it.
 *
 * JS equivalent:
 *   value.replace(/[%.*>\s]/g, c => '%' + c.charCodeAt(0).toString(16).toUpperCase().padStart(2, '0'))
 *
 * @package     BayWaReLusy
 * @subpackage  PublisherSubscriber
 * @author      Pascal Paulis <pascal.paulis@baywa-re.com>
 * @copyright   Copyright (c) BayWa r.e. - All rights reserved
 * @license     Unauthorized copying of this source code, via any medium is strictly
 *              prohibited, proprietary and confidential.
 */
final class SubjectToken
{
    public static function encode(string|int $value): string
    {
        $value = (string)$value;

        if ($value === '') {
            throw new \InvalidArgumentException('Subject token must not be empty.');
        }

        return (string)preg_replace_callback(
            '/[%.*>\s]/',
            static fn(array $m): string => sprintf('%%%02X', ord($m[0])),
            $value
        );
    }
}
