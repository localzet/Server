<!-- Copyright © 2016-2026 Localzet Group. All rights reserved. -->
<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->

# Нативная привязка HTTP/2

В этом каталоге находится необязательное PHP-расширение, которое оборачивает одну серверную сессию nghttp2. Адаптер Server использует его для согласования HTTP/2 на общем listener-е `https://` и для приёма h2c prior knowledge на `http://`; само расширение не открывает сокеты, не выполняет TLS, не выбирает ALPN и не управляет event loop.

## Требования и сборка

- Заголовки PHP development для ABI PHP, под которым будет работать процесс (PHP 8.1 или новее).
- `phpize`, C-компилятор, `pkg-config` и заголовки nghttp2 (libnghttp2 1.41 или новее).

Обычная сборка PHP-расширения:

```sh
cd ext/http2
phpize
./configure --enable-localzet-http2
make
php -dextension="$PWD/modules/localzet_http2.so" -r 'var_dump(class_exists(Localzet\\Server\\Native\\Http2Session::class));'
```

Тесты протокольной совместимости используют одноразовый официальный PHP-контейнер и заголовки nghttp2:

```sh
sh tests/ext_http2/build-and-test.sh
```

Скрипт собирает расширение и nghttp2-клиент, проверяет протокольный обмен и запускает Server с TLS listener-ом `https://`. Live-тест проверяет согласование ALPN `h2`, несколько потоков, отложенные ответы не по порядку и ответы размером 512 КиБ при `close()` и `end()`. После проверки сценарий удаляет сгенерированные файлы сборки.

## PHP API

```php
use Localzet\Server\Native\Http2Session;

$session = new Http2Session([
    'max_header_bytes' => 64 * 1024,
    'max_body_bytes' => 10 * 1024 * 1024,
    'max_streams' => 100,
    'max_buffered_bytes' => 32 * 1024 * 1024,
    'max_output_bytes' => 16 * 1024 * 1024,
    'max_input_bytes' => 64 * 1024,
]);

foreach ($session->receive($tcpBytes) as $request) {
    $session->submitResponse($request['stream_id'], 200, ['content-type' => 'text/plain'], 'ok');
}
$wireBytes = $session->drain(65536);
```

`receive()` принимает один ограниченный фрагмент байтов и возвращает только полностью полученные запросы. В каждом запросе есть `stream_id`, `method`, `scheme`, `authority`, `path`, карта `headers` со значениями-массивами (повторяющиеся поля сохраняются), отдельная карта `trailers` и полностью буферизованное тело. `submitResponse()` принимает финальный статус, проверенные заголовки и одно буферизованное тело ответа. `drain($maxBytes)` возвращает не больше запрошенного числа байтов и сохраняет остаток внутри сессии. `isClosed()` показывает фатальную ошибку сессии; сброс отдельного потока сам по себе не закрывает соединение.

`hasPendingResponses()` остаётся `true`, пока отправленный ответный поток не завершён, в том числе когда HTTP/2 flow control временно не позволяет `drain()` вернуть байты. Продолжайте читать соединение, чтобы получить `WINDOW_UPDATE`, и вызывайте `drain()` после новых данных. Пустой результат `drain()` сам по себе не означает, что ответ завершён.

Все лимиты конечные. Значения по умолчанию приведены выше. `max_streams` не может превышать 10 000; размер тела каждого запроса и ответа ограничен `max_body_bytes`; буферы запросов, ответов и ожидающих отправки кадров совместно ограничены `max_buffered_bytes`, а для выходных кадров действует отдельный предел `max_output_bytes`. Некорректный или превышающий лимит поток сбрасывается. Фатальная ошибка framing или превышение лимита вывода закрывает нативную сессию.

## Граница интеграции

Адаптер Server управляет неблокирующим чтением и записью, TLS и ALPN, сессией на соединение и передачей запросов обработчику. Используйте `https://host:port`: TLS согласует HTTP/2, если расширение загружено и клиент его поддерживает, иначе работает HTTP/1.1. Обычный `http://host:port` также принимает h2c prior knowledge при загруженном расширении. Схема `h2://` сохранена. Обычный `receive()`/`submitResponse()` API нативной сессии по-прежнему буферизует тело; адаптер Server также использует streaming API расширения для ограниченных очередей тела запроса и ответа, возврата flow-control credit, trailers, reset потоков и graceful GOAWAY. gRPC-сервер реализован на PHP поверх этого адаптера: он передаёт сериализованные protobuf-байты и поддерживает identity encoding. В пакет не входят gRPC-клиент, генератор кода, reflection, health checks, gRPC-Web и gRPC поверх HTTP/3. Перед production-развёртыванием проверьте лимиты на целевом окружении и соберите live integration на используемых PHP ABI и nghttp2. См. [границы gRPC](GRPC.md).
