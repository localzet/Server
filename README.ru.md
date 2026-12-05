# Localzet Server

[English documentation](README.md)

Событийный серверный runtime на PHP: TCP, UDP, HTTP/1.1, WebSocket, таймеры, долгоживущие соединения и многопроцессные воркеры.

Текущая стабильная версия — 7.3.0. В ней появился отдельный TLS listener `h2://` для HTTP/2 через необязательное нативное расширение nghttp2; обычные `https://` и `wss://` по-прежнему работают по HTTP/1.x. Потоковый HTTP-разбор ограничивает использование памяти, а multipart-запросы — 1 024 частями. У версий 4.x другой публичный API; различия и порядок перехода описаны в [руководстве по совместимости](https://server.localzet.com/current/compatibility).

Runtime поддерживает HTTP/1.x, опциональные HTTP/2 и HTTP/3, WebSocket, TCP и UDP; взаимная TLS-аутентификация клиентскими сертификатами доступна на TLS listener-ах. Для HTTP/2 нужны расширение `localzet_http2` и отдельный `h2://` listener. Для HTTP/3 нужны собственное нативное расширение и UDP listener `h3://`. Ни один из этих протоколов нельзя включить, просто добавив значение ALPN в HTTP/1.x listener. Поддержка HTTP/3 в этой ветке подключается отдельно и ещё не входит в стабильную публикацию пакета. Настройка и границы описаны в [руководстве по протоколам](https://server.localzet.com/current/protocols).

## Требования

- PHP 8.1 и новее.
- Composer нужен для установки; ядру runtime не нужны обязательные сторонние PHP-пакеты.
- На Unix для многопроцессного режима рекомендуются `pcntl` и `posix`.
- На Windows поддерживается однопроцессный режим.
- Основная CI-матрица проверяет PHP 8.1–8.5; она не охватывает все сочетания необязательных расширений.

Дополнительные интеграции: `revolt/event-loop`, `localzet/events`, `sockets`, `event`, `ev`, `swoole`, `swow`, Redis и MongoDB. Они добавляют backend событийного цикла, события жизненного цикла, горячую замену и хранилища сессий. Переносимый `Select` работает без Revolt.

## Установка

```sh
composer require localzet/server
```

Для разработки этой ветки в её Git-копии:

```sh
composer install
composer check
composer test:integration
composer release:audit
composer analyze
composer benchmark -- --smoke
```

`composer analyze` выполняет базовую проверку ядра PHPStan уровня 0. Адаптеры Swow и MongoDB исключены из неё: их расширение/пакет не установлены в окружении ядра. Более строгая проверка типов и отдельная проверка этих адаптеров остаются следующими задачами.

Как библиотека, проект не хранит `composer.lock`: приложения фиксируют собственные графы зависимостей. CI один раз разрешает совместимый с PHP 8.1 набор версий для всей матрицы, а еженедельная задача разрешает и проверяет последние допустимые dev-зависимости. Для статического анализа используется PHPStan, а smoke/integration-тесты реализованы PHP-скриптами; PHPUnit не устанавливается, так как текущие тесты его не используют. При рассмотрении обновлений запускайте `composer audit`.

## Поддержка и эксплуатация

- Минимальная заявленная версия — PHP 8.1. CI проверяет Linux и PHP 8.1–8.5; Windows заявлен для однопроцессного режима, но не входит в эту CI-матрицу. Сочетания необязательных расширений и backend-ов требуют отдельной проверки.
- На Unix многопроцессное управление использует `pcntl` и `posix`. Горячее обновление требует PHP 8.4+, флагов
  `close-on-exec` в `ext-sockets` и передачи файловых дескрипторов. PHP 8.1–8.3 работают без горячего обновления;
  перед включением проверьте `php server.php capabilities --json` на целевом сервере.
- Настройте лимиты заголовков, кадров и соединений, а также таймауты под ожидаемый трафик. Доверенные proxy задавайте явно до обработки forwarded-заголовков. TLS завершайте на доверенном edge либо на TLS listener; оркестраторам отправляйте `SIGTERM` для корректного завершения.
- Для взаимной TLS-аутентификации включите `LOCALZET_SSL_VERIFY_PEER=true` и укажите в `LOCALZET_SSL_CAFILE` CA, который выдал клиентские сертификаты. Listener также нужны серверный сертификат и приватный ключ; доступ к ключу должен быть только у системной учётной записи сервиса. Проверка сертификата допускает соединение на уровне TLS, но не заменяет сопоставление клиента с учётной записью и проверку его прав в приложении. Обычные `https://` и `wss://` listeners работают по HTTP/1.1 и не объявляют `h2` через ALPN.
- Опциональный HTTP/2 работает через native-расширение на базе nghttp2 и отдельный TLS listener `h2://`. Его нельзя включить на `https://` или `wss://`, даже если `h2` указан в `LOCALZET_SSL_ALPN_PROTOCOLS`. Соберите расширение и выполните протокольные и TLS integration-проверки командой `sh tests/ext_http2/build-and-test.sh`; руководство по сборке и API находится в [документации расширения](ext/http2/README.ru.md).
- В этой ветке также есть опциональный HTTP/3 через QUIC, расширение на базе ngtcp2/nghttp3/GnuTLS и отдельный UDP listener `h3://`. Пока поддерживается один worker; тела запросов и ответов буферизуются; миграция сетевого адреса, 0-RTT, gRPC, WebTransport, WebSocket поверх HTTP/3 и автоматический `Alt-Svc` не реализованы. Соберите расширение и проверьте его командой `sh tests/ext_http3/build-and-test.sh`; ограничения и API описаны в [руководстве по HTTP/3](ext/http3/README.ru.md).
- Gateway — HTTP/1.x и TCP proxy, а не универсальный API gateway. Используйте доверенные upstream-адреса, проверьте политику forwarded-заголовков и задайте подходящие лимиты соединений и времени.
- Фиксируйте и проверяйте точную версию пакета, используемую приложением. Код для версии 4.x может не работать с версией 7.x; различия описаны в [руководстве по совместимости](https://server.localzet.com/current/compatibility).

## Настройка разработки

Перед отправкой изменений прочитайте [правила участия](.github/CONTRIBUTING_ru.md). В репозитории есть настройки
PhpStorm и VS Code; VS Code рекомендует Intelephense, EditorConfig и Xdebug. Установите dev-зависимости Composer и
запускайте команды из раздела выше или через палитру задач VS Code. Тестовый набор состоит из PHP-скриптов и не
использует PHPUnit.

Для сообщений об уязвимостях используйте [политику безопасности](.github/SECURITY_ru.md). Не публикуйте детали в issue.

## Измерение производительности

`composer benchmark` запускает воспроизводимый микроbenchmark разбора HTTP-запроса и выводит JSON: версию PHP, ОС,
архитектуру, прогрев, число итераций, время, пропускную способность и пиковую память. Для проверки сценария используйте
`composer benchmark -- --smoke`; показатели smoke не являются результатами производительности. Сравнивайте версии на
одинаковых хосте, сборке PHP, расширениях и настройках. Этот тест измеряет только разбор запроса и не характеризует
сквозную пропускную способность, задержку под нагрузкой или ёмкость нескольких воркеров.

## Пример HTTP

```php
<?php

use localzet\Server;
use localzet\Server\Connection\TcpConnection;
use localzet\Server\Protocols\Http\Request;
use localzet\Server\Protocols\Http\Response;

require __DIR__ . '/vendor/autoload.php';

$server = new Server('http://0.0.0.0:8080');
$server->name = 'api';
$server->count = 4;

// Production guardrails are opt-in and can be tuned per endpoint.
$server->maxRequests = 10_000;
$server->maxLifetime = 3600;
$server->maxMemory = 256 * 1024 * 1024;
$server->maxConnections = 10_000;
$server->idleTimeout = 60;
$server->frameTimeout = 15;
$server->tlsHandshakeTimeout = 10;

$server->onMessage = static function (TcpConnection $connection, Request $request): void {
    $connection->send(new Response(200, [
        'Content-Type' => 'application/json; charset=utf-8',
    ], json_encode([
        'ok' => true,
        'path' => $request->path(),
    ], JSON_THROW_ON_ERROR)));
};

Server::runAll();
```

HTTP keep-alive и `Connection: close` обрабатываются протоколом и транспортом. Приложению не нужно закрывать каждое обычное HTTP-соединение вручную.

## Взаимная TLS-аутентификация

HTTPS listener использует TLS stream context PHP. Чтобы требовать клиентский сертификат от доверенного CA, задайте сертификат и ключ сервера, а также CA клиентов до запуска процесса:

```sh
export LOCALZET_SSL_CERT=/etc/localzet/server.pem
export LOCALZET_SSL_CERT_KEY=/etc/localzet/server.key
export LOCALZET_SSL_VERIFY_PEER=true
export LOCALZET_SSL_CAFILE=/etc/localzet/client-ca.pem
php server.php start
```

Во время TLS handshake клиент должен предъявить сертификат и соответствующий приватный ключ. Подключения без клиентского сертификата или с цепочкой от недоверенного CA отклоняются до вызова `onConnect` и HTTP-обработчика. На TLS listener `onConnect` вызывается только после успешного handshake. Защитите приватный ключ сервера и передавайте ключи клиентов через штатное хранилище секретов. Эта настройка проверяет цепочку сертификатов; сопоставление сертификата с пользователем приложения и проверку прав настраивайте отдельно.

## Управление процессами

Используйте тот же входной файл для управления master-процессом:

```bash
php server.php start
php server.php start -d
php server.php status
php server.php status --json
php server.php connections
php server.php connections --json
php server.php reload
php server.php reload -g
php server.php upgrade
php server.php capabilities
php server.php capabilities --json
php server.php restart
php server.php restart -g
php server.php stop
php server.php stop -g
php server.php version
php server.php help
```

`reload` последовательно заменяет воркеры: следующий заменяется после восстановления предыдущего. `reload -g` ожидает завершения соединений. Воркеры наследуют уже загруженные master-процессом определения, поэтому reload не перечитывает весь код master.

`upgrade` обновляет код на поддерживаемых Unix-системах: master выполняет `pcntl_exec()` с сохранением PID, восстанавливает lock и слушающие сокеты через аутентифицированную передачу дескрипторов `SCM_RIGHTS`, перечитывает bootstrap приложения и последовательно заменяет старые воркеры. При изменении набора слушающих сокетов используйте `restart -g`.

`capabilities [--json]` показывает возможность горячего обновления и доступные backend событийного цикла. Для горячего обновления нужен PHP 8.4+; явно выбранный недоступный backend вызывает ошибку.

Параллельные `start` защищены стартовым `flock`. Внешний `SIGTERM`, используемый Docker/systemd/Kubernetes, включает корректное завершение соединений; `SIGINT` — быструю остановку.

## Отдача файлов по HTTP

`Response::withFileForRequest()` поддерживает HTTP-кеширование и диапазоны:

```php
$connection->send(
    (new Response())->withFileForRequest($request, __DIR__ . '/public/archive.zip')
);
```

Поддерживаются `HEAD`, `ETag` / `If-None-Match`, `Last-Modified` / `If-Modified-Since`, `If-Match`, `If-Unmodified-Since`, один байтовый диапазон и `If-Range`. Большие файлы передаются потоком с backpressure. Multipart-диапазоны пока не реализованы.

Глобальные ограничения HTTP-запросов:

```php
use localzet\Server\Protocols\Http;
use localzet\Server\Protocols\Http\Request;

Http::maxHeaderLength(16 * 1024);
Http::maxHeaderCount(100);
Request::$maxMultipartParts = 256;
```

По умолчанию multipart-запрос может содержать не более 1 024 частей. Уменьшите `Request::$maxMultipartParts` под
потребности приложения; превышение лимита вызывает `LengthException` при первом разборе тела запроса. Парсер также
обрабатывает `Expect: 100-continue`, проверяет HTTP/1.1 `Host`, отклоняет неоднозначный framing и принимает корректные
дополнительные методы, включая WebDAV.

## Gateway

Начиная с линии 6.4 отдельный программируемый шлюз предоставляет:

- `Upstream` / `UpstreamPool`: взвешенный round-robin, least-connections и случайный выбор.
- Пассивный карантин и активные TCP-проверки состояния.
- TCP-проксирование с backpressure и переключением при ошибке подключения.
- Потоковое HTTP/1.x reverse proxy, маршрутизацию по host и префиксу пути, переписывание пути, `Forwarded`/`X-Forwarded-*`, upstream keep-alive и WebSocket Upgrade.
- Повторные попытки до установления upstream-соединения; данные, которые уже мог принять backend, автоматически не повторяются.

Интеграционные тесты проверяют переключение с недоступного первого backend, побайтовую передачу L4, потоковые тела, chunked-запросы, keep-alive и туннелирование WebSocket.

## Автор, лицензия и документы

GNU AGPL v3 или новее, см. [LICENSE](LICENSE). Документация: https://server.localzet.com.

Copyright © 2016-2026 [Localzet Group](https://www.localzet.com/). All rights reserved. Сохраняются исходные уведомления авторов и лицензии сторонних компонентов; см. [.github/AUTHORS.md](.github/AUTHORS.md). Уязвимости сообщайте согласно [.github/SECURITY_ru.md](.github/SECURITY_ru.md).
