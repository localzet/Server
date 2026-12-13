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

namespace localzet;

use AllowDynamicProperties;
use localzet\Server\Connection\ConnectionInterface;
use localzet\Server\Connection\TcpConnection;
use localzet\Server\Connection\UdpConnection;
use localzet\Server\Events\EventInterface;
use localzet\Server\Events\EventLoopFactory;
use localzet\Server\Protocols\Http;
use localzet\Server\Protocols\Http2;
use localzet\Server\Protocols\Http3;
use localzet\Server\Protocols\ProtocolRegistry;
use localzet\Server\Runtime\HotUpgradeBroker;
use localzet\Server\Runtime\ListenerSocket;
use localzet\Server\Runtime\RollingReloadPolicy;
use localzet\Server\Runtime\RuntimeSnapshotStore;
use localzet\Server\Runtime\WorkerRestartPolicy;
use localzet\Server\Transport\Quic\QuicConnection;
use localzet\Server\Transport\Quic\QuicListener;
use localzet\Server\Transport\Quic\QuicSupervisorSlots;
use localzet\Server\Transport\Quic\QuicIpcChannel;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Localzet Server.
 *
 * Центральный supervisor и listening endpoint. API сохраняет привычную модель:
 * создаём Server instances, назначаем callbacks и один раз вызываем runAll().
 * На Unix master управляет worker-процессами; на Windows endpoint'ы работают
 * в одном процессе.
 *
 * Сохраняем исходную lifecycle-модель Localzet Events:
 * <code>
 * Localzet\Events = [
 *  'Server::Start' => fn($server = null){},
 *  'Server::Stop' => fn($server = null){},
 *  'Server::Reload' => fn($server = null){},
 *  'Server::Exit' => fn(['server', 'status', 'pid'] = []){},
 *
 *  'Server::Master::Stop' => fn(){},
 *  'Server::Master::Reload' => fn(){},
 * ];
 * </code>
 */
#[AllowDynamicProperties]
class Server
{
    /**
     * Версия Localzet Server.
     *
     * @var string
     */
    final public const VERSION = '7.6.0';

    /** Начальное состояние процесса. */
    public const STATUS_INITIAL = 0;

    /** Статус: запуск. */
    public const STATUS_STARTING = 1;

    /** Статус: работает. */
    public const STATUS_RUNNING = 2;

    /** Статус: остановка. */
    public const STATUS_SHUTDOWN = 4;

    /** Статус: перезагрузка. */
    public const STATUS_RELOADING = 8;

    protected const CONTROL_REQUEST_SHUTDOWN = "\x01";

    /**
     * Backlog по умолчанию. Backlog — максимальная длина очереди ожидающих соединений.
     */
    public const DEFAULT_BACKLOG = 102400;

    /**
     * Безопасное расстояние для соседних колонок CLI status.
     *
     * Константа сохранена из публичного API ветки 5.x для совместимости.
     *
     * @var int
     */
    public const UI_SAFE_LENGTH = 4;

    /**
     * Встроенные типы PHP-ошибок.
     *
     * Публичная таблица сохранена для кода, который использовал Localzet Server
     * как единый formatter ошибок до модернизации supervisor-а.
     *
     * @var array<int,string>
     */
    public const ERROR_TYPE = [
        E_ERROR => 'E_ERROR',
        E_WARNING => 'E_WARNING',
        E_PARSE => 'E_PARSE',
        E_NOTICE => 'E_NOTICE',
        E_CORE_ERROR => 'E_CORE_ERROR',
        E_CORE_WARNING => 'E_CORE_WARNING',
        E_COMPILE_ERROR => 'E_COMPILE_ERROR',
        E_COMPILE_WARNING => 'E_COMPILE_WARNING',
        E_USER_ERROR => 'E_USER_ERROR',
        E_USER_WARNING => 'E_USER_WARNING',
        E_USER_NOTICE => 'E_USER_NOTICE',
        2048 => 'E_STRICT',
        E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
        E_DEPRECATED => 'E_DEPRECATED',
        E_USER_DEPRECATED => 'E_USER_DEPRECATED',
    ];

    /**
     * Встроенные транспортные протоколы.
     *
     * @var array<string,string>
     */
    public const BUILD_IN_TRANSPORTS = ProtocolRegistry::LISTENER_TRANSPORTS;

    /**
     * Соответствие Localzet environment variables параметрам PHP SSL stream context.
     *
     * Комментарии у отдельных параметров намеренно оставлены рядом со значением:
     * это исходная документация конфигурации и одновременно подсказка при ревью.
     */
    public const CONTEXT_SSL = [
        'LOCALZET_SSL_PEER_NAME' => 'peer_name',                            // Имя узла. Если его значение не задано, имя выводится из hostname потока.
        'LOCALZET_SSL_VERIFY_PEER' => 'verify_peer',                        // Требовать проверки используемого SSL-сертификата.
        'LOCALZET_SSL_VERIFY_PEER_NAME' => 'verify_peer_name',              // Требовать проверки имени узла.
        'LOCALZET_SSL_SELF_SIGNED' => 'allow_self_signed',                  // Разрешить самоподписанные сертификаты.
        'LOCALZET_SSL_CAFILE' => 'cafile',                                  // Файл CA для проверки подлинности удалённого узла.
        'LOCALZET_SSL_CAPATH' => 'capath',                                  // Каталог CA-сертификатов, используемый если cafile не задан или сертификат не найден.
        'LOCALZET_SSL_CERT' => 'local_cert',                                // Локальный PEM-сертификат; может также содержать закрытый ключ и цепочку эмитента.
        'LOCALZET_SSL_CERT_KEY' => 'local_pk',                              // Отдельный файл приватного ключа для local_cert.
        'LOCALZET_SSL_CERT_PASS' => 'passphrase',                           // Пароль приватного ключа/local_cert.
        'LOCALZET_SSL_CERT_VERIFY_DEPTH' => 'verify_depth',                 // Максимальная допустимая глубина цепочки сертификатов.
        'LOCALZET_SSL_CIPHERS' => 'ciphers',                                // Список доступных алгоритмов шифрования.
        'LOCALZET_SSL_ALPN_PROTOCOLS' => 'alpn_protocols',                  // Comma-separated ALPN protocol list.
        'LOCALZET_SSL_CAPTURE_CERT' => 'capture_peer_cert',                 // Сохранить сертификат удалённого узла в контексте.
        'LOCALZET_SSL_CAPTURE_CERT_CHAIN' => 'capture_peer_cert_chain',     // Сохранить цепочку сертификатов удалённого узла.
        'LOCALZET_SSL_SNI' => 'SNI_enabled',                                // Включить SNI для нескольких сертификатов на одном IP.
        'LOCALZET_SSL_DISABLE_COMPRESSION' => 'disable_compression',        // Отключить TLS compression для защиты от CRIME.
        'LOCALZET_SSL_SECURITY_LEVEL' => 'security_level',                  // Уровень безопасности OpenSSL.
        'LOCALZET_SSL_PEER_FINGERPRINT' => 'peer_fingerprint',              // Проверять fingerprint удалённого сертификата.
    ];

    /** ID сервера. */
    public int $id = 0;

    /** Название для серверных процессов. */
    public string $name = 'none';

    /** Количество серверных процессов. */
    public int $count = 1;

    /** Unix-пользователь, под которым должен работать worker (для смены нужен root). */
    public string $user = '';

    /** Unix-группа, под которой должен работать worker (для смены нужен root). */
    public string $group = '';

    /** Разрешено ли заменять этот worker при reload. */
    public bool $reloadable = true;

    /** Повторно использовать порт через SO_REUSEPORT, если это поддерживается платформой. */
    public bool $reusePort = false;

    /** Протокол транспортного уровня. */
    public string $transport = 'tcp';

    /** Протокол уровня приложения. */
    public ?string $protocol = null;

    /** Предпочтительный event-loop backend для этого runtime. */
    public ?string $eventLoop = null;

    /** Сервер находится в процессе остановки. */
    public bool $stopping = false;

    /** Максимум обработанных сообщений до graceful recycle worker. 0 = без лимита. */
    public int $maxRequests = 0;

    /** Максимальное время жизни worker в секундах. 0 = без лимита. */
    public float $maxLifetime = 0.0;

    /** Максимальная память worker в байтах. 0 = без лимита. */
    public int $maxMemory = 0;

    /** Idle timeout для новых TCP-соединений. 0 = отключён. */
    public float $idleTimeout = 0.0;

    /**
     * Абсолютный deadline сборки одного protocol frame.
     *
     * В отличие от idleTimeout не продлевается каждым новым байтом, поэтому
     * защищает length-delimited/HTTP protocols от бесконечного slow-drip.
     * 0 = отключён.
     */
    public float $frameTimeout = 0.0;

    /** Максимальное число одновременно открытых TCP connections на worker. 0 = без лимита. */
    public int $maxConnections = 0;

    /** Максимальное время TLS handshake. 0 = отключён. */
    public float $tlsHandshakeTimeout = 10.0;

    /** @var array<int,TcpConnection|\localzet\Server\Connection\Http3Connection> */
    public array $connections = [];

    /** Настройки самостоятельного QUIC endpoint-а. @var array<string,int|string> */
    public array $quicOptions = [];

    /** Настройки миграции HTTP/3; по умолчанию fixed path. @var array<string,int> */
    public array $http3Options = [];

    /** После валидации peer path: (Http3Connection, string $previousAddress). @var ?callable */
    public $onHttp3PathValidated = null;

    /** Установленное QUIC-соединение. @var ?callable */
    public $onQuicConnection = null;

    /** Новый удалённый QUIC-поток. @var ?callable */
    public $onQuicStream = null;

    /** Ненадёжное QUIC-сообщение. @var ?callable */
    public $onQuicDatagram = null;

    /** ACK или оценка потери отслеживаемого QUIC-сообщения. @var ?callable */
    public $onQuicDatagramStatus = null;

    /** Диагностическая ошибка UDP-сокета, не привязанная к QUIC connection. @var ?callable */
    public $onQuicUdpError = null;

    /** Диагностика публичного UDP сокета broker-а; выполняется только в master. @var ?callable */
    public $onQuicBrokerUdpError = null;

    /** Успешная валидация нового пути QUIC. @var ?callable */
    public $onQuicPathValidated = null;

    /** Закрытое QUIC-соединение. @var ?callable */
    public $onQuicClose = null;

    /** Ошибка QUIC runtime или прикладного callback. @var ?callable */
    public $onQuicError = null;

    /** Выполняется при запуске server worker. @var ?callable */
    public $onServerStart = null;

    /** Runs after connection establishment; TLS listeners wait for a successful handshake. @var ?callable */
    public $onConnect = null;

    /** Выполняется перед завершением server-side WebSocket handshake. @var ?callable */
    public $onWebSocketConnect = null;

    /** Выполняется после успешного WebSocket handshake. @var ?callable */
    public $onWebSocketConnected = null;

    /** Выполняется при получении WebSocket Close frame. @var ?callable */
    public $onWebSocketClose = null;

    /** Выполняется при получении WebSocket Ping frame. @var ?callable */
    public $onWebSocketPing = null;

    /** Выполняется при получении WebSocket Pong frame. @var ?callable */
    public $onWebSocketPong = null;

    /** Выполняется при получении application message. @var ?callable */
    public $onMessage = null;

    /** Handles complete HTTP requests from HTTP/1.1, HTTP/2 and HTTP/3. @var ?callable */
    public $onHttpRequest = null;

    /** Получает потоковый HTTP-запрос сразу после разбора заголовков. @var ?callable */
    public $onHttpStreamRequest = null;

    /** Выполняется, когда соединение закрывается/другой конец присылает FIN. @var ?callable */
    public $onClose = null;

    /** Выполняется при ошибке соединения. @var ?callable */
    public $onError = null;

    /** Выполняется, когда send-buffer достигает high-water mark. @var ?callable */
    public $onBufferFull = null;

    /** Выполняется, когда send-buffer снова освобождается. @var ?callable */
    public $onBufferDrain = null;

    /** Выполняется при остановке worker. @var ?callable */
    public $onServerStop = null;

    /** Выполняется перед заменой worker при reload. @var ?callable */
    public $onServerReload = null;

    /** В режиме демона? */
    public static bool $daemonize = false;

    /**
     * Поток стандартного вывода.
     *
     * @var resource|null
     */
    public static $outputStream = null;
    /** Файл Stdout. */
    public static string $stdoutFile = '/dev/null';
    /** Файл для хранения PID master-процесса. */
    public static string $pidFile = '';
    /** Файл состояния master/worker процессов. */
    public static string $statusFile = '';
    /** Файл журнала Localzet Server. */
    public static string $logFile = '';
    /** Максимальный размер активного log-файла до ротации. */
    public static int $logFileMaxSize = 10_485_760;
    /** Глобальная петля событий текущего процесса. */
    public static ?EventInterface $globalEvent = null;
    /** Выполняется при перезагрузке master-процесса. @var ?callable */
    public static $onMasterReload = null;
    /** Выполняется при остановке master-процесса. @var ?callable */
    public static $onMasterStop = null;
    /** Выполняется при выходе server process. @var ?callable */
    public static $onServerExit = null;
    /** Явно заданный класс событийной петли. @var ?class-string<EventInterface> */
    public static ?string $eventLoopClass = null;
    /** Таймаут graceful stop дочерних процессов до принудительного завершения. */
    public static int $stopTimeout = 3;

    /** Базовая задержка повторного запуска аварийно упавшего worker. 0 = без backoff. */
    public static float $restartDelay = 0.10;

    /** Верхняя граница exponential crash backoff. */
    public static float $maxRestartDelay = 5.0;

    /**
     * Worker, проживший дольше этого интервала, считается стабильным:
     * следующая авария снова начинает backoff с базового значения.
     */
    public static float $stableWorkerTime = 10.0;

    /** Интервал записи лёгкого worker status snapshot. 0 = отключить heartbeat. */
    public static float $statusInterval = 1.0;

    /** Сколько ждать свежие worker snapshots в CLI status/connections. */
    public static float $statusRefreshTimeout = 0.75;

    /**
     * Текущая generation master image. Увеличивается после каждого успешного
     * zero-downtime hot-upgrade и выводится в status для диагностики деплоев.
     */
    public static int $generation = 1;

    /** Текущая CLI-команда. */
    public static string $command = '';

    /** Hot-upgrade запрошен signal handler'ом и будет выполнен из monitor loop. */
    protected static bool $hotUpgradeRequested = false;

    /** Новый PHP image сейчас восстанавливает supervisor state через broker. */
    protected static bool $hotUpgradeBootstrap = false;

    /** Аргументы исходного запуска, которые нужно сохранить при pcntl_exec(). */
    protected static array $startArguments = [];

    /** Аргументы команды, которые будут повторно использованы при restart/upgrade. */
    protected static array $commandArguments = [];

    /** @var array<int,self> */
    protected static array $servers = [];
    /** @var list<callable():void> */
    protected static array $beforeRunCallbacks = [];
    /** @var list<callable(self):void> */
    protected static array $workerStartCallbacks = [];
    protected static bool $workerStartCallbacksInvoked = false;
    /** @var array<int,array<int,int>> server object id -> child pids */
    protected static array $pidMap = [];
    /** @var array<int,int> child pid -> logical process id */
    protected static array $childIdMap = [];

    /** @var array<int,float> child pid -> fork timestamp */
    protected static array $childStartedAt = [];

    /** @var array<string,array{failures:int,last_crash:float}> */
    protected static array $restartState = [];

    /** @var list<array{server_id:int,logical_id:int,due_at:float,delay:float,failures:int}> */
    protected static array $pendingRestarts = [];

    protected static int $status = self::STATUS_INITIAL;
    protected static int $masterPid = 0;
    protected static bool $masterStopping = false;
    protected static bool $masterReloading = false;
    protected static bool $gracefulStop = false;
    /** @var \WeakMap<ConnectionInterface, true>|null */
    protected static ?\WeakMap $gracefulCloseAfterDispatch = null;
    protected static float $masterStopStartedAt = 0.0;
    protected static float $masterStartedAt = 0.0;
    protected static string $startFile = '';
    protected static bool $controlJson = false;

    /** @var resource|null */
    protected static $masterControlChannel = null;
    /** @var resource|null */
    protected static $workerControlChannel = null;
    protected static bool $shutdownChannelCloseOnExec = false;

    /**
     * Advisory startup lock for one entry script.
     *
     * PID-файл сам по себе не защищает от двух одновременных `start`: оба процесса
     * могут прочитать его до того, как один успеет записать свой PID. flock() закрывает
     * эту race и наследуется forked workers вместе с master process.
     *
     * @var resource|null
     */
    protected static $pidLockHandle = null;

    /**
     * В multi-process child только один Server instance является активным.
     * Остальные объекты унаследованы от master исключительно как bootstrap state.
     */
    protected static ?int $activeWorkerServerId = null;

    /** @var list<array{server_id:int,pid:int,graceful:bool}> */
    protected static array $reloadQueue = [];

    /** @var null|array{server_id:int,pid:int,graceful:bool,started_at:float} */
    protected static ?array $reloadCurrent = null;

    protected string $socketName = '';
    protected string $socketScheme = '';
    protected ?string $localSocket = null;
    /** @var resource|null */
    protected $mainSocket = null;
    /** @var resource|null */
    protected $http3Socket = null;
    private ?QuicListener $quicListener = null;
    private ?QuicSupervisorSlots $quicSlots = null;
    private ?QuicIpcChannel $quicWorkerChannel = null;
    private ?string $quicBoundAddress = null;
    /** @var array<string,int|string> */
    private array $quicRoutingOptions = [];
    /** @var resource|null */
    protected $socketContext = null;
    public stdClass $context;
    protected bool $pauseAccept = true;
    protected int $serverObjectId;
    protected int $processedMessages = 0;

    /**
     * Синхронные application callbacks, которые прямо сейчас исполняются.
     *
     * Нужны для graceful shutdown: POSIX signal может прервать PHP прямо внутри
     * onMessage, и закрывать этот socket до возврата callback было бы гонкой.
     *
     * @var array<int, ConnectionInterface>
     */
    protected array $activeDispatches = [];

    protected float $workerStartedAt = 0.0;
    protected int $workerPolicyTimerId = 0;
    protected int $statusTimerId = 0;

    public function __construct(?string $socketName = null, array $socketContext = [])
    {
        $this->serverObjectId = spl_object_id($this);
        $this->context = new stdClass();
        self::$servers[$this->serverObjectId] = $this;
        self::$pidMap[$this->serverObjectId] = [];

        if ($socketName !== null) {
            $this->socketName = $socketName;
            $socketContext['socket']['backlog'] ??= self::DEFAULT_BACKLOG;
            $this->parseSocketName();
            $this->applySslEnvironment($socketContext);
            if ($this->socketScheme === 'quic') {
                $this->quicOptions = $socketContext['quic'] ?? [];
                unset($socketContext['quic']);
            } else {
                self::configureAlpnOptions(
                    $socketContext,
                    $this->protocol === Http2::class,
                    $this->socketScheme === 'https' && $this->protocol === Http::class,
                );
            }
            $this->socketContext = stream_context_create($socketContext);
        }

        $this->onMessage = static function (): void {
        };
    }

    /** Запускает все зарегистрированные Server instances. */
    public static function runAll(): void
    {
        $arguments =
            is_array($_SERVER['argv'] ?? null)
                ? $_SERVER['argv']
                : [$_SERVER['SCRIPT_FILENAME'] ?? 'server.php'];
        self::runCli(array_values($arguments));
    }

    /** @param list<string> $arguments */
    private static function runCli(array $arguments): void
    {
        self::$commandArguments = $arguments;
        self::checkEnvironment();
        self::initializeRuntime();
        self::parseCommand();

        if (self::$command !== 'start') {
            self::executeControlCommand();
            return;
        }

        self::runBeforeRunCallbacks();
        self::$status = self::STATUS_STARTING;

        // После pcntl_exec() bootstrap создаёт Server objects заново. Вместо
        // повторного bind/startup-lock новый image восстанавливает descriptors и
        // topology у короткоживущего HotUpgradeBroker.
        if (self::$hotUpgradeBootstrap) {
            self::adoptHotUpgradeRuntime();
            return;
        }

        self::acquireStartupLock();
        if (self::$daemonize && DIRECTORY_SEPARATOR === '/') {
            self::daemonizeProcess();
        }

        self::$masterPid = getmypid() ?: 0;
        self::$masterStartedAt = microtime(true);
        self::setProcessTitle('localzet: master ' . basename(self::$startFile));
        self::writePidFile();

        if (DIRECTORY_SEPARATOR === '\\' || !function_exists('pcntl_fork')) {
            self::runSingleProcess();
            return;
        }

        self::initializeShutdownChannel();
        self::installMasterSignals();
        // Listening sockets создаются в master до fork и наследуются детьми.
        // Так несколько процессов делят один socket без SO_REUSEPORT и без race на bind().
        foreach (self::$servers as $server) {
            $server->listen();
        }
        self::forkAllServers();
        self::$status = self::STATUS_RUNNING;
        self::writeMasterStatusSnapshot();
        self::displayStartInfo();
        self::monitorChildren();
    }

    /** Registers a callback that runs once for a start command before listeners are bound. */
    public static function onBeforeRun(callable $callback): void
    {
        self::$beforeRunCallbacks[] = $callback;
    }

    /** Registers a callback that runs once per process after its event loop is ready. */
    public static function onWorkerStart(callable $callback): void
    {
        self::$workerStartCallbacks[] = $callback;
    }

    protected static function runBeforeRunCallbacks(): void
    {
        foreach (self::$beforeRunCallbacks as $callback) {
            $callback();
        }
    }

    protected static function runWorkerStartCallbacks(self $server): void
    {
        if (self::$workerStartCallbacksInvoked) {
            return;
        }
        self::$workerStartCallbacksInvoked = true;

        foreach (self::$workerStartCallbacks as $callback) {
            try {
                $callback($server);
            } catch (Throwable $exception) {
                self::requestShutdown(1, $exception);
                return;
            }

            if (self::$status === self::STATUS_SHUTDOWN) {
                return;
            }
        }
    }

    protected static function initializeShutdownChannel(): void
    {
        self::closeShutdownChannel();
        $pair = false;

        if (extension_loaded('sockets')) {
            $sockets = [];
            if (HotUpgradeBroker::createCloseOnExecPair($sockets)) {
                $pair = [];
                foreach ($sockets as $socket) {
                    $stream = @socket_export_stream($socket);
                    if (!is_resource($stream)) {
                        self::closeShutdownChannel();
                        throw new RuntimeException('Unable to export the worker shutdown channel.');
                    }
                    $pair[] = $stream;
                }
                self::$shutdownChannelCloseOnExec = true;
                unset($sockets);
            }
        }

        if ($pair === false) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        }
        if ($pair === false || count($pair) !== 2) {
            throw new RuntimeException('Unable to create the worker shutdown channel.');
        }

        self::$masterControlChannel = $pair[0];
        self::$workerControlChannel = $pair[1];
        stream_set_blocking(self::$masterControlChannel, false);
        stream_set_blocking(self::$workerControlChannel, false);
    }

    protected static function closeShutdownChannel(): void
    {
        foreach ([self::$masterControlChannel, self::$workerControlChannel] as $channel) {
            if (is_resource($channel)) {
                fclose($channel);
            }
        }
        self::$masterControlChannel = null;
        self::$workerControlChannel = null;
        self::$shutdownChannelCloseOnExec = false;
    }

    protected static function closeMasterControlChannelInWorker(): void
    {
        if (is_resource(self::$masterControlChannel)) {
            fclose(self::$masterControlChannel);
        }
        self::$masterControlChannel = null;
    }

    protected static function checkShutdownChannel(): void
    {
        if (!is_resource(self::$masterControlChannel)) {
            return;
        }

        $read = [self::$masterControlChannel];
        $write = [];
        $except = [];
        if (@stream_select($read, $write, $except, 0, 0) !== 1) {
            return;
        }

        $message = @fread(self::$masterControlChannel, 1024);
        if (is_string($message) && str_contains($message, self::CONTROL_REQUEST_SHUTDOWN)) {
            self::signalStop(true);
        }
    }

    /**
     * Создаёт listening socket. Можно вызвать вручную до runAll() для advanced setup.
     */
    public function listen(): void
    {
        if ($this->socketName === '') {
            return;
        }
        if ($this->quicWorkerChannel !== null) {
            $this->initializeQuicListener();
            $this->resumeAccept();
            return;
        }
        if (is_resource($this->mainSocket)) {
            if ($this->socketScheme === 'quic') {
                $this->validateListenerConfiguration();
            }
            $this->initializeHttp3Endpoint();
            $this->initializeQuicListener();
            $this->resumeAccept();
            return;
        }

        $this->parseSocketName();
        $this->validateListenerConfiguration();
        $this->configureSocketAlpn();
        $this->bindMainSocket();
        $this->bindOptionalHttp3Socket();
        try {
            $this->initializeHttp3Endpoint();
            $this->initializeQuicListener();
        } catch (Throwable $e) {
            $this->unlisten();
            throw $e;
        }
        $this->pauseAccept = false;
        $this->resumeAccept();
    }

    /** Validate optional protocol transports before opening the listener. */
    private function validateListenerConfiguration(): void
    {
        if ($this->http3Options !== []) {
            if ($this->protocol !== Http3::class && !$this->shouldBindHttp3Socket()) {
                throw new \InvalidArgumentException('http3Options requires an available HTTP/3 listener.');
            }
            Http3::migrationOptions($this);
        }
        if ($this->socketScheme === 'quic') {
            $socketOptions = is_resource($this->socketContext)
                ? (stream_context_get_options($this->socketContext)['socket'] ?? []) : [];
            if (!empty($socketOptions['so_reuseport'])) {
                throw new RuntimeException('QUIC requires exclusive UDP socket ownership.');
            }
            QuicListener::options($this, $this->sslOptions());
            if (($this->quicOptions['udp_pktinfo'] ?? 0) === 1
                && str_starts_with((string)parse_url($this->getSocketName(), PHP_URL_HOST), '[')) {
                // Без явного opt-in сохраняем прежний IPv6-only listener.
                $v6Only = ($this->quicOptions['udp_dual_stack'] ?? 0) !== 1;
                if (array_key_exists('ipv6_v6only', $socketOptions) && (bool)$socketOptions['ipv6_v6only'] !== $v6Only) {
                    throw new RuntimeException('QUIC ipv6_v6only conflicts with udp_dual_stack.');
                }
                stream_context_set_option($this->socketContext, 'socket', 'ipv6_v6only', $v6Only);
            }
            return;
        }
        if ($this->protocol === Http3::class) {
            Http3::assertAvailable();
            Http3::validateTlsOptions($this->sslOptions());
        }
        if ($this->transport === 'ssl' && $this->protocol === Http2::class
            && (!extension_loaded('localzet_http2') || !class_exists(\Localzet\Server\Native\Http2Session::class))) {
            throw new RuntimeException('The h2:// transport requires the localzet_http2 PHP extension.');
        }
        $sslOptions = $this->sslOptions();
        if ($this->shouldBindHttp3Socket()) {
            Http3::assertAvailable();
            Http3::validateTlsOptions($sslOptions);
        } elseif ($this->socketScheme === 'https'
            && $this->protocol === Http::class
            && extension_loaded('localzet_http3')
            && !Http3::supportsTlsOptions($sslOptions)) {
            self::log('HTTP/3 is disabled for this HTTPS listener because its TLS policy is not supported by the native endpoint.');
        }
    }

    /** Bind the listener's primary TCP or UDP socket. */
    private function bindMainSocket(): void
    {
        $this->mainSocket = ListenerSocket::bind(
            $this->localSocket,
            $this->socketName,
            $this->transport === 'udp',
            $this->socketContext,
            self::DEFAULT_BACKLOG,
            $this->reusePort,
        );
    }

    /** Bind the optional QUIC socket and release TCP if the paired bind fails. */
    private function bindOptionalHttp3Socket(): void
    {
        if ($this->shouldBindHttp3Socket()) {
            try {
                $this->bindHttp3Socket();
            } catch (Throwable $e) {
                ListenerSocket::close($this->mainSocket, self::$globalEvent);
                throw $e;
            }
        }
    }

    /** Initialize the HTTP/3 endpoint in the worker that owns QUIC state. */
    private function initializeHttp3Endpoint(): void
    {
        if ($this->usesHttp3Endpoint() && $this->isHttp3Worker() && self::$globalEvent !== null) {
            Http3::initialize($this, $this->http3Socket ?? $this->mainSocket, $this->sslOptions());
        }
    }

    private function initializeQuicListener(): void
    {
        if ($this->socketScheme === 'quic' && $this->quicListener === null && self::$globalEvent !== null) {
            if (($this->quicOptions['worker_broker'] ?? 0) === 1 && $this->quicWorkerChannel === null) {
                throw new RuntimeException('QUIC worker_broker requires Server::runAll() supervisor.');
            }
            $this->quicListener = new QuicListener(
                $this,
                self::$globalEvent,
                $this->quicWorkerChannel?->socket() ?? $this->mainSocket,
                $this->sslOptions(),
                $this->quicWorkerChannel,
                $this->quicBoundAddress,
                $this->quicRoutingOptions
            );
        }
    }

    /** @return array<int,QuicConnection> Идентификаторы локальны для этого endpoint-а. */
    public function getQuicConnections(): array
    {
        return $this->quicListener?->getConnections() ?? [];
    }

    /** @return array<string,mixed> */
    private function sslOptions(): array
    {
        if (!is_resource($this->socketContext)) {
            return [];
        }

        $options = stream_context_get_options($this->socketContext)['ssl'] ?? [];
        return is_array($options) ? $options : [];
    }

    public function unlisten(): void
    {
        $this->quicSlots?->close();
        $this->quicSlots = null;
        if ($this->quicListener !== null) {
            $listener = $this->quicListener;
            $this->quicListener = null;
            $listener->close();
        }
        if ($this->usesHttp3Endpoint()) {
            Http3::shutdown($this);
        }
        if ($this->quicWorkerChannel !== null) {
            $ipc = $this->quicWorkerChannel->socket();
            ListenerSocket::close($ipc, self::$globalEvent);
            $this->quicWorkerChannel = null;
            $this->quicRoutingOptions = [];
        }
        ListenerSocket::close($this->http3Socket, self::$globalEvent);
        ListenerSocket::close($this->mainSocket, self::$globalEvent);
        $this->pauseAccept = true;
    }

    /** @return resource|null */
    private function acceptSocket()
    {
        return $this->quicWorkerChannel?->socket() ?? $this->mainSocket;
    }

    /** Фактический адрес UDP listener, в том числе в broker worker-е без UDP descriptor. */
    public function getQuicBoundAddress(): ?string
    {
        if ($this->socketScheme !== 'quic') {
            return null;
        }
        return $this->quicBoundAddress ?? (is_resource($this->mainSocket) ? (stream_socket_get_name($this->mainSocket, false) ?: null) : null);
    }

    /** @return array{forwarded:int,sent:int,dropped:int,malformed:int,udp_errors:int,packet_too_big:int}|null */
    public function getQuicBrokerStats(): ?array
    {
        return $this->quicSlots?->broker()->statistics();
    }

    public function pauseAccept(): void
    {
        if ($this->pauseAccept || !is_resource($this->acceptSocket())) {
            return;
        }
        $this->pauseAccept = true;
        ListenerSocket::pause($this->acceptSocket(), self::$globalEvent);
        if ($this->isHttp3Worker()) {
            ListenerSocket::pause($this->http3Socket, self::$globalEvent);
        }
    }

    public function resumeAccept(): void
    {
        if ($this->stopping || !is_resource($this->acceptSocket()) || self::$globalEvent === null) {
            return;
        }
        $this->pauseAccept = false;
        ListenerSocket::resume(
            $this->acceptSocket(),
            self::$globalEvent,
            $this->transport === 'udp' ? $this->acceptUdpConnection(...) : $this->acceptTcpConnection(...),
        );
        if ($this->isHttp3Worker()) {
            ListenerSocket::resume($this->http3Socket, self::$globalEvent, $this->acceptHttp3Datagram(...));
        }
    }

    /** @internal */
    public function acceptTcpConnection($socket): void
    {
        $remote = '';
        $client = @stream_socket_accept($socket, 0, $remote);
        if (!is_resource($client)) {
            return;
        }

        if ($this->maxConnections > 0 && count($this->connections) >= $this->maxConnections) {
            // Listener всё равно accept'ит socket, чтобы backlog не забивался
            // соединениями, которые worker заведомо не сможет обслужить.
            ConnectionInterface::$statistics['connection_rejected']++;
            @fclose($client);
            return;
        }

        $connection = new TcpConnection(self::$globalEvent, $client, $remote);
        $connection->server = $this;
        $connection->transport = $this->transport;
        $connection->protocol = $this->protocol;
        $connection->onMessage = $this->dispatchMessage(...);
        $connection->setIdleTimeout($this->idleTimeout);
        $connection->setFrameTimeout($this->frameTimeout);
        $connection->setTlsHandshakeTimeout($this->tlsHandshakeTimeout);
        $connection->onError = $this->onError;
        $connection->onBufferFull = $this->onBufferFull;
        $connection->onBufferDrain = $this->onBufferDrain;
        $connection->onWebSocketConnect = $this->onWebSocketConnect;
        $connection->onWebSocketConnected = $this->onWebSocketConnected;
        $connection->onWebSocketClose = $this->onWebSocketClose;
        $connection->onWebSocketPing = $this->onWebSocketPing;
        $connection->onWebSocketPong = $this->onWebSocketPong;

        $this->connections[$connection->id] = $connection;
        // Connection removes itself from this collection internally on destroy(),
        // so application code is free to replace/chain onClose without leaking entries.
        $connection->onClose = $this->onClose;

        if ($this->transport === 'ssl') {
            $connection->setSslHandshakeCompleteCallback($this->completeTlsHandshake(...));
            $connection->enableSsl();
            return;
        }

        $this->dispatchConnect($connection);
    }

    private function dispatchConnect(TcpConnection $connection): void
    {
        if ($this->onConnect === null || $connection->getStatus() === TcpConnection::STATUS_CLOSED) {
            return;
        }

        try {
            ($this->onConnect)($connection);
        } catch (Throwable $e) {
            self::log($e);
            $connection->destroy();
        }
    }

    private function completeTlsHandshake(TcpConnection $connection): void
    {
        $negotiated = $connection->getTlsNegotiatedProtocol();
        if ($this->socketScheme === 'https' && $this->protocol === Http::class && $negotiated === 'h2') {
            if (!extension_loaded('localzet_http2')
                || !class_exists(\Localzet\Server\Native\Http2Session::class)) {
                $connection->destroy();
                return;
            }
            $connection->protocol = Http2::class;
        }

        if ($this->onConnect !== null) {
            $this->dispatchConnect($connection);
        }
    }

    /** @internal Accept one HTTP/3 datagram on the worker that owns QUIC state. */
    public function acceptHttp3Datagram($socket): void
    {
        if (!$this->isHttp3Worker()) {
            return;
        }
        $sslOptions = is_resource($this->socketContext)
            ? (stream_context_get_options($this->socketContext)['ssl'] ?? [])
            : [];
        Http3::acceptDatagram($this, $socket, $sslOptions);
    }

    /** @internal */
    public function acceptUdpConnection($socket): bool
    {
        if ($this->socketScheme === 'quic') {
            return $this->quicListener?->acceptDatagram() ?? false;
        }
        if ($this->protocol === Http3::class) {
            $sslOptions = is_resource($this->socketContext)
                ? (stream_context_get_options($this->socketContext)['ssl'] ?? [])
                : [];
            return Http3::acceptDatagram($this, $socket, $sslOptions);
        }

        $remote = '';
        $buffer = @stream_socket_recvfrom($socket, 65535, 0, $remote);
        if ($buffer === false || $remote === '') {
            return false;
        }

        $connection = new UdpConnection(self::$globalEvent, $socket, $remote);
        $connection->protocol = $this->protocol;
        $connection->onError = $this->onError;
        $connection->onClose = $this->onClose;

        try {
            $message = $this->protocol !== null ? ($this->protocol)::decode($buffer, $connection) : $buffer;
            if ($message !== null) {
                $this->dispatchMessage($connection, $message);
            }
        } catch (Throwable $e) {
            self::log($e);
            if ($this->onError !== null) {
                ($this->onError)($connection, 0, $e->getMessage());
            }
        }

        return true;
    }

    /**
     * Единая точка dispatch для TCP/UDP сообщений.
     *
     * Благодаря этому worker policies не завязаны на HTTP и одинаково работают
     * для WebSocket, custom protocols и обычного TCP/UDP приложения.
     */
    public function dispatchMessage(\localzet\Server\Connection\ConnectionInterface $connection, mixed $message): void
    {
        $this->processedMessages++;
        $connectionId = property_exists($connection, 'id') ? (int)$connection->id : spl_object_id($connection);
        $this->activeDispatches[$connectionId] = $connection;

        try {
            if ($message instanceof \localzet\Server\Protocols\HttpStreamRequestInterface
                && $this->onHttpStreamRequest !== null) {
                ($this->onHttpStreamRequest)($message, $connection);
            } elseif ($message instanceof \localzet\Server\Protocols\HttpRequestInterface && $this->onHttpRequest !== null) {
                ($this->onHttpRequest)($message, $connection);
            } elseif ($this->onMessage !== null) {
                ($this->onMessage)($connection, $message);
            }
        } finally {
            unset($this->activeDispatches[$connectionId]);

            // Graceful stop/reload мог прийти POSIX-сигналом прямо внутри callback.
            // В таком случае socket не трогаем до завершения callback и только
            // сейчас переводим его в half-close/flush lifecycle.
            if (
                self::$gracefulCloseAfterDispatch !== null
                && isset(self::$gracefulCloseAfterDispatch[$connection])
            ) {
                unset(self::$gracefulCloseAfterDispatch[$connection]);
                self::gracefullyCloseConnection($connection);
            }
        }

        if ($this->maxRequests > 0 && $this->processedMessages >= $this->maxRequests) {
            $this->requestWorkerRecycle('max_requests');
        }
    }

    /** Возвращает true, если connection прямо сейчас находится внутри onMessage. */
    protected function isDispatching(ConnectionInterface $connection): bool
    {
        $connectionId = property_exists($connection, 'id') ? (int)$connection->id : spl_object_id($connection);
        return isset($this->activeDispatches[$connectionId]);
    }

    /** Количество сообщений, обработанных текущим worker этим Server instance. */
    public function getProcessedMessages(): int
    {
        return $this->processedMessages;
    }

    /** Время жизни текущего worker/server instance в секундах. */
    public function getWorkerUptime(): float
    {
        return $this->workerStartedAt > 0 ? max(0.0, microtime(true) - $this->workerStartedAt) : 0.0;
    }

    public function getSocketName(): string
    {
        return $this->socketName;
    }

    /** Returns the automatic HTTP/3 Alt-Svc value for this HTTPS listener. */
    public function getHttp3AltSvcHeader(): ?string
    {
        if ($this->stopping || $this->socketScheme !== 'https' || !is_resource($this->http3Socket)) {
            return null;
        }

        $address = stream_socket_get_name($this->http3Socket, false);
        if (!is_string($address) || $address === '') {
            return null;
        }
        $separator = strrpos($address, ':');
        $port = $separator === false ? '' : substr($address, $separator + 1);
        if ($port === '' || !ctype_digit($port)) {
            return null;
        }

        return 'h3=":' . $port . '"; ma=86400';
    }

    /**
     * Получить основной listening socket.
     *
     * Метод сохранён из 5.x для advanced integrations и диагностических tools.
     *
     * @return resource|null
     */
    public function getMainSocket()
    {
        return $this->mainSocket;
    }

    /**
     * Совместимая таблица колонок старого CLI UI.
     *
     * Новый status renderer не обязан использовать её внутренне, но внешние
     * расширения 5.x могли переопределять/читать этот mapping.
     *
     * @return array<string,string>
     */
    public static function getUiColumns(): array
    {
        return [
            'proto' => 'transport',
            'user' => 'user',
            'server' => 'name',
            'socket' => 'statusSocket',
            'processes' => 'count',
            'state' => 'statusState',
        ];
    }

    /** Возвращает текущий режим graceful shutdown/reload. */
    public static function getGracefulStop(): bool
    {
        return self::$gracefulStop;
    }

    /**
     * Совместимый публичный entry-point смены Unix user/group.
     *
     * Реальная проверка выполняется новым fail-fast privilege drop кодом.
     */
    public function setUserAndGroup(): void
    {
        self::dropPrivileges($this);
    }

    public static function getAllServers(): array
    {
        return self::$servers;
    }

    public static function getStatus(): int
    {
        return self::$status;
    }

    /** Возвращает версию runtime. Сохранено для совместимости со старым Localzet API. */
    public static function getVersion(): string
    {
        return self::VERSION;
    }

    public static function getEventLoop(): EventInterface
    {
        if (self::$globalEvent !== null) {
            return self::$globalEvent;
        }
        self::$globalEvent = self::createEventLoop();
        self::$globalEvent->setErrorHandler(static fn (Throwable $e) => self::log($e));
        Timer::init(self::$globalEvent);
        return self::$globalEvent;
    }

    public static function stopAll(int $code = 0, mixed $log = ''): void
    {
        if (self::$status === self::STATUS_SHUTDOWN) {
            return;
        }
        self::$status = self::STATUS_SHUTDOWN;
        self::logShutdownReason($log);

        foreach (self::currentProcessServers() as $server) {
            self::stopServer($server);
        }

        if (self::$gracefulStop && self::hasOpenConnections()) {
            self::scheduleGracefulStopTimeout($code);
            return;
        }

        self::finalizeProcessStop($code);
    }

    /** Write an optional shutdown reason to the configured server log. */
    private static function logShutdownReason(mixed $log): void
    {
        if ($log !== '' && $log !== null && $log !== false) {
            self::log($log instanceof Throwable ? $log : (string)$log);
        }
    }

    /** Stop listeners and connections owned by one server in this process. */
    private static function stopServer(self $server): void
    {
        $server->stopping = true;
        // TCP listener больше не принимает соединения; QUIC должен продолжать
        // получать ACK и обновления flow control до завершения принятых запросов.
        $drainingQuic = false;
        if (self::$gracefulStop && $server->quicListener !== null) {
            try {
                $server->quicListener->beginDrain();
                $drainingQuic = $server->quicListener->hasPendingDrain();
            } catch (Throwable $e) {
                self::log($e);
            }
        }
        $drainingHttp3 = false;
        if (self::$gracefulStop && $server->usesHttp3Endpoint()) {
            try {
                $drainingHttp3 = Http3::beginDrain($server);
            } catch (Throwable $e) {
                self::log($e);
            }
        }
        if ($drainingQuic) {
            // Новые QUIC соединения запрещены, но существующим ещё нужны ACK.
            ListenerSocket::resume($server->acceptSocket(), self::$globalEvent, $server->acceptUdpConnection(...));
            $server->pauseAccept = true;
        } elseif ($drainingHttp3) {
            if ($server->protocol !== Http3::class) {
                ListenerSocket::close($server->mainSocket, self::$globalEvent);
            }
            // До остановки пользователь мог приостановить accept. Для уже
            // принятых QUIC streams восстанавливаем только UDP watcher.
            if ($server->pauseAccept && $server->isHttp3Worker()) {
                if ($server->protocol === Http3::class) {
                    ListenerSocket::resume($server->mainSocket, self::$globalEvent, $server->acceptUdpConnection(...));
                } else {
                    ListenerSocket::resume($server->http3Socket, self::$globalEvent, $server->acceptHttp3Datagram(...));
                }
            }
            $server->pauseAccept = true;
        } else {
            $server->unlisten();
        }

        foreach ($server->connections as $connection) {
            if ($drainingHttp3 && $connection instanceof \localzet\Server\Connection\Http3Connection) {
                continue;
            }
            self::stopConnection($server, $connection);
        }
    }

    /** Apply immediate or graceful shutdown handling to one connection. */
    private static function stopConnection(self $server, ConnectionInterface $connection): void
    {
        if (!self::$gracefulStop) {
            $connection->destroy();
            return;
        }

        if ($server->isDispatching($connection)) {
            // Defer socket close until user code returns from an async signal handler.
            self::$gracefulCloseAfterDispatch ??= new \WeakMap();
            self::$gracefulCloseAfterDispatch[$connection] = true;
            return;
        }

        self::gracefullyCloseConnection($connection);
    }

    /** Schedule final shutdown after active connections drain or the deadline passes. */
    private static function scheduleGracefulStopTimeout(int $code): void
    {
        // Монотонный срок не зависит от коррекции системных часов. В дочернем
        // процессе оставляем небольшой резерв для уборки до SIGKILL от master.
        $timeout = max(0.0, (float)self::$stopTimeout);
        if (self::$activeWorkerServerId !== null) {
            $timeout -= min(0.25, $timeout / 10);
        }
        $deadline = hrtime(true) / 1e9 + $timeout;
        Timer::add(0.05, static function () use ($deadline, $code): void {
            if (!self::hasOpenConnections()) {
                self::finalizeProcessStop($code);
                return;
            }
            if (hrtime(true) / 1e9 >= $deadline) {
                self::destroyOpenConnections();
                self::finalizeProcessStop($code);
            }
        });
    }

    /** Force-close every connection still owned by this process. */
    private static function destroyOpenConnections(): void
    {
        foreach (self::currentProcessServers() as $server) {
            foreach ($server->connections as $connection) {
                $connection->destroy();
            }
        }
    }

    /** Stops this process and asks its master to stop the full server group. */
    public static function requestShutdown(int $code = 0, mixed $log = ''): void
    {
        $currentPid = getmypid() ?: 0;
        if (self::$masterPid > 0 && self::$masterPid !== $currentPid) {
            if (!is_resource(self::$workerControlChannel)
                || @fwrite(self::$workerControlChannel, self::CONTROL_REQUEST_SHUTDOWN) !== 1
            ) {
                self::log('Unable to write to the Localzet master shutdown channel.');
            }

            self::$gracefulStop = true;
            self::stopAll($code, $log);
            return;
        }

        self::$gracefulStop = true;
        self::stopAll($code, $log);
    }

    protected static function hasOpenConnections(): bool
    {
        foreach (self::currentProcessServers() as $server) {
            if ($server->connections || Http3::hasPendingDrain($server)
                || ($server->quicListener?->hasPendingDrain() ?? false)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Даёт прикладному protocol корректно закрыть свою сессию перед TCP FIN.
     * WebSocket, например, обязан сначала отправить RFC 6455 Close frame.
     */
    protected static function gracefullyCloseConnection(ConnectionInterface $connection): void
    {
        try {
            if ($connection instanceof TcpConnection
                && $connection->protocol !== null
                && method_exists($connection->protocol, 'gracefulClose')) {
                ($connection->protocol)::gracefulClose($connection);
                return;
            }
            if (method_exists($connection, 'end')) {
                $connection->end();
            } else {
                $connection->close();
            }
        } catch (Throwable $e) {
            self::log($e);
            $connection->close();
        }
    }

    protected static function finalizeProcessStop(int $code): void
    {
        foreach (self::currentProcessServers() as $server) {
            if ($server->onServerStop !== null) {
                try {
                    ($server->onServerStop)($server);
                } catch (Throwable $e) {
                    self::log($e);
                }
            }
            if ($server->usesHttp3Endpoint() || $server->quicListener !== null) {
                $server->unlisten();
            }
            self::emitLifecycleEvent('Server::Stop', $server);
        }
        self::$globalEvent?->stop();
        if (DIRECTORY_SEPARATOR === '/' && function_exists('posix_getpid') && posix_getpid() !== self::$masterPid) {
            exit($code);
        }
    }

    public static function reloadAll(): void
    {
        self::$status = self::STATUS_RELOADING;
        foreach (self::$servers as $server) {
            if (!$server->reloadable) {
                continue;
            }
            if ($server->onServerReload !== null) {
                try {
                    ($server->onServerReload)($server);
                } catch (Throwable $e) {
                    self::log($e);
                }
            }
            self::emitLifecycleEvent('Server::Reload', $server);
        }
    }

    public static function log(string|Throwable $message): void
    {
        $text = $message instanceof Throwable
            ? sprintf("%s: %s in %s:%d\n%s", $message::class, $message->getMessage(), $message->getFile(), $message->getLine(), $message->getTraceAsString())
            : $message;
        $line = '[' . date('Y-m-d H:i:s') . '] ' . rtrim($text) . PHP_EOL;

        if (self::$logFile !== '') {
            self::appendLogLine($line);
        }
        if (!self::$daemonize) {
            @fwrite(STDERR, $line);
        }
    }

    /**
     * Совместимый безопасный вывод из старого Localzet Server.
     *
     * Поддерживает небольшой набор цветовых тегов, использовавшихся старым UI.
     * Если stdout не TTY или decoration отключена, теги просто удаляются.
     */
    public static function safeEcho(string $message, bool $decorated = true): void
    {
        $canDecorate = $decorated
            && defined('STDOUT')
            && function_exists('posix_isatty')
            && @posix_isatty(STDOUT);

        $colors = [
            '<red>' => "\033[31m", '</red>' => "\033[0m",
            '<green>' => "\033[32m", '</green>' => "\033[0m",
            '<yellow>' => "\033[33m", '</yellow>' => "\033[0m",
            '<blue>' => "\033[34m", '</blue>' => "\033[0m",
            '<magenta>' => "\033[35m", '</magenta>' => "\033[0m",
            '<cyan>' => "\033[36m", '</cyan>' => "\033[0m",
            '<white>' => "\033[37m", '</white>' => "\033[0m",
            '<bold>' => "\033[1m", '</bold>' => "\033[0m",
        ];

        $output = $canDecorate
            ? strtr($message, $colors)
            : preg_replace('/<\/?(?:red|green|yellow|blue|magenta|cyan|white|bold)>/', '', $message);

        @fwrite(defined('STDOUT') ? STDOUT : fopen('php://stdout', 'wb'), (string)$output);
    }

    /** Тип PHP error для совместимости со старым диагностическим API. */
    public static function getErrorType(int $type): string
    {
        return match ($type) {
            E_ERROR => 'E_ERROR',
            E_WARNING => 'E_WARNING',
            E_PARSE => 'E_PARSE',
            E_NOTICE => 'E_NOTICE',
            E_CORE_ERROR => 'E_CORE_ERROR',
            E_CORE_WARNING => 'E_CORE_WARNING',
            E_COMPILE_ERROR => 'E_COMPILE_ERROR',
            E_COMPILE_WARNING => 'E_COMPILE_WARNING',
            E_USER_ERROR => 'E_USER_ERROR',
            E_USER_WARNING => 'E_USER_WARNING',
            E_USER_NOTICE => 'E_USER_NOTICE',
            E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
            E_DEPRECATED => 'E_DEPRECATED',
            E_USER_DEPRECATED => 'E_USER_DEPRECATED',
            default => 'E_UNKNOWN',
        };
    }

    /** Публикует lifecycle в localzet/events, не связывая supervisor с event bus. */
    protected static function emitLifecycleEvent(string $eventName, mixed $payload = null): void
    {
        if (!class_exists(Events::class)) {
            return;
        }
        try {
            Events::emit($eventName, $payload);
        } catch (Throwable $e) {
            self::log($e);
        }
    }

    protected function parseSocketName(): void
    {
        if ($this->socketName === '') {
            return;
        }
        $definition = ProtocolRegistry::resolveListener($this->socketName);
        $this->socketScheme = $definition['scheme'];
        $this->protocol ??= $definition['protocol'];
        $this->transport = $definition['transport'];
        $this->localSocket = $definition['socket'];
    }

    /** Whether this HTTPS listener can enable its optional QUIC socket. */
    private function shouldBindHttp3Socket(): bool
    {
        if ($this->socketScheme !== 'https' || $this->protocol !== Http::class
            || !extension_loaded('localzet_http3')
            || !class_exists(\Localzet\Server\Native\Http3Endpoint::class)) {
            return false;
        }
        return Http3::supportsTlsOptions($this->sslOptions());
    }

    private function usesHttp3Endpoint(): bool
    {
        return $this->protocol === Http3::class || is_resource($this->http3Socket);
    }

    /** Whether the current process owns this listener's QUIC state. */
    private function isHttp3Worker(): bool
    {
        return self::$activeWorkerServerId === null
            || (self::$activeWorkerServerId === $this->serverObjectId && $this->id === 0);
    }

    /** Bind UDP to the address and port already assigned to the HTTPS TCP socket. */
    private function bindHttp3Socket(): void
    {
        $this->http3Socket = ListenerSocket::bindCompanionUdp($this->mainSocket, $this->socketName);
    }

    /** Selects ALPN defaults from the configured HTTP listener and available native transports. */
    private static function configureAlpnOptions(array &$context, bool $http2, bool $https = false): void
    {
        $configured = $context['ssl']['alpn_protocols'] ?? null;

        if ($http2) {
            $protocols = ['h2'];
        } elseif ($configured === null && $https) {
            $protocols = extension_loaded('localzet_http2') && class_exists(\Localzet\Server\Native\Http2Session::class)
                ? ['h2', 'http/1.1']
                : ['http/1.1'];
        } else {
            $protocols = array_values(array_filter(array_map('trim', explode(',', (string)($configured ?? 'http/1.1')))));
            if ((!$http2 && !$https)
                || !extension_loaded('localzet_http2')
                || !class_exists(\Localzet\Server\Native\Http2Session::class)) {
                $protocols = array_values(array_filter($protocols, static fn (string $protocol): bool => $protocol !== 'h2'));
            }
            if ($protocols === []) {
                $protocols = ['http/1.1'];
            }
        }

        $context['ssl']['alpn_protocols'] = implode(',', $protocols);
    }

    private function configureSocketAlpn(): void
    {
        if ($this->socketScheme === 'quic' || !is_resource($this->socketContext)) {
            return;
        }

        $options = stream_context_get_options($this->socketContext);
        self::configureAlpnOptions(
            $options,
            $this->protocol === Http2::class,
            $this->socketScheme === 'https' && $this->protocol === Http::class,
        );
        stream_context_set_option($this->socketContext, 'ssl', 'alpn_protocols', $options['ssl']['alpn_protocols']);
    }

    protected function applySslEnvironment(array &$context): void
    {
        foreach (self::CONTEXT_SSL as $env => $option) {
            $value = getenv($env);
            if ($value === false || $value === '') {
                continue;
            }
            if (in_array($option, ['verify_peer', 'verify_peer_name', 'allow_self_signed', 'capture_peer_cert', 'capture_peer_cert_chain', 'SNI_enabled', 'disable_compression'], true)) {
                $value = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $value;
            } elseif (in_array($option, ['verify_depth', 'security_level'], true) && is_numeric($value)) {
                $value = (int)$value;
            }
            $context['ssl'][$option] = $value;
        }
    }

    /**
     * Server instances, которые действительно исполняются в текущем процессе.
     *
     * В master/single-process режиме это все endpoints. В forked worker — только
     * его endpoint, чтобы stop hooks и drain не срабатывали для чужих workers.
     *
     * @return array<int,self>
     */
    protected static function currentProcessServers(): array
    {
        if (self::$activeWorkerServerId === null) {
            return self::$servers;
        }

        $server = self::$servers[self::$activeWorkerServerId] ?? null;
        return $server === null ? [] : [self::$activeWorkerServerId => $server];
    }

    /** Best-effort process titles для ps/top/system observability. */
    protected static function setProcessTitle(string $title): void
    {
        if (function_exists('cli_set_process_title')) {
            @cli_set_process_title($title);
        }
    }

    protected static function initializeRuntime(): void
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
        self::$startFile = $trace[array_key_last($trace)]['file'] ?? ($_SERVER['SCRIPT_FILENAME'] ?? 'server.php');
        self::$startArguments = self::$commandArguments !== []
            ? self::$commandArguments
            : [self::$startFile, 'start'];
        self::$hotUpgradeBootstrap = (string)getenv(HotUpgradeBroker::ENV_PATH) !== ''
            && (string)getenv(HotUpgradeBroker::ENV_TOKEN) !== '';

        $hash = substr(hash('sha256', self::$startFile), 0, 12);
        if (self::$pidFile === '') {
            self::$pidFile = sys_get_temp_dir() . '/localzet-server-' . $hash . '.pid';
        }
        if (self::$statusFile === '') {
            $runtimeDirectory = self::runtimeDirectoryPath();
            self::ensurePrivateDirectory($runtimeDirectory);
            self::$statusFile = $runtimeDirectory . '/server.status';
        }
        if (self::$logFile === '') {
            self::$logFile = dirname(self::$startFile) . '/localzet-server.log';
        }
    }

    /**
     * Захватывает lock конкретного entry script и не позволяет второму master
     * перезаписать PID/status уже работающего экземпляра.
     */
    protected static function acquireStartupLock(): void
    {
        if (self::$pidLockHandle !== null) {
            return;
        }

        $runtimeDirectory = self::runtimeDirectoryPath();
        self::ensurePrivateDirectory($runtimeDirectory);
        $lockFile = $runtimeDirectory . DIRECTORY_SEPARATOR . 'startup.lock';
        $handle = self::openSafeLockFile($lockFile);
        if (!is_resource($handle)) {
            throw new RuntimeException("Unable to open Localzet startup lock: {$lockFile}");
        }

        if (!@flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            $pid = self::readPidFile(self::$pidFile);
            $suffix = $pid > 0 ? " (PID {$pid})" : '';
            throw new RuntimeException('Localzet Server is already starting or running' . $suffix . '.');
        }

        // Старый Server мог не использовать lock. Поэтому после успешного flock
        // отдельно проверяем legacy PID-файл и не стартуем поверх живого master.
        $previousPid = self::readPidFile(self::$pidFile);
        if ($previousPid > 0 && self::isProcessAlive($previousPid)) {
            @flock($handle, LOCK_UN);
            fclose($handle);
            throw new RuntimeException("Localzet Server is already running (PID {$previousPid}).");
        }

        self::$pidLockHandle = $handle;
        if ($previousPid > 0) {
            @unlink(self::$pidFile);
        }
        self::cleanupStatusFiles();
    }

    protected static function runtimeDirectoryPath(): string
    {
        $hash = substr(hash('sha256', self::$startFile . "\0" . self::$pidFile), 0, 12);
        $owner = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        return sys_get_temp_dir() . '/localzet-server-' . $owner . '-' . $hash;
    }

    protected static function ensurePrivateDirectory(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
            throw new RuntimeException("Unable to create Localzet runtime directory: {$directory}");
        }
        clearstatcache(true, $directory);
        $stat = @lstat($directory);
        $owner = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        if ($stat === false || (($stat['mode'] & 0170000) !== 0040000) || $stat['uid'] !== $owner || (($stat['mode'] & 0077) !== 0)) {
            throw new RuntimeException("Localzet runtime directory must be a private directory owned by the current user: {$directory}");
        }
    }

    protected static function openSafeLockFile(string $file)
    {
        clearstatcache(true, $file);
        $stat = @lstat($file);
        if ($stat !== false && (($stat['mode'] & 0170000) !== 0100000 || $stat['uid'] !== (function_exists('posix_geteuid') ? posix_geteuid() : getmyuid()))) {
            throw new RuntimeException("Localzet startup lock must be a regular file owned by the current user: {$file}");
        }
        $handle = @fopen($file, 'c');
        if (!is_resource($handle)) {
            return false;
        }
        $opened = fstat($handle);
        $current = @lstat($file);
        if ($opened === false || $current === false || $opened['dev'] !== $current['dev'] || $opened['ino'] !== $current['ino'] || (($opened['mode'] & 0170000) !== 0100000)) {
            fclose($handle);
            throw new RuntimeException("Localzet startup lock changed while opening: {$file}");
        }
        @chmod($file, 0600);
        return $handle;
    }

    protected static function readPidFile(string $file): int
    {
        clearstatcache(true, $file);
        $stat = @lstat($file);
        if ($stat === false || (($stat['mode'] & 0170000) !== 0100000)
            || $stat['uid'] !== (function_exists('posix_geteuid') ? posix_geteuid() : getmyuid())) {
            return 0;
        }
        $handle = @fopen($file, 'rb');
        if (!is_resource($handle)) {
            return 0;
        }
        $opened = fstat($handle);
        $current = @lstat($file);
        if ($opened === false || $current === false || $opened['dev'] !== $current['dev'] || $opened['ino'] !== $current['ino']
            || (($opened['mode'] & 0170000) !== 0100000) || $opened['uid'] !== (function_exists('posix_geteuid') ? posix_geteuid() : getmyuid())) {
            fclose($handle);
            return 0;
        }
        $value = stream_get_contents($handle, 64);
        fclose($handle);
        return $value !== false && preg_match('/^[1-9][0-9]*$/D', trim($value)) === 1 ? (int)trim($value) : 0;
    }

    protected static function writePidFile(): void
    {
        self::writeFileAtomically(self::$pidFile, (string)self::$masterPid . "\n", 0600);
    }

    protected static function releaseStartupLock(): void
    {
        if (!is_resource(self::$pidLockHandle)) {
            self::$pidLockHandle = null;
            return;
        }
        @flock(self::$pidLockHandle, LOCK_UN);
        @fclose(self::$pidLockHandle);
        self::$pidLockHandle = null;
    }

    protected static function isProcessAlive(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        if (DIRECTORY_SEPARATOR === '/' && function_exists('posix_kill')) {
            return @posix_kill($pid, 0);
        }
        return false;
    }

    /**
     * Ждёт завершения старого master во время restart. Если supervisor не смог
     * остановиться за свой stopTimeout, control process делает последний SIGKILL,
     * иначе новый master рискует стартовать поверх занятого listener/PID lock.
     */
    protected static function waitForProcessExit(int $pid, float $timeout): void
    {
        $deadline = microtime(true) + max(0.1, $timeout);
        while (self::isProcessAlive($pid) && microtime(true) < $deadline) {
            usleep(50_000);
        }
        if (!self::isProcessAlive($pid)) {
            return;
        }

        if (defined('SIGKILL')) {
            @posix_kill($pid, SIGKILL);
            $killDeadline = microtime(true) + 1.0;
            while (self::isProcessAlive($pid) && microtime(true) < $killDeadline) {
                usleep(20_000);
            }
        }

        if (self::isProcessAlive($pid)) {
            throw new RuntimeException("Unable to stop previous Localzet master PID {$pid}.");
        }
    }

    protected static function checkEnvironment(): void
    {
        if (!in_array(PHP_SAPI, ['cli', 'phpdbg', 'micro', 'embed'], true)) {
            throw new RuntimeException('Localzet Server must run in CLI-like SAPI.');
        }
        if (PHP_VERSION_ID < 80100) {
            throw new RuntimeException('PHP 8.1 or newer is required.');
        }
    }

    protected static function parseCommand(): void
    {
        $arguments = self::$commandArguments;
        $command = $arguments[1] ?? 'start';
        self::$gracefulStop = self::hasCliOption($arguments, '-g', '--graceful');
        self::$daemonize = self::$daemonize || self::hasCliOption($arguments, '-d', '--daemon');
        self::$controlJson = in_array('--json', $arguments, true);

        if (in_array($command, ['-h', '--help'], true)) {
            $command = 'help';
        } elseif (in_array($command, ['-V', '--version'], true)) {
            $command = 'version';
        }

        $allowed = ['start', 'stop', 'restart', 'reload', 'upgrade', 'status', 'connections', 'capabilities', 'help', 'version'];
        if (!in_array($command, $allowed, true)) {
            throw new RuntimeException("Unknown Localzet command '{$command}'. Run 'php " . basename(self::$startFile) . " help'.");
        }
        self::$command = $command;
    }

    /** Сводит короткий и длинный флаги к одному значению для CLI-адаптеров. */
    private static function hasCliOption(array $arguments, string $short, string $long): bool
    {
        return in_array($short, $arguments, true) || in_array($long, $arguments, true);
    }

    protected static function executeControlCommand(): void
    {
        $pid = self::readPidFile(self::$pidFile);
        $alive = $pid > 0 && DIRECTORY_SEPARATOR === '/' && function_exists('posix_kill') && @posix_kill($pid, 0);

        switch (self::$command) {
            case 'help':
                self::displayCommandHelp();
                return;
            case 'version':
                echo 'Localzet Server ' . self::VERSION . PHP_EOL;
                return;
            case 'capabilities':
                self::displayCapabilities();
                return;
            case 'status':
            case 'connections':
                if (!$alive) {
                    echo self::$controlJson
                        ? json_encode(['running' => false], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
                        : "Localzet Server is not running\n";
                    return;
                }
                self::displayRuntimeStatus(self::$command === 'connections');
                return;
            case 'stop':
                if (!$alive) {
                    echo "Localzet Server is not running\n";
                    return;
                }
                @posix_kill($pid, self::$gracefulStop && defined('SIGQUIT') ? SIGQUIT : SIGINT);
                return;
            case 'reload':
                if (!$alive) {
                    throw new RuntimeException('Localzet Server is not running.');
                }
                $signal = self::$gracefulStop && defined('SIGUSR2') ? SIGUSR2 : SIGUSR1;
                @posix_kill($pid, $signal);
                return;
            case 'upgrade':
                if (!$alive) {
                    throw new RuntimeException('Localzet Server is not running.');
                }
                $status = self::readJsonFile(self::$statusFile);
                if (!RuntimeSnapshotStore::matchesMaster($status, $pid)
                    || !(bool)($status['capabilities']['hot_upgrade'] ?? false)) {
                    throw new RuntimeException(
                        'The running Localzet master does not advertise hot-upgrade support. '
                        . 'Run `restart -g` once to initialize hot-upgrade state on the running master.'
                    );
                }
                if (!defined('SIGHUP')) {
                    throw new RuntimeException('SIGHUP is not available on this platform.');
                }
                @posix_kill($pid, SIGHUP);
                return;
            case 'restart':
                if ($alive) {
                    $signal = self::$gracefulStop && defined('SIGQUIT') ? SIGQUIT : SIGINT;
                    @posix_kill($pid, $signal);
                    self::waitForProcessExit($pid, self::$stopTimeout + 1.0);
                }
                self::$command = 'start';
                if (isset(self::$commandArguments[1])) {
                    self::$commandArguments[1] = 'start';
                } else {
                    self::$commandArguments[] = 'start';
                }
                self::runCli(self::$commandArguments);
                return;
        }
    }

    protected static function displayCommandHelp(): void
    {
        $script = basename(self::$startFile ?: 'server.php');
        echo 'Localzet Server ' . self::VERSION . PHP_EOL . PHP_EOL;
        echo "Usage:\n"
            . "  php {$script} start [-d|--daemon]\n"
            . "  php {$script} stop [-g|--graceful]\n"
            . "  php {$script} restart [-g|--graceful] [-d|--daemon]\n"
            . "  php {$script} reload [-g|--graceful]\n"
            . "  php {$script} upgrade\n"
            . "  php {$script} status [--json]\n"
            . "  php {$script} connections [--json]\n"
            . "  php {$script} capabilities [--json]\n"
            . "  php {$script} version\n"
            . "  php {$script} help\n\n"
            . "Options:\n"
            . "  -d, --daemon     daemonize on Unix-like systems\n"
            . "  -g, --graceful   graceful stop/restart/reload\n"
            . "  --json   machine-readable status/connections/capabilities output\n\n"
            . "Notes:\n"
            . "  reload replaces workers from the already-running master image. Use restart\n"
            . "  after deploying changed PHP code when definitions may already be loaded in master.\n"
            . "  upgrade re-execs the master without rebinding listeners when runtime capabilities allow it.\n";
    }

    /**
     * Возвращает capabilities текущего PHP runtime, которые важны для Localzet.
     *
     * Команда `capabilities` использует тот же источник данных, что и status,
     * поэтому deployment scripts могут принимать решения без парсинга php -m.
     *
     * @return array<string,mixed>
     */
    protected static function runtimeCapabilities(): array
    {
        return [
            'fork' => DIRECTORY_SEPARATOR === '/' && function_exists('pcntl_fork'),
            'exec' => DIRECTORY_SEPARATOR === '/' && function_exists('pcntl_exec'),
            'signals' => DIRECTORY_SEPARATOR === '/' && function_exists('pcntl_signal'),
            'posix' => extension_loaded('posix'),
            'sockets' => extension_loaded('sockets'),
            'openssl' => extension_loaded('openssl'),
            'zlib' => extension_loaded('zlib'),
            'hot_upgrade' => HotUpgradeBroker::isSupported(),
            'event_loops' => EventLoopFactory::capabilities(),
        ];
    }

    /** Выводит capabilities в человекочитаемом или JSON формате. */
    protected static function displayCapabilities(): void
    {
        $capabilities = self::runtimeCapabilities();
        if (self::$controlJson) {
            echo json_encode(
                $capabilities,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            ) . PHP_EOL;
            return;
        }

        echo 'Localzet Server ' . self::VERSION . PHP_EOL;
        echo 'Hot upgrade: ' . ($capabilities['hot_upgrade'] ? 'yes' : 'no') . PHP_EOL;
        echo 'Fork/exec: ' . ($capabilities['fork'] ? 'yes' : 'no')
            . '/' . ($capabilities['exec'] ? 'yes' : 'no') . PHP_EOL;
        echo 'Event loops:' . PHP_EOL;
        foreach ($capabilities['event_loops'] as $name => $available) {
            echo '  ' . str_pad($name, 10) . ($available ? 'available' : 'unavailable') . PHP_EOL;
        }
    }

    /**
     * Стабильная идентичность listening endpoint для проверки hot-upgrade topology.
     *
     * Имя worker и application protocol сюда намеренно не входят: их можно менять
     * между generations без rebinding socket. Менять сам listen address/transport
     * через zero-downtime upgrade нельзя — для этого используется restart -g.
     */
    protected function hotUpgradeIdentity(int $index): string
    {
        if ($this->socketName === '') {
            return 'nosocket:' . $index;
        }
        return hash('sha256', $this->transport . '|' . $this->socketName . '|' . (int)$this->shouldBindHttp3Socket());
    }

    /**
     * Формирует supervisor topology, которую новый PHP image восстановит после exec.
     *
     * @return array<string,mixed>
     */
    protected static function buildHotUpgradeMetadata(): array
    {
        $servers = [];
        foreach (array_values(self::$servers) as $index => $server) {
            $workers = [];
            foreach (self::$pidMap[$server->serverObjectId] ?? [] as $pid) {
                $workers[] = [
                    'pid' => $pid,
                    'logical_id' => self::$childIdMap[$pid] ?? 0,
                    'started_at' => self::$childStartedAt[$pid] ?? microtime(true),
                ];
            }
            $servers[] = [
                'index' => $index,
                'identity' => $server->hotUpgradeIdentity($index),
                'socket_name' => $server->socketName,
                'transport' => $server->transport,
                'workers' => $workers,
                // Секрет передаётся только приватному descriptor broker, не status.
                'quic_broker_transfer' => $server->quicSlots === null ? null : [
                    'pool' => $server->quicSlots->transferMetadata(),
                    'pmtu_socket' => $server->quicOptions['pmtu_socket'] ?? 0,
                    'udp_error_queue' => $server->quicOptions['udp_error_queue'] ?? 0,
                    'udp_pktinfo' => $server->quicOptions['udp_pktinfo'] ?? 0,
                    'udp_dual_stack' => $server->quicOptions['udp_dual_stack'] ?? 0,
                    'udp_ipv6_scope' => $server->quicOptions['udp_ipv6_scope'] ?? 0,
                ],
            ];
        }

        return [
            'version' => self::VERSION,
            'master_pid' => self::$masterPid,
            'master_started_at' => self::$masterStartedAt,
            'generation' => self::$generation,
            'servers' => $servers,
        ];
    }

    /**
     * Запускает новый PHP image в том же master PID без остановки listeners.
     *
     * Алгоритм:
     *  1. fork broker, который временно удерживает startup-lock и listen sockets;
     *  2. broker публикует Unix control socket с одноразовым random token;
     *  3. master делает pcntl_exec(PHP_BINARY, ...), сохраняя PID;
     *  4. новый bootstrap получает descriptors через SCM_RIGHTS;
     *  5. старые workers заменяются rolling-порядком уже новым master image.
     */
    protected static function performHotUpgrade(): void
    {
        self::$hotUpgradeRequested = false;
        if (!HotUpgradeBroker::isSupported()) {
            self::log('Hot upgrade requested, but this runtime does not support SCM_RIGHTS/pcntl_exec.');
            return;
        }
        if (!self::$shutdownChannelCloseOnExec) {
            self::log('Hot upgrade aborted: shutdown channel descriptors cannot be closed on exec.');
            return;
        }
        if (!is_resource(self::$pidLockHandle)) {
            self::log('Hot upgrade aborted: startup lock is not available.');
            return;
        }

        $resources = ['startup-lock' => self::$pidLockHandle];
        if (!is_resource(self::$masterControlChannel) || !is_resource(self::$workerControlChannel)) {
            self::log('Hot upgrade aborted: worker shutdown channel is not available.');
            return;
        }
        $resources['shutdown:master'] = self::$masterControlChannel;
        $resources['shutdown:worker'] = self::$workerControlChannel;
        foreach (array_values(self::$servers) as $index => $server) {
            if ($server->socketName !== '') {
                if (!is_resource($server->mainSocket)) {
                    self::log("Hot upgrade aborted: listener #{$index} is not open.");
                    return;
                }
                $resources['listener:' . $index] = $server->mainSocket;
                if (is_resource($server->http3Socket)) {
                    $resources['listener:http3:' . $index] = $server->http3Socket;
                }
            }
        }

        try {
            foreach (array_values(self::$servers) as $index => $server) {
                if ($server->quicSlots !== null) {
                    if (count(self::$pidMap[$server->serverObjectId] ?? []) !== $server->count) {
                        throw new RuntimeException('QUIC hot upgrade requires all worker processes.');
                    }
                    $resources += $server->quicSlots->transferResources($index);
                }
            }
            $ticket = HotUpgradeBroker::fork(self::buildHotUpgradeMetadata(), $resources);
        } catch (Throwable $e) {
            self::log($e);
            return;
        }

        self::$status = self::STATUS_RELOADING;
        self::writeMasterStatusSnapshot();
        self::log(sprintf(
            'Hot upgrade generation %d -> %d requested for master PID %d.',
            self::$generation,
            self::$generation + 1,
            self::$masterPid
        ));

        $environment = getenv();
        if (!is_array($environment)) {
            $environment = [];
        }
        $environment[HotUpgradeBroker::ENV_PATH] = $ticket['path'];
        $environment[HotUpgradeBroker::ENV_TOKEN] = $ticket['token'];

        // Повторный bootstrap должен видеть тот же application argv, но master уже
        // daemonized (если требовалось), поэтому control-only flags не повторяем.
        $arguments = self::$startArguments ?: [self::$startFile, 'start'];
        $arguments[0] = self::$startFile;
        if (isset($arguments[1]) && !str_starts_with((string)$arguments[1], '-')) {
            $arguments[1] = 'start';
        } else {
            array_splice($arguments, 1, 0, ['start']);
        }
        $arguments = array_values(array_filter(
            $arguments,
            static fn (string $argument, int $index): bool => $index < 2
                || !in_array($argument, ['-d', '--daemon', '-g', '--graceful', '--json'], true),
            ARRAY_FILTER_USE_BOTH
        ));

        // Успешный pcntl_exec() не возвращается. Если управление продолжилось,
        // exec завершился ошибкой и старый master обязан остаться работоспособным.
        @pcntl_exec(PHP_BINARY, $arguments, $environment);

        $error = error_get_last();
        if (defined('SIGTERM')) {
            @posix_kill($ticket['pid'], SIGTERM);
        }
        @unlink($ticket['path']);
        self::$status = self::STATUS_RUNNING;
        self::writeMasterStatusSnapshot();
        self::log('Hot upgrade exec failed: ' . ($error['message'] ?? 'unknown pcntl_exec error'));
    }

    /**
     * Восстанавливает master после pcntl_exec() и запускает rolling replacement.
     */
    protected static function adoptHotUpgradeRuntime(): void
    {
        if (!HotUpgradeBroker::isSupported()) {
            throw new RuntimeException('This PHP image cannot receive Localzet hot-upgrade descriptors.');
        }

        $transfer = HotUpgradeBroker::receiveFromEnvironment();
        $metadata = $transfer['metadata'];
        $resources = $transfer['resources'];

        self::$masterPid = getmypid() ?: 0;
        if ((int)($metadata['master_pid'] ?? 0) !== self::$masterPid) {
            throw new RuntimeException('Hot-upgrade master PID changed unexpectedly.');
        }

        $startupLock = $resources['startup-lock'] ?? null;
        if (!is_resource($startupLock)) {
            throw new RuntimeException('Hot-upgrade startup lock descriptor was not received.');
        }
        self::$pidLockHandle = $startupLock;
        self::$generation = max(1, (int)($metadata['generation'] ?? 1) + 1);
        self::$masterStartedAt = (float)($metadata['master_started_at'] ?? microtime(true));
        self::$masterStopping = false;
        self::$masterReloading = false;
        self::$pendingRestarts = [];
        self::$restartState = [];
        self::$reloadQueue = [];
        self::$reloadCurrent = null;
        self::setProcessTitle('localzet: master ' . basename(self::$startFile));
        self::writePidFile();

        $oldServers = is_array($metadata['servers'] ?? null) ? array_values($metadata['servers']) : [];
        $newServers = array_values(self::$servers);
        $topologyMatches = count($oldServers) === count($newServers);
        foreach ($newServers as $index => $server) {
            $transferBroker = $oldServers[$index]['quic_broker_transfer'] ?? null;
            $wantsBroker = $server->socketScheme === 'quic' && ($server->quicOptions['worker_broker'] ?? 0) === 1;
            if ($wantsBroker !== is_array($transferBroker)) {
                $topologyMatches = false;
                break;
            }
            if ($wantsBroker) {
                $pool = $transferBroker['pool'] ?? [];
                $ids = array_column($oldServers[$index]['workers'] ?? [], 'logical_id');
                sort($ids);
                $key = base64_decode((string)($pool['key'] ?? ''), true);
                if ($server->count < 2 || $server->count > 64
                    || $key === false || strlen($key) !== 32
                    || !method_exists(\Localzet\Server\Native\QuicEndpoint::class, 'markBrokerSocketCloseOnExec')
                    || ($pool['count'] ?? null) !== $server->count
                    || ($pool['slots'] ?? null) !== range(0, $server->count - 1)
                    || $ids !== $pool['slots']
                    || ($transferBroker['pmtu_socket'] ?? null) !== ($server->quicOptions['pmtu_socket'] ?? 0)
                    || ($transferBroker['udp_error_queue'] ?? null) !== ($server->quicOptions['udp_error_queue'] ?? 0)
                    || ($transferBroker['udp_pktinfo'] ?? 0) !== ($server->quicOptions['udp_pktinfo'] ?? 0)
                    || ($transferBroker['udp_dual_stack'] ?? 0) !== ($server->quicOptions['udp_dual_stack'] ?? 0)
                    || ($transferBroker['udp_ipv6_scope'] ?? 0) !== ($server->quicOptions['udp_ipv6_scope'] ?? 0)) {
                    $topologyMatches = false;
                    break;
                }
                foreach ($pool['slots'] as $slot) {
                    if (!is_resource($resources["quic:{$index}:{$slot}"] ?? null)) {
                        $topologyMatches = false;
                        break 2;
                    }
                }
            }
        }

        if ($topologyMatches) {
            foreach ($newServers as $index => $server) {
                $oldIdentity = (string)($oldServers[$index]['identity'] ?? '');
                if ($oldIdentity !== $server->hotUpgradeIdentity($index)) {
                    $topologyMatches = false;
                    break;
                }
            }
        }

        if (!$topologyMatches) {
            self::recoverFromHotUpgradeTopologyChange($metadata, $resources);
            return;
        }

        self::$pidMap = [];
        self::$childIdMap = [];
        self::$childStartedAt = [];

        foreach ($newServers as $index => $server) {
            self::$pidMap[$server->serverObjectId] = [];

            if ($server->socketName !== '') {
                $listener = $resources['listener:' . $index] ?? null;
                if (!is_resource($listener)) {
                    throw new RuntimeException("Hot-upgrade listener #{$index} was not received.");
                }
                stream_set_blocking($listener, false);
                $server->mainSocket = $listener;
                if ($server->shouldBindHttp3Socket()) {
                    $http3Listener = $resources['listener:http3:' . $index] ?? null;
                    if (!is_resource($http3Listener)) {
                        throw new RuntimeException("Hot-upgrade HTTP/3 listener #{$index} was not received.");
                    }
                    stream_set_blocking($http3Listener, false);
                    $server->http3Socket = $http3Listener;
                }
                $server->pauseAccept = true;
            }

            $transferBroker = $oldServers[$index]['quic_broker_transfer'] ?? null;
            if (is_array($transferBroker)) {
                QuicListener::options($server, $server->sslOptions());
                $pool = $transferBroker['pool'];
                $key = base64_decode((string)($pool['key'] ?? ''), true);
                if ($key === false || strlen($key) !== 32) {
                    throw new RuntimeException('Invalid inherited QUIC routing key.');
                }
                $server->quicSlots = $server->createQuicSupervisorSlots($key);
                foreach ($pool['slots'] as $slot) {
                    $ipc = $resources["quic:{$index}:{$slot}"] ?? null;
                    if (!is_resource($ipc)) {
                        throw new RuntimeException('Missing inherited QUIC IPC descriptor.');
                    }
                    $server->quicSlots->adoptChannel($slot, $ipc);
                }
            }

            foreach ($oldServers[$index]['workers'] ?? [] as $worker) {
                $pid = (int)($worker['pid'] ?? 0);
                if ($pid <= 0) {
                    continue;
                }
                self::$pidMap[$server->serverObjectId][$pid] = $pid;
                self::$childIdMap[$pid] = (int)($worker['logical_id'] ?? 0);
                self::$childStartedAt[$pid] = (float)($worker['started_at'] ?? microtime(true));
            }
        }

        $masterControlChannel = $resources['shutdown:master'] ?? null;
        $workerControlChannel = $resources['shutdown:worker'] ?? null;
        if (!is_resource($masterControlChannel) || !is_resource($workerControlChannel)) {
            throw new RuntimeException('Hot-upgrade shutdown channel descriptors were not received.');
        }
        self::$masterControlChannel = $masterControlChannel;
        self::$workerControlChannel = $workerControlChannel;
        self::$shutdownChannelCloseOnExec = true;
        stream_set_blocking(self::$masterControlChannel, false);
        stream_set_blocking(self::$workerControlChannel, false);
        self::installMasterSignals();
        self::$status = self::STATUS_RUNNING;
        self::writeMasterStatusSnapshot();
        self::log(sprintf(
            'Hot upgrade adopted generation %d in master PID %d; starting rolling worker replacement.',
            self::$generation,
            self::$masterPid
        ));

        // Все унаследованные workers исполняют старый PHP image. Заменяем их
        // строго по одному, чтобы listener всё время оставался обслуживаемым.
        self::signalReload(true);
        self::monitorChildren();
    }

    /**
     * Safety fallback на случай изменения listener topology между generations.
     *
     * Zero-downtime гарантия распространяется только на неизменный набор listen
     * endpoints. Если bootstrap изменил адрес/transport, новый master аккуратно
     * дренирует старых workers и выполняет обычный bind уже новой topology вместо
     * того, чтобы оставить orphan processes или silently использовать старый port.
     *
     * @param array<string,mixed> $metadata
     * @param array<string,mixed> $resources
     */
    protected static function recoverFromHotUpgradeTopologyChange(array $metadata, array $resources): void
    {
        self::log('Hot-upgrade listener topology changed; falling back to graceful topology restart.');

        $oldPids = [];
        foreach ($metadata['servers'] ?? [] as $server) {
            foreach ($server['workers'] ?? [] as $worker) {
                $pid = (int)($worker['pid'] ?? 0);
                if ($pid > 0) {
                    $oldPids[] = $pid;
                }
            }
        }

        $signal = defined('SIGQUIT') ? SIGQUIT : SIGTERM;
        foreach ($oldPids as $pid) {
            @posix_kill($pid, $signal);
        }

        $deadline = microtime(true) + max(0.1, self::$stopTimeout);
        while ($oldPids !== [] && microtime(true) < $deadline) {
            $status = 0;
            $pid = pcntl_wait($status, WNOHANG);
            if ($pid > 0) {
                $oldPids = array_values(array_filter($oldPids, static fn (int $candidate): bool => $candidate !== $pid));
                continue;
            }
            usleep(20_000);
        }
        foreach ($oldPids as $pid) {
            @posix_kill($pid, SIGKILL);
        }
        while (pcntl_wait($status, WNOHANG) > 0) {
            // Reap остатки старой generation до создания новых workers.
        }

        foreach ($resources as $label => $resource) {
            if ($label !== 'startup-lock' && is_resource($resource)) {
                @fclose($resource);
            }
        }

        self::$pidMap = [];
        self::$childIdMap = [];
        self::$childStartedAt = [];
        foreach (self::$servers as $server) {
            self::$pidMap[$server->serverObjectId] = [];
            $server->mainSocket = null;
            $server->http3Socket = null;
            $server->pauseAccept = true;
            $server->listen();
        }

        self::initializeShutdownChannel();
        self::installMasterSignals();
        self::forkAllServers();
        self::$status = self::STATUS_RUNNING;
        self::writeMasterStatusSnapshot();
        self::monitorChildren();
    }

    protected static function runSingleProcess(): void
    {
        self::$masterPid = getmypid() ?: 0;
        self::$activeWorkerServerId = null;
        self::setProcessTitle('localzet: single ' . basename(self::$startFile));
        self::$globalEvent = self::createEventLoop();
        self::$globalEvent->setErrorHandler(static fn (Throwable $e) => self::log($e));
        Timer::init(self::$globalEvent);

        foreach (self::$servers as $server) {
            self::runWorkerStartCallbacks($server);
            if (self::$status === self::STATUS_SHUTDOWN) {
                break;
            }

            $server->listen();
            if ($server->onServerStart !== null) {
                ($server->onServerStart)($server);
            }
            self::emitLifecycleEvent('Server::Start', $server);
            self::setupWorkerRuntime($server);
        }
        if (self::$status !== self::STATUS_SHUTDOWN) {
            self::$status = self::STATUS_RUNNING;
            self::writeMasterStatusSnapshot();
            self::displayStartInfo();
        }
        self::$globalEvent->run();

        // В single-process режиме нет master wait-loop, поэтому финальную уборку
        // выполняем здесь после остановки event loop.
        self::cleanupSingleProcess();
    }

    protected static function cleanupSingleProcess(): void
    {
        @unlink(self::$pidFile);
        self::cleanupStatusFiles();
        self::releaseStartupLock();
        if (self::$onMasterStop !== null) {
            try {
                (self::$onMasterStop)();
            } catch (Throwable $e) {
                self::log($e);
            }
        }
        self::emitLifecycleEvent('Server::Master::Stop');
    }

    protected static function forkAllServers(): void
    {
        foreach (self::$servers as $server) {
            for ($i = 0; $i < max(1, $server->count); $i++) {
                self::forkOne($server, $i);
            }
        }
    }

    private function createQuicSupervisorSlots(?string $routingKey = null): QuicSupervisorSlots
    {
        return new QuicSupervisorSlots(
            $this->mainSocket,
            new \localzet\Server\Events\Select(),
            $this->count,
            static fn (Throwable $e) => self::log($e),
            pmtuSocket: ($this->quicOptions['pmtu_socket'] ?? 0) === 1,
            onUdpError: ($this->quicOptions['udp_error_queue'] ?? 0) === 1
                ? function (array $record): void {
                    if ($this->onQuicBrokerUdpError !== null) {
                        ($this->onQuicBrokerUdpError)($record);
                    }
                }
            : null,
            routingKey: $routingKey,
            packetInfo: ($this->quicOptions['udp_pktinfo'] ?? 0) === 1,
            allowScoped: ($this->quicOptions['udp_ipv6_scope'] ?? 0) === 1,
        );
    }

    protected static function forkOne(self $server, int $id): void
    {
        if ($server->socketScheme === 'quic' && ($server->quicOptions['worker_broker'] ?? 0) === 1) {
            $server->quicSlots ??= $server->createQuicSupervisorSlots();
            $server->quicSlots->prepare($id);
        }
        $pid = pcntl_fork();
        if ($pid < 0) {
            $server->quicSlots?->cancel();
            throw new RuntimeException('pcntl_fork failed.');
        }
        if ($pid > 0) {
            $server->quicSlots?->commitParent();
            self::$pidMap[$server->serverObjectId][$pid] = $pid;
            self::$childIdMap[$pid] = $id;
            self::$childStartedAt[$pid] = microtime(true);
            self::writeMasterStatusSnapshot();
            return;
        }

        // Child process.
        //
        // startup flock принадлежит master supervisor. После fork файловый
        // descriptor наследуется worker'ом и ссылается на тот же open-file
        // description. Если worker оставит его открытым, аварийно погибший master
        // не освободит lock: живые workers заблокируют последующий recovery start.
        // Здесь descriptor только закрывается — LOCK_UN вызывать нельзя, потому что
        // это сняло бы общий flock также у master.
        if (is_resource(self::$pidLockHandle)) {
            @fclose(self::$pidLockHandle);
            self::$pidLockHandle = null;
        }
        self::closeMasterControlChannelInWorker();

        // Каждый worker наследует все master IPC ends, но оставляет только свой.
        if ($server->quicSlots !== null) {
            $server->quicBoundAddress = $server->getQuicBoundAddress();
            $child = $server->quicSlots->takeChild();
            $server->quicSlots = null;
            $server->quicWorkerChannel = $child['channel'];
            $server->quicRoutingOptions = $child['options'];
            ListenerSocket::close($server->mainSocket, null);
        }

        self::$masterPid = (int)(posix_getppid() ?: 0);
        self::$activeWorkerServerId = $server->serverObjectId;
        self::setProcessTitle(sprintf('localzet: worker %s #%d', $server->name, $id));
        foreach (self::$servers as $candidate) {
            if ($candidate !== $server) {
                $candidate->unlisten();
            }
        }
        $server->id = $id;
        self::$globalEvent = self::createEventLoop($server->eventLoop);
        self::$globalEvent->setErrorHandler(static fn (Throwable $e) => self::log($e));
        Timer::init(self::$globalEvent);
        self::installChildSignals($server);
        self::dropPrivileges($server);
        self::runWorkerStartCallbacks($server);
        $server->listen();
        if ($server->onServerStart !== null) {
            ($server->onServerStart)($server);
        }
        self::emitLifecycleEvent('Server::Start', $server);
        self::setupWorkerRuntime($server);
        self::$status = self::STATUS_RUNNING;
        self::$globalEvent->run();
        exit(0);
    }

    /** Master опрашивает UDP/IPC broker-ов вместе с waitpid. */
    private static function pollQuicBrokers(): void
    {
        $read = [];
        $owners = [];
        foreach (self::$servers as $server) {
            $broker = $server->quicSlots?->broker();
            if ($broker !== null) {
                $broker->pollUdpErrors();
                foreach ($broker->readableSockets() as $socket) {
                    $read[] = $socket;
                    $owners[(int)$socket] = $broker;
                }
            }
        }
        if ($read === []) {
            usleep(50_000);
            return;
        }
        $write = $except = [];
        if (@stream_select($read, $write, $except, 0, 50_000) === false) {
            // EINTR при сигнале; не создаём busy loop.
            usleep(1_000);
            return;
        }
        foreach ($read as $socket) {
            $owners[(int)$socket]->dispatchReadable($socket);
        }
    }

    protected static function monitorChildren(): void
    {
        // Используем WNOHANG, чтобы PHP регулярно возвращался из waitpid и мог
        // гарантированно выполнить async signal handlers. На некоторых Unix-сборках
        // блокирующий wait() автоматически перезапускается после сигнала, из-за чего
        // master успевает пометить shutdown только после выхода одного из workers.
        while (true) {
            self::checkShutdownChannel();
            self::runDueRestarts();

            if (self::$hotUpgradeRequested && !self::$masterStopping && !self::$masterReloading) {
                self::performHotUpgrade();
            }

            $status = 0;
            $pid = pcntl_wait($status, WNOHANG);

            if ($pid > 0) {
                self::handleChildExit($pid, $status);
                continue;
            }

            if (RollingReloadPolicy::gracefulDeadlineExpired(self::$reloadCurrent, microtime(true), self::$stopTimeout)) {
                @posix_kill(self::$reloadCurrent['pid'], SIGKILL);
                // Не сбрасываем reloadCurrent здесь: handleChildExit() завершит шаг
                // и только после reap поднимет replacement worker.
                self::$reloadCurrent['started_at'] = PHP_FLOAT_MAX;
            }

            if (self::$masterStopping) {
                if (!self::hasChildProcesses()) {
                    break;
                }

                // Graceful shutdown ограничен stopTimeout. Если worker завис внутри
                // пользовательского callback или системного вызова, master не должен
                // оставаться вечным zombie-supervisor'ом.
                if (self::$masterStopStartedAt > 0
                    && microtime(true) - self::$masterStopStartedAt >= self::$stopTimeout) {
                    foreach (self::$pidMap as $pids) {
                        foreach ($pids as $childPid) {
                            @posix_kill($childPid, SIGKILL);
                        }
                    }
                }
            }

            // -1 означает, что дочерних процессов уже нет.
            if ($pid === -1 && self::$masterStopping) {
                break;
            }

            self::pollQuicBrokers();
        }

        // Забираем возможные SIGKILL-exits, чтобы master не оставлял zombies.
        while (($pid = pcntl_wait($status, WNOHANG)) > 0) {
            self::handleChildExit($pid, $status, false);
        }

        self::closeShutdownChannel();

        foreach (self::$servers as $server) {
            $server->unlisten();
        }
        @unlink(self::$pidFile);
        self::cleanupStatusFiles();
        self::releaseStartupLock();
        if (self::$onMasterStop !== null) {
            try {
                (self::$onMasterStop)();
            } catch (Throwable $e) {
                self::log($e);
            }
        }
        self::emitLifecycleEvent('Server::Master::Stop');
    }

    protected static function handleChildExit(int $pid, int $status, bool $restart = true): void
    {
        $owner = null;
        foreach (self::$pidMap as $serverId => &$pids) {
            if (isset($pids[$pid])) {
                unset($pids[$pid]);
                $owner = self::$servers[$serverId] ?? null;
                break;
            }
        }
        unset($pids);

        if ($owner === null) {
            unset(self::$childIdMap[$pid], self::$childStartedAt[$pid]);
            return;
        }

        $owner->quicSlots?->retire(self::$childIdMap[$pid] ?? 0);
        $callback = self::$onServerExit;
        if ($callback !== null) {
            try {
                $callback($owner, $status, $pid);
            } catch (Throwable $e) {
                self::log($e);
            }
        }
        self::emitLifecycleEvent('Server::Exit', [
            'server' => $owner,
            'status' => $status,
            'pid' => $pid,
        ]);

        $logicalId = self::$childIdMap[$pid] ?? 0;
        $startedAt = self::$childStartedAt[$pid] ?? microtime(true);
        $runtime = max(0.0, microtime(true) - $startedAt);
        unset(self::$childIdMap[$pid], self::$childStartedAt[$pid]);
        self::removeWorkerStatusFile($pid);

        $wasReloadTarget = self::$reloadCurrent !== null && self::$reloadCurrent['pid'] === $pid;
        $cleanExit = function_exists('pcntl_wifexited')
            && pcntl_wifexited($status)
            && pcntl_wexitstatus($status) === 0;
        $crashed = !$wasReloadTarget && !$cleanExit;

        // Planned reload/recycle exits restart immediately. Только аварийные
        // non-zero/signal exits проходят через exponential backoff.
        if ($restart && !self::$masterStopping) {
            if ($crashed) {
                self::scheduleCrashRestart($owner, $logicalId, $runtime);
            } else {
                self::resetRestartStateIfStable($owner, $logicalId, $runtime);
                self::forkOne($owner, $logicalId);
            }
        }

        if ($wasReloadTarget) {
            self::$reloadCurrent = null;
            self::advanceRollingReload();
        } else {
            // Worker мог умереть сам ещё до своей очереди reload. Новый процесс уже
            // считается replacement, поэтому старый PID из очереди можно удалить.
            self::$reloadQueue = RollingReloadPolicy::removeExited(self::$reloadQueue, $pid);
        }

        self::writeMasterStatusSnapshot();
    }

    protected static function restartKey(self $server, int $logicalId): string
    {
        return $server->serverObjectId . ':' . $logicalId;
    }

    protected static function resetRestartStateIfStable(self $server, int $logicalId, float $runtime): void
    {
        if ($runtime >= self::$stableWorkerTime) {
            unset(self::$restartState[self::restartKey($server, $logicalId)]);
        }
    }

    protected static function scheduleCrashRestart(self $server, int $logicalId, float $runtime): void
    {
        $key = self::restartKey($server, $logicalId);

        $now = microtime(true);
        $plan = WorkerRestartPolicy::afterCrash(
            self::$restartState[$key] ?? null,
            $runtime,
            self::$stableWorkerTime,
            self::$restartDelay,
            self::$maxRestartDelay,
            $now,
        );
        $failures = $plan['failures'];
        $delay = $plan['delay'];

        if (self::$masterStopping) {
            return;
        }

        self::$restartState[$key] = [
            'failures' => $failures,
            'last_crash' => $plan['last_crash'],
        ];

        if ($delay <= 0) {
            self::$pendingRestarts = WorkerRestartPolicy::removeSlot(
                self::$pendingRestarts,
                $server->serverObjectId,
                $logicalId,
            );
            if (!self::$masterStopping) {
                self::forkOne($server, $logicalId);
            }
            return;
        }

        self::$pendingRestarts = WorkerRestartPolicy::enqueue(self::$pendingRestarts, [
            'server_id' => $server->serverObjectId,
            'logical_id' => $logicalId,
            'due_at' => $now + $delay,
            'delay' => $delay,
            'failures' => $failures,
        ]);

        if (self::$masterStopping) {
            self::$pendingRestarts = [];
            return;
        }

        self::log(sprintf(
            'Worker %s#%d crashed; restart in %.3fs (failure #%d).',
            $server->name,
            $logicalId,
            $delay,
            $failures
        ));
        self::writeMasterStatusSnapshot();
    }

    protected static function runDueRestarts(): void
    {
        if (self::$masterStopping || self::$pendingRestarts === []) {
            return;
        }

        $plan = WorkerRestartPolicy::partition(self::$pendingRestarts, microtime(true));
        if ($plan['due'] === []) {
            return;
        }

        // Извлекаем готовые задачи до fork. SIGTERM не должен восстановить
        // очередь, которую signalStop() уже очистил.
        self::$pendingRestarts = self::$masterStopping ? [] : $plan['remaining'];
        foreach ($plan['due'] as $restart) {
            if (self::$masterStopping) {
                self::$pendingRestarts = [];
                return;
            }

            $server = self::$servers[$restart['server_id']] ?? null;
            if ($server === null) {
                continue;
            }

            // Если logical slot уже занят (например, другим recovery path),
            // устаревший pending restart не должен создавать лишний worker.
            $occupied = false;
            foreach (self::$pidMap[$restart['server_id']] ?? [] as $pid) {
                if ((self::$childIdMap[$pid] ?? null) === $restart['logical_id']) {
                    $occupied = true;
                    break;
                }
            }

            if (!$occupied) {
                self::forkOne($server, $restart['logical_id']);
            }
        }

        self::writeMasterStatusSnapshot();
    }

    protected static function hasChildProcesses(): bool
    {
        foreach (self::$pidMap as $pids) {
            if ($pids !== []) {
                return true;
            }
        }
        return false;
    }

    protected static function installMasterSignals(): void
    {
        pcntl_async_signals(true);
        pcntl_signal(SIGINT, static fn () => self::signalStop(false));
        // SIGTERM is the normal stop signal from systemd/Docker/Kubernetes. Treat
        // it as graceful by default so orchestrator shutdown does not cut requests.
        pcntl_signal(SIGTERM, static fn () => self::signalStop(true));
        if (defined('SIGQUIT')) {
            pcntl_signal(SIGQUIT, static fn () => self::signalStop(true));
        }
        if (defined('SIGPIPE')) {
            pcntl_signal(SIGPIPE, SIG_IGN);
        }
        pcntl_signal(SIGUSR1, static fn () => self::signalReload(false));
        if (defined('SIGUSR2')) {
            pcntl_signal(SIGUSR2, static fn () => self::signalReload(true));
        }
        if (defined('SIGHUP')) {
            // Signal handler только выставляет флаг. fork/SCM_RIGHTS/exec выполняются
            // из обычного monitor loop, а не из асинхронного signal callback.
            pcntl_signal(SIGHUP, static fn () => self::$hotUpgradeRequested = true);
        }
    }

    protected static function installChildSignals(self $server): void
    {
        pcntl_async_signals(true);
        pcntl_signal(SIGINT, static fn () => self::stopAll());
        pcntl_signal(SIGTERM, static function (): void {
            self::$gracefulStop = true;
            self::stopAll();
        });
        if (defined('SIGQUIT')) {
            pcntl_signal(SIGQUIT, static function (): void {
                self::$gracefulStop = true;
                self::stopAll();
            });
        }
        if (defined('SIGPIPE')) {
            pcntl_signal(SIGPIPE, SIG_IGN);
        }
        pcntl_signal(SIGUSR1, static function () use ($server): void {
            self::reloadChild($server, false);
        });
        if (defined('SIGUSR2')) {
            pcntl_signal(SIGUSR2, static function () use ($server): void {
                self::reloadChild($server, true);
            });
        }
        if (defined('SIGWINCH')) {
            pcntl_signal(SIGWINCH, static fn () => self::writeWorkerStatusSnapshot($server, true));
        }
    }

    protected static function signalStop(bool $graceful): void
    {
        if (self::$masterStopping) {
            return;
        }
        self::$masterStopping = true;
        self::$masterStopStartedAt = microtime(true);
        self::$pendingRestarts = [];
        self::$gracefulStop = $graceful;
        self::$status = self::STATUS_SHUTDOWN;
        $signal = $graceful && defined('SIGQUIT') ? SIGQUIT : SIGINT;
        foreach (self::$servers as $server) {
            $server->quicSlots?->broker()->stopAdmissions();
        }
        foreach (self::$pidMap as $pids) {
            foreach ($pids as $pid) {
                @posix_kill($pid, $signal);
            }
        }
    }

    protected static function signalReload(bool $graceful = false): void
    {
        if (self::$masterStopping || self::$masterReloading) {
            return;
        }

        self::$masterReloading = true;
        self::$status = self::STATUS_RELOADING;
        if (self::$onMasterReload !== null) {
            try {
                (self::$onMasterReload)();
            } catch (Throwable $e) {
                self::log($e);
            }
        }
        self::emitLifecycleEvent('Server::Master::Reload', ['graceful' => $graceful]);

        // Пользовательский callback мог инициировать shutdown прямо во время reload.
        if (self::$masterStopping) {
            self::$reloadQueue = [];
            self::$masterReloading = false;
            return;
        }
        $reloadable = [];
        foreach (self::$servers as $serverId => $server) {
            $reloadable[$serverId] = $server->reloadable;
        }
        self::$reloadQueue = RollingReloadPolicy::plan(self::$pidMap, $reloadable, $graceful);

        self::writeMasterStatusSnapshot();
        self::advanceRollingReload();
    }

    /**
     * Заменяет workers строго по одному. Следующий worker получает reload signal
     * только после reap + fork replacement предыдущего.
     */
    protected static function advanceRollingReload(): void
    {
        if (self::$masterStopping) {
            self::$reloadQueue = [];
            self::$reloadCurrent = null;
            self::$masterReloading = false;
            return;
        }

        // Повторный вызов не должен начать второй шаг до reap текущего PID.
        if (self::$reloadCurrent !== null) {
            return;
        }

        $plan = RollingReloadPolicy::takeNext(self::$reloadQueue, self::$pidMap);
        self::$reloadQueue = $plan['remaining'];
        $next = $plan['next'];
        if (self::$masterStopping) {
            self::$reloadQueue = [];
            self::$masterReloading = false;
            return;
        }
        if ($next !== null) {
            self::$reloadCurrent = $next + ['started_at' => microtime(true)];
            // До сигнала прекращаем новые Initial для заменяемого слота.
            // Проверенные серверные CID продолжают идти прежнему владельцу.
            $owner = self::$servers[$next['server_id']] ?? null;
            $owner?->quicSlots?->broker()->drainWorker(self::$childIdMap[$next['pid']] ?? 0);
            $signal = $next['graceful'] && defined('SIGUSR2') ? SIGUSR2 : SIGUSR1;
            @posix_kill($next['pid'], $signal);
            self::writeMasterStatusSnapshot();
            return;
        }

        self::$reloadCurrent = null;
        self::$masterReloading = false;
        self::$status = self::STATUS_RUNNING;
        self::writeMasterStatusSnapshot();
    }

    /**
     * Завершает текущий worker после reload callback.
     *
     * Replacement создаётся master-процессом через fork(). Код, который worker
     * автозагрузит уже после fork, будет прочитан заново; определения, заранее
     * загруженные самим master, остаются его текущим process image. Для полного
     * перечитывания bootstrap-файлов используйте restart; zero-downtime re-exec
     * master является отдельным lifecycle-механизмом.
     */
    protected static function reloadChild(self $server, bool $graceful): void
    {
        if (!$server->reloadable || self::$status === self::STATUS_SHUTDOWN) {
            return;
        }

        self::$status = self::STATUS_RELOADING;
        if ($server->onServerReload !== null) {
            try {
                ($server->onServerReload)($server);
            } catch (Throwable $e) {
                self::log($e);
            }
        }
        self::emitLifecycleEvent('Server::Reload', $server);
        self::$gracefulStop = $graceful;
        self::$status = self::STATUS_RUNNING;
        self::stopAll();
    }

    /** Инициализирует worker-level limits, heartbeat и runtime telemetry. */
    protected static function setupWorkerRuntime(self $server): void
    {
        $server->workerStartedAt = microtime(true);
        $server->processedMessages = 0;
        $server->activeDispatches = [];
        $server->stopping = false;

        if ($server->maxLifetime > 0 || $server->maxMemory > 0) {
            $server->workerPolicyTimerId = Timer::repeat(1.0, static function () use ($server): void {
                if ($server->stopping) {
                    return;
                }
                if ($server->maxLifetime > 0 && $server->getWorkerUptime() >= $server->maxLifetime) {
                    $server->requestWorkerRecycle('max_lifetime');
                    return;
                }
                if ($server->maxMemory > 0 && memory_get_usage(true) >= $server->maxMemory) {
                    $server->requestWorkerRecycle('max_memory');
                }
            });
        }

        self::writeWorkerStatusSnapshot($server, false);
        if (self::$statusInterval > 0) {
            $server->statusTimerId = Timer::repeat(self::$statusInterval, static function () use ($server): void {
                self::writeWorkerStatusSnapshot($server, false);
            });
        }
    }

    /** Просит текущий worker завершиться после корректного drain соединений. */
    protected function requestWorkerRecycle(string $reason): void
    {
        if ($this->stopping || self::$status === self::STATUS_SHUTDOWN) {
            return;
        }
        $this->stopping = true;
        self::emitLifecycleEvent('Server::Recycle', [
            'server' => $this,
            'reason' => $reason,
            'processed_messages' => $this->processedMessages,
            'memory' => memory_get_usage(true),
            'uptime' => $this->getWorkerUptime(),
        ]);

        // Выходим из пользовательского callback прежде, чем менять process state.
        self::$globalEvent?->delay(0.0, static function (): void {
            self::$gracefulStop = true;
            self::stopAll();
        });
    }

    protected static function statusDirectory(): string
    {
        return self::$statusFile . '.d';
    }

    protected static function workerStatusFile(int $pid): string
    {
        return self::statusDirectory() . DIRECTORY_SEPARATOR . 'worker-' . $pid . '.json';
    }

    /** Atomic JSON writer: control process никогда не видит половину snapshot. */
    protected static function writeJsonAtomically(string $file, array $data): void
    {
        $directory = dirname($file);
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return;
        }
        self::writeFileAtomically($file, $json . "\n", 0600);
    }

    protected static function writeFileAtomically(string $file, string $contents, int $mode): void
    {
        RuntimeSnapshotStore::writeAtomically($file, $contents, $mode);
    }

    protected static function writeMasterStatusSnapshot(): void
    {
        if (self::$statusFile === '' || self::$masterPid <= 0 || getmypid() !== self::$masterPid) {
            return;
        }

        $servers = [];
        foreach (self::$servers as $serverId => $server) {
            $workers = [];
            foreach (self::$pidMap[$serverId] ?? [] as $pid) {
                $workers[] = [
                    'pid' => $pid,
                    'logical_id' => self::$childIdMap[$pid] ?? null,
                ];
            }
            $servers[] = [
                'id' => $serverId,
                'name' => $server->name,
                'listen' => $server->socketName,
                'transport' => $server->transport,
                'protocol' => $server->protocol,
                'configured_workers' => max(1, $server->count),
                'quic_broker' => $server->getQuicBrokerStats(),
                'limits' => [
                    'max_connections' => $server->maxConnections,
                    'max_requests' => $server->maxRequests,
                    'max_memory' => $server->maxMemory,
                    'max_lifetime' => $server->maxLifetime,
                    'idle_timeout' => $server->idleTimeout,
                    'frame_timeout' => $server->frameTimeout,
                    'tls_handshake_timeout' => $server->tlsHandshakeTimeout,
                ],
                'workers' => $workers,
            ];
        }

        self::writeJsonAtomically(self::$statusFile, [
            'running' => !self::$masterStopping,
            'version' => self::VERSION,
            'generation' => self::$generation,
            'master_pid' => self::$masterPid,
            'capabilities' => self::runtimeCapabilities(),
            'state' => self::statusName(self::$status),
            'started_at' => self::$masterStartedAt,
            'uptime' => self::$masterStartedAt > 0 ? microtime(true) - self::$masterStartedAt : 0,
            'reload' => [
                'active' => self::$masterReloading,
                'current' => self::$reloadCurrent,
                'remaining' => count(self::$reloadQueue),
            ],
            'pending_restarts' => self::$pendingRestarts,
            'servers' => $servers,
            'updated_at' => microtime(true),
        ]);
    }

    protected static function writeWorkerStatusSnapshot(self $server, bool $includeConnections): void
    {
        $pid = getmypid() ?: 0;
        if ($pid <= 0 || $pid === self::$masterPid || self::$statusFile === '') {
            return;
        }

        $connections = [];
        if ($includeConnections) {
            foreach ($server->connections as $connection) {
                $connections[] = $connection->jsonSerialize();
            }
            foreach ($server->getQuicConnections() as $connection) {
                $connections[] = [
                    'id' => $connection->getId(),
                    'transport' => 'quic',
                    'remoteAddress' => $connection->getRemoteAddress(),
                    'localAddress' => $connection->getLocalAddress(),
                    'status' => $connection->isClosed() ? 'closed' : 'established',
                ];
            }
        }
        $statistics = ConnectionInterface::$statistics;

        self::writeJsonAtomically(self::workerStatusFile($pid), [
            'pid' => $pid,
            'master_pid' => self::$masterPid,
            'server_id' => $server->serverObjectId,
            'server_name' => $server->name,
            'logical_id' => $server->id,
            'state' => self::statusName(self::$status),
            'started_at' => $server->workerStartedAt,
            'uptime' => $server->getWorkerUptime(),
            'memory' => memory_get_usage(true),
            'memory_peak' => memory_get_peak_usage(true),
            'processed_messages' => $server->processedMessages,
            'connections' => count($server->connections) + count($server->getQuicConnections()),
            'bytes_read' => (int)($statistics['bytes_read'] ?? 0),
            'bytes_written' => (int)($statistics['bytes_written'] ?? 0),
            'statistics' => $statistics,
            'event_loop' => self::$globalEvent !== null ? self::$globalEvent::class : null,
            'connection_details' => $includeConnections ? $connections : null,
            'updated_at' => microtime(true),
        ]);
    }

    protected static function removeWorkerStatusFile(int $pid): void
    {
        if (self::$statusFile !== '') {
            @unlink(self::workerStatusFile($pid));
        }
    }

    protected static function cleanupStatusFiles(): void
    {
        @unlink(self::$statusFile);
        $directory = self::statusDirectory();
        foreach (glob($directory . DIRECTORY_SEPARATOR . 'worker-*.json') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($directory);
    }

    protected static function statusName(int $status): string
    {
        return match ($status) {
            self::STATUS_INITIAL => 'initial',
            self::STATUS_STARTING => 'starting',
            self::STATUS_RUNNING => 'running',
            self::STATUS_SHUTDOWN => 'shutdown',
            self::STATUS_RELOADING => 'reloading',
            default => 'unknown',
        };
    }

    /** CLI status/connections: обновляет workers через SIGWINCH и собирает snapshots. */
    protected static function displayRuntimeStatus(bool $includeConnections): void
    {
        $masterPid = self::readPidFile(self::$pidFile);
        $master = self::readJsonFile(self::$statusFile);
        if (!RuntimeSnapshotStore::matchesMaster($master, $masterPid)) {
            $master = [
                'running' => true,
                'master_pid' => $masterPid,
                'servers' => [],
            ];
        }

        $pids = [];
        foreach ($master['servers'] ?? [] as $server) {
            foreach ($server['workers'] ?? [] as $worker) {
                if (($worker['pid'] ?? 0) > 0) {
                    $pids[] = (int)$worker['pid'];
                }
            }
        }

        $requestedAt = null;
        $freshSnapshots = [];
        if (defined('SIGWINCH') && function_exists('posix_kill') && $pids !== []) {
            $requestedAt = microtime(true);
            foreach ($pids as $pid) {
                @posix_kill($pid, SIGWINCH);
            }
            $deadline = $requestedAt + max(0.05, self::$statusRefreshTimeout);
            do {
                foreach ($pids as $pid) {
                    if (isset($freshSnapshots[$pid])) {
                        continue;
                    }
                    $snapshot = self::readJsonFile(self::workerStatusFile($pid));
                    if (RuntimeSnapshotStore::matchesWorker($snapshot, $masterPid, $pid, $includeConnections, $requestedAt)) {
                        $freshSnapshots[$pid] = $snapshot;
                    }
                }
                if (count($freshSnapshots) >= count($pids)) {
                    break;
                }
                usleep(20_000);
            } while (microtime(true) < $deadline);
        }

        $workers = [];
        foreach ($pids as $pid) {
            // Сохраняем свежий ответ: следующий heartbeat мог уже заменить
            // снимок без connection_details. Для status допустим последний
            // известный heartbeat того же воркера; connections требует детали.
            $snapshot = $freshSnapshots[$pid] ?? self::readJsonFile(self::workerStatusFile($pid));
            if (RuntimeSnapshotStore::matchesWorker($snapshot, $masterPid, $pid, $includeConnections, $includeConnections ? $requestedAt : null)) {
                if (!$includeConnections) {
                    unset($snapshot['connection_details']);
                }
                $workers[] = $snapshot;
            }
        }

        $payload = ['master' => $master, 'workers' => $workers];
        if (self::$controlJson) {
            echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
            return;
        }

        if (!$includeConnections) {
            printf(
                "Localzet Server %s | master=%d | state=%s | uptime=%s | workers=%d\n",
                $master['version'] ?? self::VERSION,
                $master['master_pid'] ?? 0,
                $master['state'] ?? 'unknown',
                self::formatDuration((float)($master['uptime'] ?? 0)),
                count($workers)
            );
            printf("%-6s %-4s %-20s %-10s %-8s %-10s %-12s %-12s\n", 'PID', 'ID', 'SERVER', 'MEM', 'CONNS', 'MESSAGES', 'READ', 'WRITTEN');
            foreach ($workers as $worker) {
                printf(
                    "%-6d %-4d %-20s %-10s %-8d %-10d %-12s %-12s\n",
                    $worker['pid'] ?? 0,
                    $worker['logical_id'] ?? 0,
                    substr((string)($worker['server_name'] ?? '-'), 0, 20),
                    self::formatBytes((int)($worker['memory'] ?? 0)),
                    $worker['connections'] ?? 0,
                    $worker['processed_messages'] ?? 0,
                    self::formatBytes((int)($worker['bytes_read'] ?? 0)),
                    self::formatBytes((int)($worker['bytes_written'] ?? 0)),
                );
            }
            return;
        }

        printf("%-6s %-5s %-22s %-22s %-12s %-10s %-10s\n", 'PID', 'CID', 'REMOTE', 'LOCAL', 'STATUS', 'READ', 'WRITTEN');
        foreach ($workers as $worker) {
            foreach ($worker['connection_details'] ?? [] as $connection) {
                printf(
                    "%-6d %-5d %-22s %-22s %-12s %-10s %-10s\n",
                    $worker['pid'] ?? 0,
                    $connection['id'] ?? 0,
                    substr((string)($connection['remoteAddress'] ?? '-'), 0, 22),
                    substr((string)($connection['localAddress'] ?? '-'), 0, 22),
                    substr((string)($connection['status'] ?? '-'), 0, 12),
                    self::formatBytes((int)($connection['bytesRead'] ?? 0)),
                    self::formatBytes((int)($connection['bytesWritten'] ?? 0)),
                );
            }
        }
    }

    protected static function readJsonFile(string $file): ?array
    {
        return RuntimeSnapshotStore::readJson($file);
    }

    protected static function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . 'B';
        }
        if ($bytes < 1024 ** 2) {
            return number_format($bytes / 1024, 1) . 'K';
        }
        if ($bytes < 1024 ** 3) {
            return number_format($bytes / 1024 ** 2, 1) . 'M';
        }
        return number_format($bytes / 1024 ** 3, 1) . 'G';
    }

    protected static function formatDuration(float $seconds): string
    {
        $seconds = max(0, (int)$seconds);
        if ($seconds < 60) {
            return $seconds . 's';
        }
        if ($seconds < 3600) {
            return intdiv($seconds, 60) . 'm' . ($seconds % 60) . 's';
        }
        return intdiv($seconds, 3600) . 'h' . intdiv($seconds % 3600, 60) . 'm';
    }

    /**
     * Создаёт event loop через единую фабрику backend'ов.
     *
     * @param string|null $preferred Alias/FQCN конкретного worker или null для auto.
     */
    protected static function createEventLoop(?string $preferred = null): EventInterface
    {
        return EventLoopFactory::create($preferred ?: self::$eventLoopClass);
    }

    protected static function daemonizeProcess(): void
    {
        $pid = pcntl_fork();
        if ($pid < 0) {
            throw new RuntimeException('Unable to fork for daemon mode.');
        }
        if ($pid > 0) {
            exit(0);
        }
        if (posix_setsid() < 0) {
            throw new RuntimeException('Unable to create daemon session.');
        }
        $pid = pcntl_fork();
        if ($pid < 0) {
            throw new RuntimeException('Unable to fork daemon child.');
        }
        if ($pid > 0) {
            exit(0);
        }
        chdir('/');
        umask(0);
    }

    protected static function dropPrivileges(self $server): void
    {
        if (DIRECTORY_SEPARATOR !== '/' || !function_exists('posix_getuid') || posix_getuid() !== 0) {
            return;
        }
        if ($server->user === '' && $server->group === '') {
            return;
        }

        $user = null;
        if ($server->user !== '') {
            $resolvedUser = posix_getpwnam($server->user);
            if ($resolvedUser === false) {
                throw new RuntimeException("Unable to resolve configured user '{$server->user}'.");
            }
            $user = $resolvedUser;
        }

        if ($server->group !== '') {
            $group = posix_getgrnam($server->group);
            if ($group === false) {
                throw new RuntimeException("Unable to resolve configured group '{$server->group}'.");
            }
            $targetGid = (int)$group['gid'];
        } elseif ($user !== null) {
            // Если указан только user, dropping UID без primary GID оставляет
            // процесс в группе root. Для server process это неожиданно и небезопасно.
            $targetGid = (int)$user['gid'];
        } else {
            $targetGid = null;
        }

        if ($targetGid !== null && !@posix_setgid($targetGid)) {
            throw new RuntimeException("Unable to switch worker group to GID {$targetGid}.");
        }

        if ($user !== null) {
            if (function_exists('posix_initgroups')
                && !@posix_initgroups((string)$user['name'], (int)$user['gid'])) {
                throw new RuntimeException("Unable to initialize supplementary groups for '{$server->user}'.");
            }
            if (!@posix_setuid((int)$user['uid'])) {
                throw new RuntimeException("Unable to switch worker user to '{$server->user}'.");
            }
        }
    }

    protected static function displayStartInfo(): void
    {
        if (self::$daemonize) {
            return;
        }

        self::safeEcho(self::formatStartInfo(self::$servers));
    }

    /** @param list<self> $servers */
    protected static function formatStartInfo(array $servers): string
    {
        $columns = [
            'PROTO' => static fn (self $server): string => strtoupper($server->transport),
            'USER' => static fn (self $server): string => $server->user !== '' ? $server->user : '-',
            'SERVER' => static fn (self $server): string => $server->name,
            'LISTEN' => static fn (self $server): string => $server->socketName !== '' ? $server->socketName : '-',
            'PROCESSES' => static fn (self $server): string => (string)max(1, $server->count),
            'STATE' => static fn (self $server): string => '<green>[OK]</green>',
        ];
        $rows = [];
        foreach ($servers as $server) {
            $rows[] = array_map(static fn (callable $value): string => $value($server), array_values($columns));
        }

        $widths = [];
        foreach (array_keys($columns) as $index => $header) {
            $widths[$index] = self::terminalWidth($header);
            foreach ($rows as $row) {
                $widths[$index] = max($widths[$index], self::terminalWidth($row[$index]));
            }
        }

        $versionLine = sprintf(
            "Server version: <cyan>%s</cyan>          PHP version: <cyan>%s</cyan>          Event-loop: <cyan>%s</cyan>\n",
            self::VERSION,
            PHP_VERSION,
            get_event_loop_name(),
        );
        $totalWidth = max(self::terminalWidth($versionLine) - 1, array_sum($widths) + self::UI_SAFE_LENGTH * count($widths));
        $rule = static fn (string $label): string => str_pad(
            '<magenta> ' . $label . ' </magenta>',
            $totalWidth + strlen('<magenta></magenta>'),
            '-',
            STR_PAD_BOTH,
        ) . "\n";
        $output = $rule('Localzet Server') . $versionLine . $rule('SERVERS');

        foreach (array_keys($columns) as $index => $header) {
            $output .= '<blue>' . $header . '</blue>'
                . str_repeat(' ', $widths[$index] + self::UI_SAFE_LENGTH - self::terminalWidth($header));
        }
        $output .= "\n";

        foreach ($rows as $row) {
            foreach ($row as $index => $value) {
                $output .= $value . str_repeat(' ', $widths[$index] + self::UI_SAFE_LENGTH - self::terminalWidth($value));
            }
            $output .= "\n";
        }

        if ($rows !== []) {
            $output .= str_repeat('-', max(self::terminalWidth($versionLine) - 1, array_sum($widths) + self::UI_SAFE_LENGTH * count($widths))) . "\n";
        }

        return $output . (self::$daemonize
            ? 'Run "php ' . basename(self::$startFile) . ' stop" to stop the server. Server started.' . "\n\n"
            : "Press Ctrl+C to stop. Localzet Server started.\n");
    }

    private static function terminalWidth(string $value): int
    {
        $value = preg_replace('/<\/?(?:red|green|yellow|blue|magenta|cyan|white|bold)>/', '', $value) ?? $value;
        $value = rtrim($value, "\r\n");
        if (function_exists('mb_strwidth')) {
            return mb_strwidth($value, 'UTF-8');
        }

        $characters = preg_match_all('/./us', $value);
        return $characters === false ? strlen($value) : $characters;
    }

    /**
     * Serializes rotation + append across workers. FILE_APPEND|LOCK_EX alone
     * protects only one write and cannot make a preceding size-check/rename atomic.
     */
    protected static function appendLogLine(string $line): void
    {
        $lock = @fopen(self::$logFile . '.lock', 'c');
        if (!is_resource($lock)) {
            @file_put_contents(self::$logFile, $line, FILE_APPEND | LOCK_EX);
            return;
        }

        try {
            if (!@flock($lock, LOCK_EX)) {
                @file_put_contents(self::$logFile, $line, FILE_APPEND | LOCK_EX);
                return;
            }
            self::rotateLogIfNeeded();
            @file_put_contents(self::$logFile, $line, FILE_APPEND);
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    /** Must be called while the log rotation lock is held. */
    protected static function rotateLogIfNeeded(): void
    {
        if (self::$logFile === '' || !is_file(self::$logFile) || self::$logFileMaxSize <= 0) {
            return;
        }
        clearstatcache(true, self::$logFile);
        $size = @filesize(self::$logFile);
        if ($size === false || $size < self::$logFileMaxSize) {
            return;
        }

        $archive = sprintf('%s.%s.%d', self::$logFile, date('Ymd-His'), getmypid() ?: 0);
        @rename(self::$logFile, $archive);
    }

    public function __destruct()
    {
        unset(self::$servers[$this->serverObjectId], self::$pidMap[$this->serverObjectId]);
        $this->unlisten();
    }
}
