<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 *
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 *
 *              This program is free software: you can redistribute it and/or modify
 *              it under the terms of the GNU Affero General Public License as published
 *              by the Free Software Foundation, either version 3 of the License, or
 *              (at your option) any later version.
 *
 *              This program is distributed in the hope that it will be useful,
 *              but WITHOUT ANY WARRANTY; without even the implied warranty of
 *              MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 *              GNU Affero General Public License for more details.
 *
 *              You should have received a copy of the GNU Affero General Public License
 *              along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 *              For any questions, please contact <creator@localzet.com>
 */

namespace localzet\Server\Transport;

/**
 * Адресуемый peer датаграммного транспорта. В отличие от байтового потока,
 * каждая успешная отправка образует одну самостоятельную датаграмму.
 */
interface DatagramEndpointInterface extends EndpointInterface
{
    /**
     * Отправляет ровно одну датаграмму без кодека, включая пустую.
     * true означает принятие всей датаграммы ОС, а не доставку удалённому peer-у.
     * false означает отказ; отправка никогда не ставится в пользовательскую очередь.
     */
    public function sendDatagram(string $payload): bool;

    /**
     * Настроенный верхний предел полезной нагрузки, не оценка Path MTU.
     * Реальный сетевой путь может требовать меньшую датаграмму.
     */
    public function getMaxDatagramSize(): int;
}
