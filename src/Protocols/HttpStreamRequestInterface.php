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

/** HTTP-запрос, передаваемый приложению сразу после разбора заголовков. */
interface HttpStreamRequestInterface
{
    public function getMethod(): string;

    public function getScheme(): string;

    public function getAuthority(): string;

    public function getPath(): string;

    /** @return array<string,mixed> */
    public function getHeaders(): array;

    /** @return array<string,mixed> */
    public function getTrailers(): array;

    public function getProtocolVersion(): string;

    public function getBodyStream(): HttpBodyStreamInterface;

    /** Создаёт единственный потоковый ответ для запроса. */
    public function respondStream(int $status, array $headers = []): HttpResponseStreamInterface;
}
