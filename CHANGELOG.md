# Changelog / История изменений

## 7.4.0

### English

- Unified HTTPS listener: HTTP/1.1 and HTTP/2 over TCP, optional HTTP/3 over QUIC/TLS 1.3 on the same port, automatic Alt-Svc for compatible TLS policies; optional h2c prior knowledge on plain HTTP.
- Common complete-request callback `Server::$onHttpRequest` with `HttpRequestInterface`; existing callbacks remain available when it is unset.
- Separate byte-stream, datagram and multiplexed-stream contracts, external codec registration, bounded datagram output queue and packet runtime.
- TCP send integrity and proxy backpressure fixes; listener lifecycle, worker restart policy, rolling reload, runtime snapshots and HTTP/3 graceful drain.
- Experimental raw QUIC v1 listener and asynchronous client with independent stream directions, incremental reads/writes, explicit receive credit, cancellation and TLS hostname/CA verification.
- Opt-in raw QUIC DATAGRAM and best-effort ACK/loss notifications; Linux PMTU socket policy and ICMP error queue diagnostics; opt-in same-family path migration for supported configurations.
- CID routing index, bounded IPC broker for raw QUIC multi-worker listeners, worker crash replacement, bounded graceful reload and master hot upgrade with unchanged topology.
- Linux UDP PKTINFO, wildcard and dual-stack raw QUIC listeners, numeric IPv6 link-local scopes and fixed-path scoped asynchronous client.

### Requirements and limitations

PHP 8.1+ for the core; native HTTP/2 and HTTP/3/QUIC extensions must be built and loaded separately for the PHP ABI in use. Linux-specific UDP features require compatible native extension and OS support. Unix supervision requires pcntl/posix; descriptor-transfer hot upgrade requires PHP 8.4+ and ext-sockets/SCM_RIGHTS. Existing connection state cannot be recovered after worker death or transferred to another worker; graceful drain is bounded by the configured timeout.

HTTP/3 bodies remain buffered; HTTP/3 client, WebTransport, gRPC, HTTP/3 WebSocket, 0-RTT and HTTP/3 address migration are not provided. Raw QUIC is experimental, not HTTP/3. Scoped clients use a fixed local path; cross-family and scoped migration are not provided. Routed-network PTB and cross-interface migration are not established by loopback CI. Windows and all optional extension combinations are outside the current Linux CI matrix.

See [HTTP/2](ext/http2/README.md), [HTTP/3 and raw QUIC](ext/http3/README.md) and [compatibility](https://server.localzet.com/current/compatibility).

### Русский

- Общий HTTPS listener: HTTP/1.1 и HTTP/2 по TCP, опциональный HTTP/3 по QUIC/TLS 1.3 на том же порту, автоматический Alt-Svc при совместимой TLS-политике; опциональный h2c prior knowledge для обычного HTTP.
- Общий callback полных HTTP-запросов `Server::$onHttpRequest` с `HttpRequestInterface`; прежние callbacks доступны, если он не задан.
- Раздельные контракты байтовых потоков, датаграмм и мультиплексированных потоков, реестр внешних кодеков, ограниченная очередь датаграмм и пакетный runtime.
- Исправления целостности TCP-отправки и backpressure прокси; управление listener-ами, перезапуск воркеров, rolling reload, снимки runtime и graceful drain HTTP/3.
- Экспериментальные raw QUIC v1 listener и асинхронный клиент: независимые направления потоков, инкрементальное чтение/запись, явное управление receive credit, отмена и проверка TLS hostname/CA.
- Опциональные raw QUIC DATAGRAM и best-effort уведомления ACK/loss; Linux PMTU и диагностика ICMP error queue; опциональная миграция пути внутри одного семейства адресов в поддерживаемых конфигурациях.
- Индекс CID, ограниченный IPC-брокер многопроцессного raw QUIC, замена аварийного воркера, ограниченный graceful reload и горячая замена master при неизменной топологии.
- Linux UDP PKTINFO, wildcard и dual-stack raw QUIC listener, числовые IPv6 link-local scope и асинхронный scoped-клиент с фиксированным путём.

### Требования и ограничения

Ядро требует PHP 8.1+. Нативные HTTP/2 и HTTP/3/QUIC расширения собираются и загружаются отдельно под используемый PHP ABI. Специфичные для Linux UDP-возможности требуют совместимого расширения и поддержки ОС. Unix supervisor требует pcntl/posix; горячая передача дескрипторов требует PHP 8.4+ и ext-sockets/SCM_RIGHTS. Состояние соединения нельзя восстановить после падения воркера или передать другому воркеру; graceful drain ограничен настроенным таймаутом.

HTTP/3 буферизует тела; HTTP/3 client, WebTransport, gRPC, WebSocket поверх HTTP/3, 0-RTT и миграция адресов HTTP/3 не реализованы. Raw QUIC экспериментален и не является HTTP/3. Scoped-клиент использует фиксированный путь; межсемейная и scoped-миграция не поддерживаются. CI на loopback не подтверждает routed-network PTB и миграцию между интерфейсами. Windows и все сочетания опциональных расширений не охвачены текущей Linux CI-матрицей.

См. [HTTP/2](ext/http2/README.ru.md), [HTTP/3 и raw QUIC](ext/http3/README.ru.md) и [совместимость](https://server.localzet.com/current/compatibility).

## 7.3.0 and earlier / 7.3.0 и более ранние

See [published releases](https://github.com/localzet/Server/releases) / см. [опубликованные релизы](https://github.com/localzet/Server/releases).
