# Localzet Server

[English documentation](README.md)

Событийный runtime на PHP для долгоживущих TCP-, UDP-, WebSocket- и HTTP-сервисов. HTTP/1.1, HTTP/2 и HTTP/3 работают на одном HTTPS-адресе; для внутренних backend-ов доступен обычный HTTP.

## Возможности

- Один listener `https://` для HTTP/1.1 и HTTP/2 поверх TCP, а также HTTP/3 поверх QUIC/UDP. Нативные расширения HTTP/2 и HTTP/3 устанавливаются отдельно; клиент согласует доступный транспорт. HTTP/3 обнаруживается через `Alt-Svc`, когда TLS-политика listener-а совместима с QUIC.
- Обычный `http://` без TLS, включая HTTP/1.1 и опциональный h2c prior knowledge. Reverse proxy, например Traefik, не обязателен: он может передавать незашифрованный HTTP на закрытый backend listener.
- Опциональная неблокирующая потоковая передача тела запроса и ответа с конечными очередями, backpressure, trailers и отменой для HTTP/1.1, HTTP/2 и HTTP/3. Существующие callbacks полных запросов сохраняются.
- Корректное завершение HTTP/2 и HTTP/3 соединений через GOAWAY, а также TCP, UDP, WebSocket, таймеры, многопроцессные workers, lifecycle hooks и управление runtime.
- gRPC-сервер поверх HTTP/2 для unary, client-streaming, server-streaming и bidirectional-streaming вызовов. Обработчики приложения получают сериализованные protobuf-байты; генератор сервисов не входит в пакет.
- Raw QUIC и асинхронный HTTP/3 client API описаны отдельно от HTTP listener-а.

Для HTTP/3 нужны TLS 1.3 и совместимая TLS-политика QUIC. Нативные расширения собираются под используемый PHP ABI. Ядро runtime не требует сторонних PHP-пакетов.

См. [руководство по протоколам](https://server.localzet.com/current/protocols), [установку](https://server.localzet.com/current/installation), [gRPC](ext/http2/GRPC.md), заметки по нативным расширениям [HTTP/2](ext/http2/README.ru.md) и [HTTP/3/QUIC](ext/http3/README.ru.md), а также [список изменений](CHANGELOG.md).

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

Для локальной разработки и проверки релиза:

```sh
composer install
composer check
composer test:all
composer test:integration
composer release:audit
composer analyze
composer benchmark -- --smoke
sh tests/ext_http2/build-and-test.sh
sh tests/ext_http3/build-and-test.sh
```

`composer analyze` выполняет базовую проверку ядра PHPStan уровня 0. Адаптеры Swow и MongoDB исключены из неё: их расширение/пакет не установлены в окружении ядра. Более строгая проверка типов и отдельная проверка этих адаптеров остаются следующими задачами.

Как библиотека, проект не хранит `composer.lock`: приложения фиксируют собственные графы зависимостей. CI один раз разрешает совместимый с PHP 8.1 набор версий для всей матрицы, а еженедельная задача разрешает и проверяет последние допустимые dev-зависимости. Для статического анализа используется PHPStan, а smoke/integration-тесты реализованы PHP-скриптами; PHPUnit не устанавливается, так как текущие тесты его не используют. При рассмотрении обновлений запускайте `composer audit`.

## Поддержка и эксплуатация

- Требуется PHP 8.1+. Linux CI проверяет PHP 8.1–8.5; Windows поддерживается в однопроцессном режиме, но не входит в эту CI-матрицу. Сочетания нативных расширений и event loop проверяйте на целевой среде.
- Для многопроцессного режима Unix используются `pcntl` и `posix`. Горячее обновление требует PHP 8.4+, `ext-sockets`, флагов close-on-exec и передачи файловых дескрипторов. Перед использованием проверьте `php server.php capabilities --json`.
- Настройте лимиты заголовков, кадров, соединений и потоковых очередей под нагрузку приложения. Явно задайте доверенные proxy до чтения forwarded IP. Для backend за Traefik используйте `http://`; для прямого HTTPS/HTTP/3 откройте TCP и UDP на порту listener-а. Для graceful shutdown отправляйте `SIGTERM`.
- Взаимная TLS-аутентификация настраивается через TLS stream context PHP: задайте `LOCALZET_SSL_VERIFY_PEER=true` и `LOCALZET_SSL_CAFILE`. Проверка клиентского сертификата не заменяет сопоставление его identity с учётной записью и проверку прав.
- Для HTTP/2 нужен nghttp2 1.41+, для HTTP/3 — ngtcp2 1.11+, nghttp3 1.8+ и GnuTLS 3.8+. HTTP/3 отключается, если QUIC endpoint не может применить заданную TLS-политику; HTTPS поверх TCP продолжает работать.
- Встроенный gateway обслуживает HTTP/1.x reverse proxy и raw TCP proxy. Это не универсальный API gateway. Используйте доверенные upstream-адреса и задавайте лимиты соединений и времени.
- Состояние worker-а локально его процессу, пока приложение не использует общее хранилище или IPC. После падения worker-а состояние соединений из памяти не восстанавливается; graceful drain ограничен timeout остановки.

`onHttpStreamRequest` получает запрос после разбора заголовков. `read($maxBytes)` возвращает доступные байты, пустую строку при временном отсутствии данных и `null` в конце тела. `write($bytes)` сообщает число принятых транспортом байтов; при нуле дождитесь `onWritable()` и повторите запись остатка. HTTP/2 и HTTP/3 возвращают receive credit по мере чтения тела приложением. HTTP/1 приостанавливает чтение сокета, когда конечная очередь тела заполнена.

`localzet\Server\Protocols\Grpc\Server` поддерживает четыре формы RPC поверх HTTP/2, identity encoding и сериализованные protobuf payloads. Приложение отвечает за авторизацию, сериализацию protobuf и политику обработчиков. Примеры и границы поддержки приведены в [руководстве gRPC](ext/http2/GRPC.md).

## Настройка разработки

Перед отправкой изменений прочитайте [правила участия](.github/CONTRIBUTING_ru.md). В репозитории есть настройки
PhpStorm и VS Code; VS Code рекомендует Intelephense, EditorConfig и Xdebug. Установите dev-зависимости Composer и
запускайте команды из раздела выше или через палитру задач VS Code. Тестовый набор состоит из PHP-скриптов и не
использует PHPUnit.

Для сообщений об уязвимостях используйте [политику безопасности](.github/SECURITY_ru.md). Не публикуйте детали в issue.

## Измерение производительности

`composer benchmark` запускает воспроизводимый микроbenchmark разбора HTTP-запроса и выводит JSON: версию PHP, ОС,
архитектуру, прогрев, число итераций, время, пропускную способность и пиковую память. Для проверки сценария используйте
`composer benchmark -- --smoke`; показатели smoke не являются результатами производительности. Для воспроизводимых измерений используйте один и тот же хост, сборку PHP, расширения и настройки. Этот тест измеряет только разбор запроса и не характеризует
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

// Необязательные пороги обновления воркеров.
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

Пример рассчитан на Unix с управляющим master-процессом и воркерами. `maxRequests` считает обработку сообщений каждым воркером (не только успешные HTTP-ответы); `maxLifetime` задаётся в секундах. `maxMemory` — порог памяти, выделенной PHP, в байтах (`memory_get_usage(true)`), а не жёсткий предел RSS или контейнера. Время жизни и память проверяются примерно раз в секунду; достижение включённого порога запускает корректное завершение воркера для его замены. Значение `0` отключает соответствующий лимит.

В однопроцессном режиме (Windows или PHP без `pcntl_fork`) настройка `count` не создаёт несколько воркеров, а достижение порога завершает работу сервера вместо замены воркера. Если сервис должен работать непрерывно в этом режиме, оставьте эти лимиты выключенными либо предусмотрите перезапуск внешним supervisor-ом.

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

## Регистрация внешних протоколов

Внешние кодеки регистрируются при запуске приложения через `localzet\Server\Protocols\ProtocolRegistry`. Реестр разделяет принимающую и исходящую роли и транспорт (`tcp`, `ssl`, `udp` либо `unix` для listener-ов). Сам реестр не реализует протокол.

```php
use localzet\Server\Protocols\ProtocolRegistry;

ProtocolRegistry::register('my-protocol', 'tcp', MyServerCodec::class, MyClientCodec::class);
$server = new \localzet\Server('my-protocol://127.0.0.1:9000');
```

Явно регистрируемые кодеки реализуют `ProtocolInterface`. Встроенные схемы и исторический поиск классов сохраняются. Регистрация производится до создания endpoint-ов и fork воркеров. Клиентские псевдонимы для Unix пока не поддерживаются: используется `unix://` с явным назначением кодека. Для QUIC необходима отдельная реализация транспорта.

## Управление процессами

Используйте тот же входной файл для управления master-процессом:

```bash
php server.php start
php server.php start -d
php server.php start --daemon
php server.php status
php server.php status --json
php server.php connections
php server.php connections --json
php server.php reload
php server.php reload -g
php server.php reload --graceful
php server.php upgrade
php server.php capabilities
php server.php capabilities --json
php server.php restart
php server.php restart -g
php server.php restart --graceful
php server.php stop
php server.php stop -g
php server.php stop --graceful
php server.php version
php server.php help
```

Короткие флаги `-d` и `-g` также доступны как `--daemon` и `--graceful`.
Для запуска статусной панели установите необязательный `localzet/console` (требуется PHP 8.4.1+) и добавьте
в тот же входной файл после настройки серверов:

```php
$arguments = $_SERVER['argv'] ?? ($argv ?? []);
$watchStatus = ($arguments[1] ?? null) === 'status'
    && (in_array('--watch', $arguments, true) || in_array('--live', $arguments, true));

if ($watchStatus) {
    if (!class_exists(\localzet\Console::class)) {
        fwrite(STDERR, "Install localzet/console on PHP 8.4.1+ to use status --watch.\n");
        exit(2);
    }

    $console = new \localzet\Console(['name' => 'Localzet Server'], false);
    $console->add(new \localzet\Console\Commands\StatusCommand());
    exit($console->run());
}

\localzet\Server::runAll();
```

Панель Console запускается только по `status --watch` или совместимому `status --live`; остальные команды и обычный
вывод `status` остаются в CLI сервера. Используйте тот же entrypoint, которым был запущен master, чтобы панель читала
его снимок состояния. JSON-режим для мониторинга (`status --json`) не требует Console.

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

## Транспортные контракты

Исторический абстрактный класс `ConnectionInterface` и существующие callbacks send/close сохраняются. Прикладные модули могут использовать интерфейсы возможностей в `localzet\Server\Transport`:

- `EndpointInterface` — адреса и закрытие endpoint-а; общий для TCP, UDP и HTTP/3.
- `ByteStreamInterface` — упорядоченные байты, raw send, пауза и возобновление чтения, размеры очередей и graceful end; реализован TCP и async TCP (включая TLS и Unix stream).
- `DatagramEndpointInterface` — явная отправка без кодека `sendDatagram(string): bool` и `getMaxDatagramSize()`; реализован UDP и async UDP. Пустая датаграмма допустима, а AsyncUDP отбрасывает слишком большую входящую датаграмму целиком, не передавая кодеку усечённые данные.

- `MultiplexedConnectionInterface` и `MultiplexedStreamInterface` — контракты независимых логических потоков, частичной записи, готовности чтения/записи, FIN, сброса и отмены приёма. Это точки расширения, а не утверждение о поддержке generic QUIC в текущем нативном HTTP/3 endpoint-е. Вспомогательный класс идентификаторов QUIC-потоков моделирует четыре типа потоков RFC 9000 и требует 64-битного PHP.

Успешная отправка не означает подтверждения доставки удалённым приложением. HTTP/3 предоставляет только общий endpoint-контракт: его API ответов пока не является универсальным API QUIC streams или raw QUIC datagrams.

## Gateway

Начиная с линии 6.4 отдельный программируемый шлюз предоставляет:

- `Upstream` / `UpstreamPool`: взвешенный round-robin, least-connections и случайный выбор.
- Пассивный карантин и активные TCP-проверки состояния.
- TCP-проксирование с backpressure по свободной ёмкости очереди получателя и переключением при ошибке подключения. Чтение ограничено доступным местом в очереди записи (для буферизованной передачи нужен положительный `maxSendBufferSize`). При отказе отправки уже прочитанного блока оба соединения закрываются, чтобы не продолжать усечённый поток. `RawStreamRelay::attach($source, $destination)` доступен другим raw TCP relay: устанавливает callbacks передачи и управления потоком, но не управляет владением и закрытием соединений.
- Потоковое HTTP/1.x reverse proxy, маршрутизацию по host и префиксу пути, переписывание пути, `Forwarded`/`X-Forwarded-*`, upstream keep-alive и WebSocket Upgrade.
- Повторные попытки до установления upstream-соединения; данные, которые уже мог принять backend, автоматически не повторяются.

Интеграционные тесты проверяют переключение с недоступного первого backend, побайтовую передачу L4, потоковые тела, chunked-запросы, keep-alive и туннелирование WebSocket.

## Автор, лицензия и документы

GNU AGPL v3 или новее, см. [LICENSE](LICENSE). Документация: https://server.localzet.com.

Copyright © 2016-2026 [Localzet Group](https://www.localzet.com/). All rights reserved. Сохраняются исходные уведомления авторов и лицензии сторонних компонентов; см. [.github/AUTHORS.md](.github/AUTHORS.md). Уязвимости сообщайте согласно [.github/SECURITY_ru.md](.github/SECURITY_ru.md).
