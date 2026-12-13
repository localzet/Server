# Нативное расширение HTTP/3 для Localzet Server

Copyright © 2016-2026 Localzet Group. All rights reserved.

Необязательное PHP-расширение добавляет HTTP/3 поверх QUIC к тому же listener-у `https://`, который обслуживает HTTP/1.1 и HTTP/2. Отдельной схемы listener-а для HTTP/3 нет. ngtcp2 обрабатывает QUIC, nghttp3 — HTTP/3 и QPACK, GnuTLS обеспечивает TLS 1.3. Требуется PHP 8.1 или новее.

Когда загружено `localzet_http3` и TLS-политика совместима с расширением, Server связывает TCP и UDP сокеты с одним адресом и портом. HTTPS-клиенты согласуют HTTP/2 или HTTP/1.1 через TLS; HTTP/3 работает по QUIC/UDP. HTTPS-ответы автоматически объявляют HTTP/3 через `Alt-Svc`, если приложение не задало этот заголовок само. Клиент может сначала подключиться по HTTP/2 или HTTP/1.1 и перейти на HTTP/3 при следующем запросе. Если UDP недоступен, TCP протоколы продолжают работать.

## Сборка

Установите заголовочные файлы PHP, `phpize`, C-компилятор, pkg-config и dev-пакеты ngtcp2 не ниже 1.11.0, crypto backend ngtcp2 для GnuTLS не ниже 1.11.0, nghttp3 не ниже 1.8.0 и GnuTLS не ниже 3.8.0. Проверенная сборка использовала Debian trixie, ngtcp2 1.11, nghttp3 1.8, GnuTLS 3.8.9 и PHP 8.5.

Из этого каталога соберите и установите расширение:

```sh
phpize
./configure --enable-localzet-http3
make
make install
```

Включите `localzet_http3` в конфигурации целевой PHP-системы. Расширение не требуется для HTTP/1.x, HTTP/2 или обычного незашифрованного HTTP; Composer его не собирает. На listener-е `http://` HTTP/1.1 остаётся стандартным режимом; при загруженном `localzet_http2` клиенты также могут подключаться через h2c prior knowledge. HTTP/3 всегда требует TLS 1.3 поверх QUIC и доступен только на `https://`.

## API endpoint

```php
$endpoint = new Localzet\Server\Native\Http3Endpoint([
    'certificate' => '/path/to/fullchain.pem',
    'private_key' => '/path/to/private-key.pem', // необязательно; по умолчанию путь сертификата
    'private_key_password' => '...',              // необязательно
]);

$endpoint->receive($datagram, $remoteAddress, $localAddress);
$events = $endpoint->pollEvents();
$endpoint->submitResponse($connectionId, $streamId, 200, ['content-type' => 'text/plain'], 'ok');
$outbound = $endpoint->drainOutput();
$timeout = $endpoint->nextTimeout();
$endpoint->handleTimeout();
$endpoint->closeConnection($connectionId);
```

Адреса задаются как `IPv4:порт` или `[IPv6]:порт`. `receive()` нужны адрес клиента и локальный адрес сокета, чтобы ngtcp2 мог сформировать сетевой путь. `drainOutput()` атомарно возвращает всю текущую очередь элементами `address` и `datagram`. Её нужно опустошать до приёма следующего пакета; лимит применяется ко всей очереди endpoint-а.

`pollEvents()` возвращает события в порядке возникновения. Завершённый handshake создаёт событие `connected`. Полностью принятый запрос создаёт `request` с полями `connection_id`, `stream_id`, `method`, `scheme`, `authority`, `path`, `headers`, `trailers`, `body` и `remote_address`. Значения заголовков и трейлеров представлены списками строк. При завершении соединения выдаётся `closed` с его идентификатором, адресом клиента и причиной. `nextTimeout()` возвращает число секунд до ближайшего таймера относительно монотонных часов или `null`, если таймеров нет.

`submitResponse()` принимает один итоговый статус от 200 до 599, ассоциативный массив заголовков (значения — строки или списки строк) и буферизованное тело. Тело ответа хранится до уведомления nghttp3 о закрытии потока. Тело запроса также полностью буферизуется до выдачи события.

## Лимиты

Лимиты конечны и настраиваются целыми числами (кроме `max_body_bytes`, который может быть равен нулю).

| Параметр | По умолчанию | Жёсткий максимум / область действия |
| --- | ---: | --- |
| `max_connections` | 1024 | 8192 соединения endpoint-а |
| `max_half_open_connections` | 128 | не может быть больше `max_connections` |
| `max_streams` | 100 | 10 000 клиентских двунаправленных ID потоков за время жизни соединения |
| `max_header_bytes` | 16 КиБ | 1 МиБ на запрос |
| `max_header_count` | 100 | 4096 полей на запрос |
| `max_body_bytes` | 1 МиБ | 64 МиБ на запрос или ответ |
| `max_buffer_bytes` | 8 МиБ | 128 МиБ на соединение; также есть общий предел 128 МиБ для тел и заголовков endpoint-а |
| `idle_timeout_ms` | 30 000 | 24 часа |
| `max_output_bytes` | 1 МиБ | 1 МиБ на всю ожидающую очередь endpoint-а |

Для потокового тела запроса `max_body_bytes` ограничивает суммарное число принятых байтов, даже если приложение уже читает части тела. Очередь приёма отдельно ограничена `max_buffer_bytes` и управлением транспортным потоком. Потоковое тело ответа имеет такой же суммарный лимит на ответ.

До проверки адреса клиента QUIC-библиотека ограничивает усиление исходящего трафика. Если ngtcp2 требует проверить адрес, endpoint отправляет stateless Retry с токеном, привязанным к адресу клиента и действующим 10 минут. Для подписи токенов endpoint создаёт случайный секрет и очищает его при уничтожении. Входящие пакеты сопоставляются соединению по destination Connection ID и адресу клиента. Пределы на общее число и количество незавершённых соединений ограничивают состояние endpoint-а. Для QPACK размер динамической таблицы и число блокируемых потоков установлены в ноль. Некорректный или слишком большой ввод отклоняется без передачи ошибки парсера PHP-обработчику.

## Поддерживаемая область и ограничения

- Состояние QUIC-соединений принадлежит одному worker-у на listener. Остальные настроенные worker-ы продолжают принимать TCP-соединения HTTP/1.1 и HTTP/2.
- TLS ограничен версией 1.3 и ALPN `h3`; возобновление TLS-сессии и 0-RTT не поддерживаются.
- Прямой нативный endpoint API буферизует полные тела запросов и строки ответов. Адаптер Server также поддерживает потоковую передачу тел HTTP-запросов и ответов через `onHttpStreamRequest` с конечными очередями; см. общее руководство по протоколам.
- Миграция клиентского IP-адреса или порта не поддерживается. Датаграммы с неизвестного сетевого пути отбрасываются; после смены адреса клиенту нужно переподключиться с прежнего пути.
- При корректной остановке новые QUIC-соединения не принимаются; HTTP/3 отправляет GOAWAY, а UDP-сокет продолжает обслуживать принятые потоки. Подтверждение доставки транспортом не означает, что приложение клиента уже прочитало ответ: соединение остаётся активным до закрытия клиентом либо общего срока остановки (`Server::$stopTimeout`). Для этой возможности необходимо пересобрать расширение.
- Не реализованы 0-RTT, gRPC, WebTransport и WebSocket поверх HTTP/3. По умолчанию путь фиксирован; опциональная миграция одного семейства описана ниже. HTTPS-ответы автоматически объявляют `Alt-Svc`, если его не переопределило приложение; автоматическое объявление и QUIC-сокет отключаются при несовместимой TLS-политике. Нативный endpoint использует один серверный сертификат и ключ; проверка клиентских сертификатов, пользовательские хранилища доверия, проверка отпечатков и произвольные параметры OpenSSL пока не поддерживаются. Например, `ssl.verify_peer=true` или `ssl.SNI_server_certs` оставляют доступным HTTPS по TCP.
- Для публичного HTTPS listener-а должны быть доступны TCP и UDP на одном порту. Если UDP недоступен, клиенты продолжают использовать HTTP/1.1 или HTTP/2 поверх TCP.

## Проверки

Нативная сборка и локальный HTTP/3 POST round trip через curl проверены в Debian trixie с TLS 1.3 и ALPN `h3`. Скрипт `tests/ext_http3/build-and-test.sh` собирает оба нативных расширения и проверяет HTTP/1.1, HTTP/2 и HTTP/3 на одном HTTPS listener-е, а также HTTP/1.1 и h2c на одном незашифрованном listener-е. Проверяются общий TCP/UDP порт, несколько TCP worker-ов при одном QUIC worker-е, TLS и обязательность сертификата, одновременная обработка запроса при медленном чтении ответа размером 1 МиБ, 640 HTTP/3-запросов сериями по 64 при параллелизме до 16, потеря/перестановка/повреждение датаграмм, Retry-токены, CID routing, минимальный размер Initial, некорректные пакеты, idle timeout и anti-amplification. Скрипт `tests/ext_http3/fuzz-nghttp3.sh` собирает nghttp3 v1.12.0 из закреплённого upstream commit `8e3523d04bec12cc1fbfd6018d2dc0ef4210148d` с AFL++, AddressSanitizer и UndefinedBehaviorSanitizer и fuzz-ит HTTP/3 frames и static QPACK входы. Для него нужны `afl++`, Git, Autotools, libtool, `libclang-rt-dev`, `pkg-config` и C toolchain; длительность по умолчанию — 120 секунд, её можно изменить через `HTTP3_FUZZ_SECONDS`. Этот parser harness не fuzz-ит зашифрованные QUIC-датаграммы, TLS handshake, callback glue PHP-расширения или полный жизненный цикл соединения. CI запускает 60-секундный fuzz smoke и сохраняет артефакты при сбое. Скрипт `tests/ext_http3/build-abi.sh` проверяет жизненный цикл и некорректные данные без HTTP/3-capable curl. В CI интеграция также проверяется с UndefinedBehaviorSanitizer. Эти проверки дают свидетельства совместимости и выбранных сценариев отказа, но не доказывают готовность к любой production-конфигурации или платформе.

## Экспериментальный raw QUIC endpoint

Расширение дополнительно предоставляет `Localzet\Server\Native\QuicEndpoint` с явным `alpn`, отличным от HTTP/3. Используется общий QUIC/TLS-транспорт без создания nghttp3-соединения. `pollEvents()` возвращает событие `stream` после FIN ограниченного входящего клиентского потока (`connection_id`, `stream_id`, `bidirectional`, `data`, `remote_address`). `submitStream($connectionId, $streamId, $data)` отправляет один ограниченный ответ и FIN на завершённом клиентском двунаправленном потоке. Клиентские однонаправленные потоки доступны только для приёма. `openStream($connectionId, $bidirectional = true)` открывает серверный поток и возвращает ID либо null при исчерпании кредита peer-а. `submitStream` также отправляет один ограниченный блок и FIN на локально открытом потоке. На серверном bidi-потоке можно независимо получить ответ. Буфер отправки сохраняется до закрытия потока; входящий FIN его не освобождает. `beginDrain()` запрещает новые соединения, но не новые потоки уже существующих соединений. Это экспериментальный буферизованный нативный API, а не streaming API, listener `quic://` или реализация PHP-контрактов мультиплексирования. Действуют существующие настройки сертификатов и лимитов. Интеграционный тест использует независимый aioquic.

Для инкрементального приёма задайте `streaming_receive` целым числом `1`. Событие `stream_data` содержит `offset`, `fin` и `data`, включая пустой FIN. `max_body_bytes` становится начальным окном приёма потока, а не лимитом всей передачи; окно соединения задаёт `max_buffer_bytes`. `pollEvents()` передаёт владение очередью байтов приложению и возвращает транспортный кредит. Приложение должно обрабатывать полученные порции без неограниченного накопления. В этом режиме допускается однократная буферизованная отправка до входящего FIN; инкрементальная запись описана ниже. Сохраняются конечный lifetime limit потоков и общий лимит очереди событий.

`writeStream(connectionId, streamId, data)` инкрементально принимает префикс в пределах `max_body_bytes` и свободного бюджета соединения/endpoint-а. На поток удерживается не более одного неизменяемого неподтверждённого блока; `0` означает backpressure. После полного ACK блока создаётся событие `stream_writable`. При исчерпании общего бюджета другими потоками может потребоваться повтор при других событиях прогресса; это пока не полноценная подписка на готовность. `finishStream` запрашивает FIN после ранее принятых байтов. Нельзя смешивать однократный `submitStream` с инкрементальной записью на одном потоке. Транспортный ACK не означает чтение удалённым приложением.

`resetStream(connectionId, streamId, applicationErrorCode = 0)` отменяет запись через RESET_STREAM, `stopReceiving(...)` отменяет приём через STOP_SENDING. Уже переданные или поставленные в очередь события приёма не отзываются. Входящий RESET_STREAM создаёт `stream_reset`, окончательное закрытие транспортного потока — `stream_closed`, оба с `error_code` и `error_set`. API ngtcp2 1.11 не предоставляет отдельный callback входящего STOP_SENDING; закрытие записи определяется по результату записи или закрытию потока. Отменённый буфер записи сохраняется до ACK либо окончательного закрытия потока.

Для буфера чтения на стороне приложения задайте `manual_receive_credit` целым числом `1` вместе с `streaming_receive=1`. `pollEvents()` передаёт данные без возврата кредита. Вызывайте `consumeStream(connectionId, streamId, bytes)` только после чтения или отбрасывания соответствующего числа выданных байтов. Разрешено частичное потребление; превышение выданного кредита или его повторное использование отвергается. Непрочитанные выданные байты учитываются в общем лимите endpoint-а; учёт сохраняется после закрытия потока до потребления или закрытия соединения. После закрытия соединения учёт удаляется и дальнейшие вызовы consume отвергаются. По умолчанию сохраняется автоматический возврат кредита.

## PHP API мультиплексированного транспорта

`localzet\Server\Transport\Quic\QuicServerEngine` реализует `PacketEngineInterface` и включает явный кредит приёма. `onConnection` получает `QuicConnection`, реализующий `MultiplexedConnectionInterface`; `onStream` получает `QuicStream`, реализующий `MultiplexedStreamInterface`. `read(n)` возвращает байты, пустую строку при would-block либо null при EOF; ошибки сброса выбрасываются после чтения буфера. `write()` принимает префикс, `getWritableBytes()` запрашивает доступный локальный бюджет. Вызывайте `dispatchEvents()` при приёме и таймауте, а для асинхронных действий приложения подключите `onProgress` к `DatagramTransportRuntime::flushOutput()` и `refreshTimeout()`. Это серверные объекты над сокетом вызывающей стороны, пока без интеграции с фасадом listener-а `Server`. Нативная запись остаётся одноблочной, лимиты потоков — конечными lifetime limits.

## Listener Server

`new localzet\Server('quic://127.0.0.1:4433', ['ssl' => ['local_cert' => $cert, 'local_pk' => $key], 'quic' => ['alpn' => 'my-protocol/1']])` привязывает UDP-сокет и создаёт raw QUIC endpoint в worker-е. Используйте `onQuicConnection`, `onQuicStream`, `onQuicClose`, `onQuicError` и `getQuicConnections()`. QUIC не является byte-stream кодеком; прежние `$server->connections` и `onMessage` не меняются. Listener пока требует одного worker-а, конкретного числового IP (без wildcard) и отсутствия SO_REUSEPORT; `maxRequests` неприменим. При graceful stop новые соединения отклоняются, существующие могут завершиться до штатного deadline supervisor-а. Reload не переносит активное QUIC-состояние. Allowlist TLS-политики общий с HTTP/3; неподдерживаемые политики отвергаются. Клиентского `quic://` пока нет.

### Экспериментальный исходящий raw QUIC

Для клиентского режима создайте `QuicEndpoint(['client' => 1, 'alpn' => 'my-protocol/1', 'ca_file' => '/path/to/ca.pem'])`. Без `ca_file` загружается системное хранилище доверия. Вызов `connect($remoteAddress, $localAddress, $serverName)` возвращает ID попытки и ставит Initial в очередь; передавайте пакеты из `drainOutput()`, полученные датаграммы — в `receive()`, а таймеры — через `nextTimeout()/handleTimeout()`. Открывать потоки можно только после события `connected`; `closed` до этого события означает неуспешный handshake. Адреса сокетов числовые, с портами, имя TLS — отдельное DNS-имя (ASCII/IDNA A-label). Проверка цепочки и имени обязательна, SNI и ALPN согласуются через TLS 1.3. Клиентские сертификаты, IP SAN как имя TLS, 0-RTT, миграция и выбор версии кроме QUIC v1 пока не поддерживаются. При прямом использовании native API сокет и event loop остаются у вызывающей стороны.

Интеграционный тест `tests/ext_http3/native-client-integration.sh` использует независимый aioquic-сервер с Retry, проверяет echo и отказ при неверном имени, недоверенной CA и несовместимом ALPN.

### Асинхронный PHP-клиент

```php
use localzet\Server\Events\Select;
use localzet\Server\Transport\Quic\QuicClient;
use localzet\Server\Transport\Quic\QuicConnection;

$loop = new Select();
$client = new QuicClient('127.0.0.1:4433', 'example.com', [
    'alpn' => 'my-protocol/1',
], $loop);
$client->onConnect = static function (QuicConnection $connection): void {
    $stream = $connection->openStream();
    // Используйте onWritable()/write()/finish() и onReadable()/read().
};
$client->onClose = static function () use ($loop): void {
    $loop->stop();
};
$client->connect();
$loop->run();
```

`QuicClient` владеет UDP-сокетом, очередью отправки и watchers; используется общий с сервером `QuicEngine`. Адрес должен быть числовым (IPv4 либо IPv6 в скобках); DNS-разрешение выполняет приложение, TLS-имя передаётся отдельно. `connect()` не ждёт handshake, ошибки запуска выбрасываются синхронно. `onConnect(QuicConnection)` вызывается после проверки TLS, `onStream(QuicStream)` — для входящих потоков, `onClose(?QuicConnection, string $reason)` — один раз после очистки ресурсов, в том числе при отказе handshake (connection=null). Ошибки runtime/callback передаются в `onError(Throwable)` или выбрасываются в event loop. Таймаут handshake задаётся последним аргументом конструктора (по умолчанию 10 секунд). `close($applicationErrorCode = 0)` завершает попытку, best-effort отправляет CONNECTION_CLOSE и освобождает сокет и таймеры. Экземпляр одноразовый; для повторного подключения создайте новый. `bytesRead/bytesWritten` учитывают UDP payload, не прикладные байты. Поддержка миграции, DNS-resolver и HTTP/3-клиента не входит в этот API.

### Raw QUIC DATAGRAM (RFC 9221)

Опционально задайте `max_datagram_frame_size` (0 по умолчанию, максимум 1452) в native `QuicEndpoint` любого направления. `getMaxDatagramSize($connectionId)` возвращает консервативный лимит исходящего payload (1100 байт по умолчанию, до 1388 при явном увеличении лимита) либо 0, если обмен не согласован. `sendDatagram($connectionId, $data)` принимает сообщение целиком; true означает, что ngtcp2 включил DATAGRAM в исходящий пакет, а не что peer его получил. false означает отсутствие поддержки или временную невозможность отправки; payload не сохраняется и не повторяется транспортом. Превышение лимита при согласованной поддержке вызывает ValueError. Входящие сообщения (в том числе пустые) создают событие `datagram` с `connection_id`, `remote_address`, `data`. Сообщения не имеют stream ID, не расходуют stream credit, могут потеряться или прийти не по порядку. Очередь таких событий ограничена 1 МиБ на endpoint с учётом накладных расходов и общего native бюджета; при переполнении сообщения отбрасываются. 0-RTT не принимается. Только raw QUIC, не HTTP/3 DATAGRAM/WebTransport. 

В PHP API задайте `max_datagram_frame_size` в параметрах `QuicClient` или секции `quic` контекста `Server('quic://...')`. После handshake используйте `QuicConnection::getMaxDatagramSize()` и `sendDatagram($data)`. Входящие сообщения направляются в `QuicConnection::$onDatagram`, `QuicClient::$onDatagram` или `Server::$onQuicDatagram` (аргументы: соединение, строка данных). Если callback не задан, сообщение отбрасывается. На закрытом соединении отправка запрещена. При отключённом DATAGRAM старые версии native расширения остаются совместимыми; включение опции требует новой версии.

#### Отслеживание DATAGRAM

`QuicConnection::sendTrackedDatagram($data, $id)` (native: `QuicEndpoint::sendTrackedDatagram($connectionId, $data, $id)`) принимает положительный локальный ID, строго возрастающий относительно последнего принятого tracked сообщения на этом соединении. При false можно повторно использовать тот же ID, если последующие ID ещё не приняты. ID не передаётся по сети. Обычный sendDatagram остаётся без обратной связи. Native события `datagram_acknowledged` и `datagram_lost` содержат `connection_id` и `datagram_id`; PHP callbacks `QuicConnection::$onDatagramStatus`, `QuicClient::$onDatagramStatus`, `Server::$onQuicDatagramStatus` получают соединение, ID и bool (true=ACK, false=оценка потери). ACK подтверждает пакет, а не обработку приложением peer-а. LOST не окончателен: возможен поздний ACK. Транспорт не повторяет payload, не хранит прикладные данные и не гарантирует доставку уведомлений: они учитываются в общем ограниченном бюджете DATAGRAM-событий и могут отбрасываться при перегрузке или закрытии. Приложение должно ограничивать собственный список pending ID и самостоятельно задавать срок ожидания. Новая операция требует совместимого native расширения.

#### Размер UDP payload и PMTUD

Raw QUIC принимает параметры `max_tx_udp_payload_size` (1200–1452, по умолчанию 1452), `pmtud` (0/1, по умолчанию 1) и `max_datagram_payload_size` (1–1388, по умолчанию 1100). Первый ограничивает ngtcp2 encoder и автоматически уменьшается до общего output budget. При 1200 PMTUD отключается. `QuicConnection::getPathMaxUdpPayloadSize()` (native: метод с connectionId) показывает текущую оценку максимального UDP payload, ограниченную локальной политикой и параметрами peer-а; 0 для неустановленного/закрытого соединения или старого расширения. `getMaxDatagramSize()` дополнительно учитывает лимит кадра peer-а, прикладной предел и резерв 64 байта для QUIC overhead. Увеличение payload происходит только в пределах оценённого пути. HTTP/3 параметры не меняются. 

#### Политика UDP-сокета Linux

Опция `pmtu_socket=1` в QuicClient либо quic-контексте Server включает IP_PMTUDISC_PROBE / IPV6_PMTUDISC_PROBE на принадлежащем приложению сокете. По умолчанию 0 для совместимости; включение требует Linux и новой native версии. Native статические методы `QuicEndpoint::configurePmtuSocket($socket)` и `sendUdpPacket($socket, $address, $data)` доступны при самостоятельном packet runtime. PROBE запрещает локальную фрагментацию и позволяет ngtcp2 выбирать размер проб независимо от кэша PMTU ядра. Native отправка возвращает число байтов, null при would-block/EINTR, false при EMSGSIZE. Runtime удаляет слишком большой пакет из FIFO и не учитывает его в bytesWritten, оставляя обнаружение потери ngtcp2. QuicClient::$droppedOutputPackets считает такие пакеты. Остальные ошибки отправки передаются обычным механизмом ошибок. Сокет остаётся во владении вызывающего кода. ICMP error queue, динамическое уменьшение PMTU после смены пути и миграция пока не реализованы; отсутствие фрагментации на всех участках сети не гарантируется.

#### Linux UDP error queue / ICMP

Для самостоятельного packet runtime доступны `QuicEndpoint::configureUdpErrorQueue($socket, true)` и `pollUdpErrors($socket, $maxEvents = 32)` (1–64 записей за вызов). Включение IP_RECVERR/IPV6_RECVERR явно изменяет семантику ошибок UDP; отключить можно тем же методом с false. Native poll использует MSG_ERRQUEUE|MSG_DONTWAIT, не потребляет входящие прикладные датаграммы, не передаёт quoted payload в PHP и не забирает сокет. Каждая запись содержит исходный адрес назначения (или null), errno, origin, type, code, packet_too_big и mtu (IP MTU, не UDP payload, null при отсутствии). PTB классифицируется по EMSGSIZE и соответствующим типам IPv4/IPv6 ICMP или local origin. Записи диагностические и не аутентифицированы QUIC: нельзя связывать их с соединением только по адресу и автоматически уменьшать PMTU либо закрывать соединение. В ngtcp2 1.11 нет публичного setter для уменьшения PMTU активного пути. QuicClient/Server поддерживают явную опцию udp_error_queue; по умолчанию она отключена. CI проверяет реальные локальные Port Unreachable, а не сгенерированный PTB.

Опция `udp_error_queue=1` включает диагностику Linux для QuicClient и Server quic-контекста независимо от pmtu_socket. Callback `QuicClient::$onUdpError` или `Server::$onQuicUdpError` получает массив записи, без объекта соединения. QuicClient::$udpErrorCount учитывает доставленные записи. Монитор читает до 32 записей за polling перед обработкой входящего UDP и резервным таймером 50 мс. Таймер отменяется при закрытии. Native receiveUdpPacket и sendUdpPacket(..., true) в этом режиме не превращают ECONNREFUSED, EHOSTUNREACH, ENETUNREACH, ENETDOWN и EMSGSIZE в фатальную ошибку: чтение возвращает null, отправка отбрасывает пакет (false). Служебные и надёжные данные восстанавливаются штатным QUIC loss detection; DATAGRAM не повторяется. Непредусмотренные системные ошибки сохраняют обычную обработку. ICMP не закрывает соединение и не меняет PMTU; приложение должно ограничивать собственное логирование. Реальный PTB на маршрутизируемой сети и адаптация к уменьшению MTU остаются непроверенными.

#### NAT rebinding (raw QUIC server)

Опция `allow_rebinding=1` разрешает смену удалённого UDP порта при сохранении IP и локального адреса установленного raw QUIC-соединения. По умолчанию выключена. Только short-header пакет с известным активным CID может попасть в ngtcp2 с другого порта; это не подтверждает подлинность пакета. ngtcp2 проверяет AEAD, управляет PATH_CHALLENGE/PATH_RESPONSE, anti-amplification и fallback. Вывод адресуется пути, возвращённому ngtcp2; публичный remote_address меняется только после успешной валидации. Native событие path_validated содержит connection_id и новый remote_address. PHP `QuicConnection::$onPathValidated` / `Server::$onQuicPathValidated` получают соединение и предыдущий проверенный адрес. CID и потоки сохраняются. Смена локального сокета, инициированная native клиентом миграция, multi-worker routing и HTTP/3 rebinding пока не поддерживаются. Для standalone engine используйте allow_rebinding; требуется native ABI с supportsRebinding().

Опция `allow_ip_migration=1` вместе с `allow_rebinding=1` разрешает смену IP удалённой стороны в пределах того же семейства адресов и локального сокета. При выключенной опции native raw сервер рекламирует disable_active_migration, но смена порта с тем же IP возможна при allow_rebinding. Новый путь проходит аутентификацию пакетов и PATH_CHALLENGE/PATH_RESPONSE средствами ngtcp2; публичный адрес обновляется только после успешной проверки. Требуется ABI supportsPeerIpMigration(). Тестовый UDP relay меняет источник с 127.0.0.1 на 127.0.0.2 во время активного потока и предварительно отправляет повреждённый пакет с известным CID, который не должен вызвать событие path_validated. Не поддерживается переход между IPv4/IPv6, wildcard listener, миграция локального сокета или worker.

#### Native client: миграция локального UDP-пути

Опция `client_migration=1` доступна только у raw native клиента. `migrateLocalAddress($connectionId, $localAddress)` запускает ngtcp2_conn_initiate_migration для нового конкретного локального адреса и порта в том же семействе IP при неизменном сервере. true означает запуск проверки, false — pending handshake, недостаток CID, запрет peer-а, уже выполняющуюся миграцию или недоступное соединение. Одновременно разрешён один кандидат. При этой опции все native drainOutput пакеты содержат local_address; вызывающая сторона обязана отправлять пакет с соответствующего сокета и передавать действительный локальный адрес в receive. Старый сокет остаётся открытым до события local_path_validated (новый local_address), при local_path_failed используется прежний путь. Новое TLS-соединение не создаётся. При закрытии соединения pending миграция прекращается без гарантии отдельного события. QuicClient также поддерживает эту опцию и самостоятельно управляет сокетами. Смена адреса сервера и семейства IP не поддерживаются.


#### Асинхронная миграция QuicClient

Включите `client_migration=1` и вызовите `$client->migrate('192.168.1.15', 0)` после установки соединения (порт 0 выбирает ОС). true означает начало проверки. Callback `onMigration(QuicConnection $connection, string $candidateAddress, bool $success)` сообщает результат; при успехе getLocalAddress() уже обновлён. Максимум два сокета, один native deadline и ограниченная FIFO. Пакеты закрытых путей отбрасываются без перенаправления на другой source tuple. PMTU/ICMP options применяются к каждому сокету; timers и watchers освобождаются при close. Опция отключена по умолчанию. Адрес сервера, семейство IP и TLS identity не меняются.

#### Индекс маршрутизации native endpoint

Собственные активные CID и внутренние ID соединений индексируются отдельно в HashTable (ожидаемая O(1) маршрутизация вместо линейного обхода списка). Initial DCID индексируется отдельно по HMAC-SHA256 от исходного UDP tuple и DCID с секретом endpoint: peer-controlled Initial не подменяет собственный CID другого соединения. Initial alias никогда не даёт разрешения на rebinding. Проверка адреса и политики миграции сохраняется; ngtcp2 аутентифицирует пакет. CID регистрируются при создании/выдаче, удаляются при retire и teardown, включая неудачный handshake. `getRoutingStats()` в native Http3Endpoint/QuicEndpoint возвращает connections, active_cids, initial_aliases без раскрытия самих ключей. Обход всех соединений для таймеров и drain пока сохранён; измерения производительности отдельно, многопроцессная маршрутизация не реализована.

#### CID-aware worker routing (native groundwork)

Опциональные native raw server options worker_id (0–65535) и worker_route_key (ровно 32 случайных байта, общий секрет поколения) включают собственный формат 18-байтного CID: BE16 worker, 8 случайных байт, 8 байт HMAC-SHA256. HMAC домен 0x01 для CID и 0x02 для выбора worker по Initial DCID. Новый SCID, NEW_CONNECTION_ID и Retry SCID используют этот формат. QuicEndpoint::routePacket($datagram, $key, $workerCount) возвращает индекс worker 0..count-1 либо null. Неизвестный short-header и long-header кроме нового v1 Initial без token отбрасываются; выданный CID проверяется независимо от UDP tuple. Initial выбор стабилен по DCID, а не адресу. Подтверждённый tag не аутентифицирует пакет: ngtcp2 по-прежнему проверяет AEAD и состояние. Native endpoint отбрасывает CID с валидным tag другого worker-а. Не раскрывайте key, используйте random_bytes(32), отдельный ключ на поколение и фиксированный набор worker IDs. Формат внутренний, не реализация RFC 9368; worker ID видим, tag 64 бита, это не криптографическое подтверждение соединения. Нельзя менять ключ или количество worker-ов при активных соединениях без отдельной orchestration. Пока только native groundwork: нет межпроцессной доставки, socket broker, reuseport eBPF, failover или Server worker integration; тест использует четыре независимых endpoint в одном процессе.

#### UDP socket broker и Unix IPC

QuicSocketBroker читает конкретный UDP listener, классифицирует пакет через routePacket и доставляет его выбранному worker-у по закрытой паре AF_UNIX/SOCK_DGRAM. QuicWorkerRuntime использует отдельный QuicServerEngine с worker_id и общим worker_route_key, не владеет публичным UDP socket. Broker отправляет ответы с того же listener-а. QuicIpcChannel кодирует versioned frame (23 байта заголовка, бинарный IPv4/IPv6, порт и длина, до 65535 байт UDP payload), проверяет длину и формат. Не более 32 входящих пакетов за callback; нет дополнительных неограниченных очередей, IPC/UDP pressure приводит к drop и счётчикам. Каналы доверенные, не открываются в файловой системе, supervisor обязан закрывать унаследованные лишние descriptor после fork. close снимает watchers/таймеры, а не закрывает borrowed descriptor. Это standalone runtime, пока без интеграции с Server::runAll, rolling reload, crash recovery, PMTU/ICMP policy broker-а и wildcard/pktinfo. Интеграционный тест запускает два отдельных процесса, 24 независимых aioquic клиента и миграцию IP активного потока.

QuicSupervisorSlots подготавливает свежую IPC пару до каждого fork, parent commit закрывает worker end, takeChild закрывает унаследованные broker ends. retire удаляет канал и его очередь до restart. Manual broker readableSockets()/dispatchReadable() позволяют обслуживать все listener-ы одним stream_select в waitpid loop; event-loop режим start() остаётся доступен, но динамические слоты работают только в manual режиме. Ключ и количество slots фиксированы. Существующее QUIC соединение погибшего worker-а не восстанавливается. Интеграция Server supervisor будет отдельным этапом.

#### Multi-worker raw QUIC в Server

В контексте quic задайте worker_broker=1 и $server->count от 2 до 64. Нужен Unix supervisor, pcntl, posix и native routePacket. Master оставляет у себя UDP listener и обслуживает broker через stream_select вместе с waitpid; worker получает только отдельный IPC descriptor, поэтому getMainSocket() в broker worker-е возвращает null. getQuicBoundAddress() возвращает фактический локальный адрес listener-а (включая выбранный ОС порт). Существующие onQuic* callbacks выполняются в worker-е, лимиты connections/buffers действуют на каждый worker. Слоты заменяются после reap, прежнее QUIC состояние не переносится. pauseAccept/resumeAccept управляют IPC reader-ом; graceful stop сохраняет reader для drain. Hot upgrade master-а поддерживает неизменную broker topology; rolling replacement не переносит соединения заменяемого worker-а. pmtu_socket и udp_error_queue поддерживаются broker-ом в master на Linux, проверяются до bind. Native PMTUD остаётся доступен. SO_REUSEPORT, wildcard и HTTP/3 broker не поддерживаются. Для обычного одного worker-а поведение не меняется.

При worker_broker=1 и udp_error_queue=1 callback `Server::$onQuicBrokerUdpError` получает диагностический массив в master (не в worker). `onQuicUdpError` используется в обычном режиме. Не выполняйте длительную работу в master callback. `getQuicBrokerStats()` в master возвращает forwarded, sent, dropped, malformed, udp_errors, packet_too_big; в worker возвращает null. Снимок master status включает quic_broker; данные обновляются при записи snapshot, не на каждом пакете. Опрос MSG_ERRQUEUE ограничен 32 записями за вызов, по readable и резервно через 50 мс. Ошибка не привязывается к worker-у или connection, не меняет PMTU автоматически. При fork закрытие копии broker-а не отключает IP_RECVERR общего UDP descriptor. Тесты IPv4/IPv6 проверяют ICMP Port Unreachable от закрытого порта и обычную передачу после него; routed PTB и уменьшение PMTU не проверены.

#### Graceful rolling reload QUIC broker

Перед отправкой reload-сигнала master исключает заменяемый worker из admission новых tokenless Initial. Native routePacket принимает необязательную бинарную маску acceptingWorkers (ровно workerCount байт, каждый 0 или 1). Для выданного сервером CID маска не меняет владельца; для нового Initial выбирается первый доступный слот от исходной позиции keyed hash по кругу. При отсутствии доступных слотов новый Initial отбрасывается. Reap уничтожает старую IPC очередь, replacement снова допускает Initial. При shutdown admission закрывается для всех слотов. Дренируемый worker сохраняет IPC reader и обрабатывает существующие соединения до их завершения или stopTimeout. Полуоткрытые handshake могут быть отменены, Initial без выданного CID может сменить слот при изменении маски; перенос активного состояния между PID не поддерживается. Retry с выданным CID сохраняет владельца, даже если тот дренируется; повторное подключение может потребоваться. Это bounded graceful reload, не гарантия zero downtime для произвольно долгих соединений. Master hot upgrade поддерживает неизменную broker topology. Тест держит активный stream на заменяемом PID, создаёт новые TLS-соединения на втором worker-е и завершает stream до замены процессов.

#### QUIC broker hot upgrade

На Unix при поддержке штатного HotUpgradeBroker (PHP 8.4+, ext-sockets, SCM_RIGHTS и close-on-exec) команда upgrade / SIGHUP передаёт публичный UDP descriptor, master ends IPC, фиксированный набор worker ID и существующий 32-байтный routing key приватным аутентифицированным каналом. Ключ не публикуется в status/log. Native markBrokerSocketCloseOnExec проверяет datagram descriptor и устанавливает FD_CLOEXEC; новый master восстанавливает pool без rebinding, сохраняет master PID и увеличивает generation, затем выполняет штатный graceful rolling reload. Требуются все worker-слоты, отсутствие незавершённого fork/reload, прежние count, listen address и UDP policy (pmtu_socket/udp_error_queue). Несовместимая topology использует существующий restart fallback, который не гарантирует дренирование QUIC потоков. Native extension должна загружаться и после exec (INI, не только CLI -d). QUIC/TLS state остаётся в старом worker-е до завершения соединения или stopTimeout; не сериализуется и не мигрирует между worker PID. Broker counters начинают новый отсчёт после exec. При кратком re-exec UDP/IPC очереди остаются ограниченными ядром; потери при перегрузке возможны. Тест использует SIGHUP, проверяет generation, прежний master PID/UDP адрес, открытый поток и новые handshake на соседнем worker-е.

#### Native UDP PKTINFO (Linux)

`QuicEndpoint::configureUdpPacketInfo($socket, true)` включает IP_PKTINFO / IPV6_RECVPKTINFO на уже bound datagram socket. `receiveUdpPacketInfo($socket)` возвращает address (peer), datagram, local_address (реальный destination IP с bound port), interface_index. Неблокирующий recvmsg; отсутствующий/обрезанный ancillary data, неподдерживаемый адрес и временные/path errors дают null, без подстановки wildcard source. `sendUdpPacketFrom($socket, $address, $data, $localAddress, $interfaceIndex = 0, $toleratePathErrors = false)` отправляет через sendmsg с явно выбранным IP; порт должен совпадать с bound port. Для конкретного bind запрещена смена source IP. 0 позволяет ядру выбрать интерфейс; ненулевой индекс задаёт интерфейс исходящего маршрута. Возвращает число байт (включая 0 для пустой датаграммы), null при временной невозможности записи, false при EMSGSIZE и опциональных path errors. Borrowed descriptors не закрываются. Поддерживаются IPv4, IPv6-only и dual-stack wildcard; IPv4-mapped адреса ядра нормализуются в IPv4. IPv6 link-local/scope ID, mapped bind, multicast и broadcast не поддерживаются. PMTU/ICMP options можно комбинировать с PKTINFO. Тесты IPv4 с двумя destination IP на одном wildcard socket, IPv6 loopback, binary/empty payload, source validation, отключение PKTINFO и oversize. Wildcard quic:// поддерживается через udp_pktinfo в одно- и многопроцессном режиме.

#### Wildcard raw QUIC listener (один worker)

На Linux задайте `quic.udp_pktinfo=1` и `$server->count=1` для `quic://0.0.0.0:4433` или `quic://[::]:4433`. Для IPv6 Server по умолчанию устанавливает ipv6_v6only=true; dual-stack включается отдельной опцией. Конкретный bind тоже поддерживается. Native local_address_metadata=1 сохраняет local_address в connected events и всех исходящих пакетах, включая Retry/close/DATAGRAM. Initial alias HMAC включает оба UDP tuple и DCID. Каждый QuicConnection::getLocalAddress() возвращает фактический destination, а не wildcard. DatagramTransportRuntime сохраняет metadata в общей FIFO и packet-aware sender отправляет с нужного source IP; interface_index=0 оставляет выбор исходящего интерфейса ядру, привязка маршрута к конкретному ifindex ещё не реализована. Пакеты известного CID на другом local tuple отбрасываются без закрытия соединения. Смена локального адреса сервера у установленного соединения не поддерживается, peer migration сохраняется. PMTU/ICMP совместимы. Поддержка worker_broker и dual-stack описана ниже; scope IDs и HTTP/3 пока не поддерживаются. Тесты: независимые TLS-потоки на двух IPv4 destination, IPv6-only loopback при наличии, проверка source IP каждого пакета, Initial isolation и wrong-destination CID.

#### Multi-worker wildcard QUIC

На Linux `quic.udp_pktinfo=1` совместим с `worker_broker=1` и count 2..64. Master на публичном UDP descriptor получает concrete destination через recvmsg, передаёт его worker-у в IPC v2, отправляет ответы через sendmsg с выбранным source IP. IPC v1 (23 байта) неизменен для concrete listener без PKTINFO; v2 (42 байта) добавляет family/port/16-byte IP локального адреса. Оба формата проверяют длину, family, порт и IPv4 padding; v2 требует одинаковую family. Broker и worker не принимают кадр другого режима; master отклоняет неправильный bound port или wildcard source без отправки. Локальный адрес сохраняется в native QUIC state и исходящей FIFO; IPC не содержит ifindex, исходящий интерфейс выбирает ядро. PMTU/ICMP остаются в master. Hot upgrade переносит IPC и routing key, если udp_pktinfo и остальные параметры UDP policy не изменились; v1 совместим с предыдущим поколением. Смена режима требует restart fallback, перенос QUIC state между PID не поддерживается. Проверки CI включают 24 клиента на двух IPv4 destination и двух PID, peer IP migration, reload и master exec с активным потоком на другом локальном IP, restart worker и cleanup; IPv6-only loopback при наличии IPv6. IPv6 scope IDs и точная привязка исходящего ifindex не реализованы.

#### Dual-stack raw QUIC (Linux)

`quic://[::]:4433` с `quic.udp_pktinfo=1` и `quic.udp_dual_stack=1` обслуживает IPv4 и IPv6 одним UDP descriptor, с одним worker или worker_broker=1 и count 2..64. Server устанавливает IPV6_V6ONLY=0; без opt-in сохраняется IPv6-only. Несогласованная socket context policy, IPv4/concrete IPv6 bind и отсутствие udp_pktinfo отклоняются до bind. Native supportsUdpDualStack() сообщает о compile-time capability; доступность IPv6 проверяется при bind. Входящий mapped IPv4 преобразуется в AF_INET до QUIC path/IPC/Initial routing, исходящий IPv4 преобразуется в mapped sockaddr только перед sendmsg с IP_PKTINFO. Нативный PKTINFO, PMTU probe socket policy и error queue на dual-stack descriptor настраиваются для обоих семейств; диагностический mapped peer также нормализуется. Порт остаётся общим. Legacy receiveUdpPacket/sendUdpPacket не являются dual-stack source-aware API; используйте receiveUdpPacketInfo/sendUdpPacketFrom. Hot upgrade сохраняет dual-stack mode и проверяет его неизменность, иначе restart fallback. Межсемейная миграция одного соединения, IPv6 zone ID, link-local и явный per-path ifindex пока не поддерживаются. CI проверяет чередование IPv4/IPv6, ICMP обоих семейств, смешанные TLS-клиенты через один/два worker-а, IPv4 stream во время reload/hot upgrade с новыми IPv6 handshakes.

#### Native scoped IPv6 paths

Числовой scope ID для IPv6 link-local записывается как `[fe80::1%3]:4433`, от 1 до INT_MAX. Имена интерфейсов, пустой/нулевой scope, scope на global/loopback и несовпадающие scoped зоны peer/local запрещены. Native raw server с local_address_metadata=1 сохраняет scope в sockaddr, output и events; Initial aliases включают обе зоны, Retry secret для scoped пути дополнительно привязан к local tuple и remote scope. Перенос установленного соединения между зонами запрещён. `receiveUdpPacketInfo($socket, true)` включает scoped metadata явно; без второго аргумента scoped пакеты отбрасываются для совместимости со старым runtime/IPC. `sendUdpPacketFrom` выбирает интерфейс по scope, если interfaceIndex=0, и отклоняет противоречивый explicit index. Тесты изоляции Initial и валидации используют синтетические ifindex; отдельный тест реальных IPv6 link-local UDP пакетов добавляет два адреса на lo в disposable Docker namespace (NET_ADMIN только для теста). Scoped Server/IPC и фиксированный scoped client описаны ниже. Реальная миграция между интерфейсами и scoped Retry integration пока не проверены.

#### Scoped QUIC listener и IPC v3

На Linux `quic://[::]:4433` с `quic.udp_pktinfo=1` и `quic.udp_ipv6_scope=1` принимает IPv6 link-local в одно- и многопроцессном режиме. Без opt-in поведение прежнее. `QuicAddress` валидирует и канонизирует числовой IP, порт и scope. `QuicConnection::getRemoteAddress()/getLocalAddress()` сохраняют %scope, IP getters возвращают чистый IP, `getRemoteScopeId()/getLocalScopeId()` возвращают число (0 для unscoped). IPC v3 (50 байт) добавляет к v2 два uint32 в network byte order; v1/v2 для обычных адресов остаются прежними. Scoped кадры требуют local metadata и совместимые зоны; broker и worker отклоняют их в legacy режиме. Hot upgrade сохраняет неизменную udp_ipv6_scope policy; смена режима требует restart fallback. Native sendmsg выбирает интерфейс из scope. Тесты: malformed frames, реальный TLS echo на двух link-local IP через один/два worker-а, active scoped stream при master exec. Пока только wildcard bind (не concrete scoped URI), числовые зоны, без миграции scoped клиента между зонами или явного ifindex для global IPv6/IPv4.

#### Scoped асинхронный QUIC-клиент (Linux)

`new QuicClient('[fe80::1%3]:4433', 'localhost', ['client_ipv6_scope' => 1, 'alpn' => 'my-protocol/1', 'ca_file' => $ca], $loop)` использует числовой link-local destination, явный scope и обычную обязательную проверку TLS DNS hostname/CA. Native `connectScopedUdpSocket($socket, $address)` подключает заимствованный IPv6-only wildcard UDP descriptor, получает фактический local tuple через getsockname и проверяет тот же scope. PHP владеет ресурсом и освобождает его при ошибке. Нет DNS lookup или парсинга имени интерфейса. Native client_ipv6_scope=1 допускает только scoped local/remote link-local одной зоны и несовместим с client_migration. Native UDP recv/send сохраняет scope; PMTU и ICMP queue остаются опциональными. Тесты: native PHP клиент с обязательной проверкой TLS, два параллельных stream-а на двух link-local destination через single/multiworker Server, отрицательный hostname, неверная конфигурация и cleanup при ошибке connect. Миграция scoped клиента, выбор другого локального IP внутри зоны и cross-family migration остаются отдельными этапами.

## Экспериментальный native handshake HTTP/3-клиента

`new Http3Endpoint(['client' => 1, 'ca_file' => $ca])` выбирает исходящую роль. Без `ca_file` используется системное хранилище доверия. `connect($remoteAddress, $localAddress, $serverName)` запускает QUIC v1 с обязательной проверкой цепочки сертификатов, DNS-имени и фиксированным ALPN `h3`. Для передачи UDP-пакетов и обработки таймеров используются существующие методы endpoint-а. Событие `connected` означает проверенный TLS и инициализацию локальных control/QPACK-потоков HTTP/3. Сокетом и event loop владеет вызывающая сторона. Буферизованный обмен запросами и ответами описан ниже. Server push, клиентские сертификаты и 0-RTT не поддерживаются; миграция включается отдельно. `submitResponse()` доступен только серверной роли. Независимый интеграционный тест aioquic проверяет получение SETTINGS на стороне peer-а и отклонение неверного имени и недоверенной CA.

### Буферизованные native HTTP/3-запросы

После `connected` вызовите `submitRequest($connectionId, $method, $authority, $path, $headers, $body): ?int`. Authority должна совпадать с проверенным DNS-именем TLS (допустим отдельный порт origin); CONNECT и ручной Host не поддерживаются. Обычные заголовки — строки или списки строк, Content-Length должен совпадать с телом, connection-specific поля отклоняются. Возвращается ID потока запроса либо null при отсутствии stream credit peer-а. Локальный lifetime limit — `max_streams` запросов на соединение. Допустимо несколько одновременных запросов. Событие `response` содержит connection_id, stream_id, итоговый status, headers, trailers, body и remote_address; промежуточные секции 1xx проверяются и отбрасываются. Поток, закрытый без полного ответа, выдаёт `request_failed` с error_code и error_set; закрытие соединения завершает все ожидающие запросы ошибкой. Ошибка submit после открытия потока закрывает соединение. Бюджет исходящих данных удерживается до закрытия потока, даже если ответ пришёл раньше. По умолчанию тела буферизуются и ограничиваются; опциональные streaming, отмена и пул описаны ниже. Автоматических retry нет.


### Асинхронный PHP-клиент

```php
use localzet\Server\Events\Select;
use localzet\Server\Protocols\Http3Client;
use localzet\Server\Protocols\Http3ClientResponse;

$loop = new Select();
$client = new Http3Client('127.0.0.1:4433', 'example.com', [], $loop);
$client->onConnect = static function (Http3Client $client): void {
    $streamId = $client->request('GET', 'example.com', '/', [], '',
        static function (?Http3ClientResponse $response, ?Throwable $error) use ($client): void {
            if ($error !== null) {
                throw $error;
            }
            echo $response->body;
            $client->close();
        });
    if ($streamId === null) {
        $client->close();
    }
};
$client->onClose = static function () use ($loop): void {
    $loop->stop();
};
$client->connect();
$loop->run();
```

Клиент владеет connected UDP-сокетом (двумя при проверке нового пути), использует общий DatagramTransportRuntime и проверяет TLS до onConnect. Передавайте числовой адрес и DNS-имя отдельно. Каждый принятый запрос регистрирует completion callback (ответ или ошибка); null означает отсутствие stream credit и callback не регистрируется. Таймаут запроса по умолчанию 30 секунд. По истечении срока отменяется только его поток с H3_REQUEST_CANCELLED; остальные запросы продолжаются. Вызовите cancelRequest($streamId) для явной отмены: true означает вызванный completion callback с ошибкой, false — нет активного отменяемого запроса. Отмена не гарантирует, что сервер ещё не обработал запрос. Таймаут handshake по умолчанию 10 секунд. close() идемпотентен и очищает watchers, таймеры и pending-запросы до onClose. Ошибки запуска синхронны; onError получает асинхронные ошибки runtime/callback либо они передаются в loop. Нет встроенного DNS resolver и автоматического retry; опциональные пул и миграция описаны ниже. Синхронное исключение request необходимо обработать вызывающей стороне; ошибка отправки также может завершить ранее принятые запросы.

Для native API доступен `Http3Endpoint::cancelRequest($connectionId, $streamId): bool`: true означает локальную отмену, и терминальное уведомление принадлежит вызывающей стороне; response/request_failed для этого потока больше не выдаются. При false сохраняется уже поставленное в очередь терминальное событие. Буферы остаются учтёнными до закрытия native stream. Ошибка отмены закрывает соединение и вызывает исключение.

### Экспериментальная потоковая отправка native HTTP/3

Необязательный седьмой аргумент `streaming: true` метода `submitRequest` включает инкрементальные DATA; начальное тело должно быть пустым. `writeRequestBody($connectionId, $streamId, $data): int` принимает префикс размером до 64 КиБ с учётом max_body_bytes и доступного бюджета соединения/endpoint-а. Непринятый хвост хранит вызывающая сторона. На поток удерживается один неподтверждённый блок; 0 означает backpressure. Событие `request_writable` сообщает ACK блока (не гарантирует наличие остального бюджета). Повторяйте запись после обработки входящих пакетов/таймеров, не в busy loop. `finishRequestBody($connectionId, $streamId)` запрашивает EOF и идемпотентен, пока существует поток; при Content-Length число принятых байтов должно точно совпадать с ним. Ответ остаётся буферизованным, если не включён streamResponse. Ранний итоговый ответ запрещает последующую запись; закройте соединение, если незавершённую отправку невозможно закончить. Асинхронный PHP-фасад поддерживает потоковую отправку, описанную ниже; native cancellation и закрытие соединения сохраняются.

### Экспериментальный потоковый приём native HTTP/3

Восьмой аргумент `submitRequest`, `streamResponse: true`, включает потоковый приём независимо от режима upload. `response_headers` содержит итоговый status и headers до DATA; `response_data` содержит непустой `data` и десятичную строку `offset` (смещение в теле). Итоговое `response` содержит status, headers, trailers, пустое body и десятичную строку `body_bytes`. Обрабатывайте события по порядку; при ошибке или отмене тело может быть частичным, уже поставленные в очередь нетерминальные события не отзываются. DATA не накапливается в буфере потока. Нативная очередь ограничена бюджетами соединения/endpoint-а; по умолчанию receive credit DATA возвращается при `pollEvents()`, а не при последующей обработке массива PHP. После poll извлекайте выходные пакеты и своевременно обрабатывайте части тела. По умолчанию сохраняется буферизация. PHP async фасад поддерживает потоковый приём, описанный ниже. Явный consume credit описан ниже; изоляция ошибок протокола/лимитов на уровне потока остаётся отдельной задачей.

#### Ручное подтверждение потребления ответа

Укажите `manual_response_credit => 1` при создании native HTTP/3 client endpoint. Для запросов с `streamResponse: true` метод `pollEvents()` выдаёт DATA без возврата QUIC-кредита payload. После обработки или намеренного отбрасывания выданных DATA вызовите `consumeResponseBody($connectionId, $streamId, $bytes)`. Допускается частичное потребление; подтверждать ещё не выданные или повторно подтверждать уже потреблённые байты нельзя. Непотреблённые байты учитываются в бюджетах соединения/endpoint-а, а запись кредита переживает закрытие потока, в том числе итоговый ответ и локальную отмену. Обработайте или отбросьте с подтверждением все выданные/поставленные в очередь DATA отменённого запроса, если соединение остаётся открытым. При закрытии соединения ledger освобождается. Заголовки/framing и буферизованные ответы сохраняют прежний режим кредита. По умолчанию сохраняется автоматический возврат при poll. Это native API; после consume необходимо продолжить обработку event loop и исходящих пакетов.

### Асинхронный streaming API

`Http3Client::request()` сохраняет буферизованный режим по умолчанию. Для потокового приёма передайте `onData: Closure(int $streamId, string $data, string $offset): void` и при необходимости `onHeaders: Closure(int $streamId, int $status, array $headers): void`. Фасад возвращает receive credit после возврата callback; обрабатывайте данные синхронно, не накапливая неограниченную очередь внутри callback. Итоговый `Http3ClientResponse` в потоковом режиме содержит пустое `body` и десятичную строку `bodyBytes` (null в буферизованном режиме). Для upload укажите `streamUpload: true`, пустое начальное тело и при необходимости `onWritable: Closure(int $streamId): void`. Начните запись после получения ID потока от request, вызывайте `writeRequestBody($streamId, $data)` и сохраняйте непринятый хвост, продолжайте после ACK, затем вызовите `finishRequestBody($streamId)`. Writable notification не гарантирует доступность общего бюджета. Отмена подавляет последующие нетерминальные callbacks и возвращает кредит отброшенных DATA, пока соединение открыто. Исключения callbacks обрабатываются по существующей политике ошибки соединения. Это синхронное потребление внутри асинхронного callback, а не отложенный ручной кредит в PHP-фасаде.

### GOAWAY от peer-а

Нативный клиент выдаёт `goaway` с десятичной строкой `first_rejected_stream_id` и немедленно запрещает новые запросы без открытия потока. Граница может уменьшаться, одинаковые уведомления подавляются. Вызывающая сторона native API должна отменить ожидающие запросы с ID не меньше границы и продолжить обработку принятых потоков. `Http3Client` предоставляет `onGoaway(Http3Client $client, string $boundary)`, `getGoawayBoundary()` и `isAcceptingRequests()`. Фасад после уведомления отменяет затронутые pending-запросы с `request_rejected_goaway`, сохраняя уже поставленные в очередь терминальные события. `isConnected()` остаётся true во время drain. Приложение может открыть новое соединение; автоматического retry/replay нет. Пул и автоматическое завершение drain — отдельные задачи.

### Ограниченный пул соединений

`Http3ClientPool($remoteAddress, $serverName, $options, $loop, $maxConnections = 2, $maxPendingPerConnection = 16, $handshakeTimeout = 10.0)` владеет единой конфигурацией endpoint/TLS identity. `acquire(): ?Http3Client` выбирает наименее загруженный принимающий клиент либо запускает один handshake по требованию и возвращает null. `onAvailable(Http3ClientPool $pool)` сообщает о завершении handshake; вызовите acquire повторно. Одновременно выполняется не более одного handshake; физический лимит включает draining connections. Порог pending — условие выбора, а не резервирование: отправляйте запрос сразу и обрабатывайте null от request (peer stream credit). Lifecycle callbacks клиентов принадлежат пулу; не переопределяйте их. `onConnectionClosed` сообщает об удалении; нет автоматического reconnect после ошибки, очереди запросов или replay. `isAcceptingRequests()` учитывает исчерпание native lifetime limit; idle исчерпанные/GOAWAY клиенты закрываются. Вызывайте acquire по требованию, в том числе после завершения запросов. `close()` идемпотентно освобождает все клиенты. Пул для нескольких origin, явные lease, очередь ожидания, отдельная политика idle expiry и автоматический retry не реализованы.

### Экспериментальная native HTTP/3 migration

Native server endpoint может включить rebinding того же IP через `allow_rebinding => 1`, а миграцию IP того же семейства — дополнительно `allow_ip_migration => 1`. По умолчанию сервер объявляет disable_active_migration и сохраняет fixed-path routing. Native client с `client_migration => 1` может вызвать `migrateLocalAddress($connectionId, $localAddress): bool` после проверенного handshake. Используйте второй конкретный unscoped UDP-сокет того же семейства, сохраняя исходный до `local_path_validated`; при `local_path_failed` сохраняется исходный. Маршрутизируйте исходящие пакеты по `local_address`, обслуживайте оба пути до результата проверки. TLS, HTTP/3 и состояние активных потоков сохраняются; сервер выдаёт `path_validated` после валидации, а не при первом пакете. Native API доступен также через opt-in асинхронный клиент, описанный ниже. PHP server listener может включить режим, описанный ниже. Тест использует два native ngtcp2 endpoint-а на loopback, поскольку aioquic 1.2 не отвечает на чистый probing нового пути; реальные маршрутизируемые сети, NAT rebinding и независимая совместимость миграции не проверены. Нет scoped, cross-family или server-address migration.

#### Асинхронная миграция клиента

Укажите `client_migration => 1` в options Http3Client (также передаётся через Http3ClientPool). Вызовите `migrate($localIp, $port = 0): bool` после соединения; false означает, что проверка не началась (например, handshake confirmation/CID ещё недоступен), true — проверка запущена. `onMigration(Http3Client $client, string $address, bool $success)` сообщает результат; `getLocalAddress()` возвращает проверенный адрес до закрытия. Локальная валидация не означает, что peer завершил проверку обратного пути: peer может ещё сообщать прежний адрес. Общий UDP runtime маршрутизирует output, клиент сохраняет оба сокета до завершения проверки, освобождает неиспользуемый путь и оба пути при close. Активные HTTP-потоки и deadlines не меняются. Локальные ошибки UDP I/O сохраняют существующую политику ошибки соединения. Нет автоматической миграции при смене сети, cross-family/scoped migration и автоматической миграции серверного адреса. Native fallback при blackhole и успешная асинхронная миграция проверяются отдельно.

#### Миграция PHP server listener

Для HTTPS/HTTP/3 listener на конкретном числовом unscoped IP задайте `$server->http3Options = ['allow_rebinding' => 1, 'allow_ip_migration' => 1];` до listen/runAll. По умолчанию оба режима выключены; same-IP rebinding можно включить отдельно. Неизвестные опции, несовместимый TLS/транспорт и wildcard при включении миграции отклоняются. `$server->onHttp3PathValidated = function (Http3Connection $connection, string $previousAddress): void { ... };` вызывается после native path validation и обновления remote address существующего wrapper-а. Публичный ID и context не меняются; повторного onConnect нет. Единственный worker-владелец HTTP/3 продолжает маршрутизировать CID, в том числе при count > 1. Wildcard/pktinfo, scoped и cross-family migration не поддерживаются. Интеграционный тест использует два HTTPS worker-а на loopback и native client, а не независимую миграцию в маршрутизируемой сети.
