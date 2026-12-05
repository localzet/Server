<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 */

namespace localzet\Server\Protocols;

/** @internal Multiple complete messages produced by one transport read. */
final class ProtocolMessageBatch
{
    /** @param list<mixed> $messages */
    public function __construct(public readonly array $messages)
    {
    }
}
