# type-core

当前 `main` 新增的业务事件通过 `BusinessEvents` 在当前 `ExecutionScope` 内同步派发，尚未包含 RC14。应用在 `application.events` 明确声明事件类及有序监听关系，构建器沿统一服务图生成直接调用；构造器可注入 `BusinessEvents`，无需运行时注册。`EventDispatcher` 是业务事件的显式分发契约，`LifecycleEvent` 固定命令生命周期的 `READY/COMPLETED` 名称；不允许运行时扫描或自由字符串扩展。无监听的已声明事件无操作，监听异常中止后续执行并直接传播；它与命令生命周期 `Events/Listener` 分开。提交后语义由调用方显式登记 `Db::afterCommit()`，需要持久投递时使用 Outbox/Queue。声明及边界见[共同装配说明](https://github.com/zoujingli/typeapp/blob/main/docs/development/command-assembly.md#同步业务事件)。

## 阅读与操作路径

当前开发版提供 `Type\Core\Http\ReadOnlyPolicy`，通过 `Router::middleware()` 接入已匹配路由后的只读边界。默认只允许 GET、HEAD 和 OPTIONS；传入准确认证路由名时，仅额外允许这些路由的 POST，其他写请求返回 `403 demo_readonly`。应用须核查读取接口没有业务写副作用；该中间件不替代认证、租户授权或后台任务限制。物联中心和模板在 `APP_ENV=demo` 时接入，环境规则见[运行环境](https://iots.top/#/guide/environment?id=运行环境)。

本组件负责应用配置、命令生命周期与基础通信。入门按[核心教程](https://iots.top/#/guide/plugins/type-core)先读取配置，再创建并直接调用 `/status` 路由，最后监听真实 HTTP；每一步都有预期响应和清理方式。需要数据库、校验或缓存时按业务职责安装相应组件。

```mermaid
flowchart LR
    Config[启动配置] --> App[应用装配]
    Route[已生成路由] --> App
    App --> Core[命令与协议入口]
    Core --> Business[控制器与业务服务]
    Core --> Scope[作用域与资源收尾]
    Core -.通信与协程.-> Native[内置 Swoole 运行库]
```

TypePHP 将以上生产实现整体编译；非系统原生运行库由构建校验并静态链接进程序。部署方式与实际验收范围见[构建与部署](https://iots.top/#/guide/deployment)，安装组件不自动替业务建立认证或公开接口。

本组件在 macOS ARM64 已有应用身份 HTTP、TCP/UDP 双线程与协程、WS/WSS 的原生运行结果。HTTP `serve()` 已分别接入 Unix worker 和 Windows 协程宿主；实现分支、其他平台的命令或 ORM 结果均不代替核心通信验收，各协议与完整应用限制见[平台与验收](https://iots.top/#/guide/platforms)。

提供字符串与嵌套配置快照、命令执行、同步事件，以及 HTTP、WebSocket、TCP、UDP 四项基础通信。各协议保持自己的公开入口与数据语义，通过 type-runtime 的执行作用域和资源预算管理生命周期。

| 能力 | 服务端 | 客户端 | 数据语义 |
| --- | --- | --- | --- |
| [HTTP](#http) | `Http\SwooleServer`；共用服务时为 `WebSocket\Server::onRequest()` | 开发源码提供受管 `Http\Client` | 请求、响应；PSR 处理链按入口装配 |
| [WebSocket](#websocket) | `WebSocket\Server` | `WebSocket\Client` | 持续双向消息 |
| [TCP](#tcp) | `TcpSocket::listener()` | `TcpSocket::client()` | 有序字节流，由业务定义消息边界 |
| [UDP](#udp) | `UdpSocket` 绑定本地端点 | 同一 `UdpSocket` 接口 | 独立数据报及来源地址 |

使用选择、共用监听、作用域和平台边界集中见[基础通信指南](https://github.com/zoujingli/typeapp/blob/main/docs/guide/communications.md)。

## 安装与版本

源码在 [TypeApp 主仓](https://github.com/zoujingli/typeapp/tree/main/plugin/type-core)维护，经分发子仓进入 Packagist。以下命令对应 RC20 批次，公开状态以[版本说明](https://iots.top/#/guide/releases)为准；Composer 自动解析传递依赖。

```sh
composer config minimum-stability RC
composer config prefer-stable true
composer require zoujingli/type-core:1.0.0-rc.21
```

本页接口对应 RC20，使用同批组件并提交 `composer.lock` 固定实际版本及来源；构建、测试工具放在 `require-dev`。RC 仍为预发布版，验收范围见[版本说明](https://iots.top/#/guide/releases)。RC14 应用继续使用 [RC14 包文档](https://github.com/zoujingli/type-core/blob/v1.0.0-rc.14/README.md)，不要混用新版接口。安装和升级核对统一见[版本与接口依据](https://iots.top/#/guide/components?id=版本与接口依据)。

- `Configuration` 保存不可变的字符串快照，环境变量在应用启动时读取，合法空字符串和 `0` 不被默认值覆盖。
- `Command::run` 接收配置快照与命令参数，返回进程退出码；业务失败可抛异常。
- `Events` 按注册顺序同步通知 `Listener`；异常中止当前通知并向调用者传播。
- `Application` 按声明顺序启动 `ManagedResource`，执行命令后逆序停止；启动、命令或监听器失败同样清理。

资源构造函数只接收依赖、准备状态，实际外部资源在 `start` 中打开。`stop` 必须允许 `start` 部分失败后的收尾；一个 `stop` 失败不会阻止其余资源关闭。只有一个失败时保留原异常，业务与清理同时失败时合并说明并保留原业务异常作为原因。

命令装配由 type-build 生成直接构造调用。`help`、`check` 不构造业务服务，也不连接外部资源；安装库本身不会启动模块钩子。

## HTTP

开发源码的 `Http\Client::request()` 返回完整 PSR 响应，自动登记当前 `ExecutionScope`，统一 TLS 验证、总截止、正文预算和取消收尾。构造不连接，不跟随跳转或自动重试；同一实例只在所属作用域顺序使用。此新增接口不属于已发布 `1.0.0-rc.14`，公开示例与失败语义见[HTTP 客户端教程](https://iots.top/next/#/guide/communications/http)。

HTTP 使用 PSR-7/15/17 接口。`Http\Message\Factory` 创建消息和流，`Http\Router` 接收静态路由或生成路由，以及每次执行的处理器与中间件工厂。HTTP 传输固定复用 `Http\SwooleServer`，网络与基础并发必须使用 Swoole 原生 Server、协程和 hook。进程不可用时按目标构建能力使用官方线程或协程，并分别记录原生验收结果。

`SwooleServer::handleNative(Request, Response)` 是内部协作入口，让当前线程的原生 HTTP 回调复用上述 PSR 转换、错误映射、响应发送及逐请求清理；经典 `serve()` 同样调用它。监听方仍负责连接额度、就绪、排空和线程监督，不能只注册这个回调就视为完整线程服务。显式候选及实际验收见[HTTP 线程接入](https://github.com/zoujingli/typeapp/blob/main/docs/development/http-native-threads.md)。

显式 `SwooleServer::serveThread($listener, $state)` 在编译业务线程中复用原生协程 HTTP 的配置、监听、停止及连接回收，沿用同一 PSR 链。监听副本与事件循环由该入口拥有；`HttpControl` 接收部署入口已分配的请求/连接份额，满额连接不占用受管子任务的预留。`$state` 是 `ThreadSupervisor` 提供的原生控制 Map，主控独立负责停止期限及最终 join。正常排空后执行已有 `onWorkerStop` 同步回调；无法完整收尾则报告失败，不能提前复用资源。主仓物联中心的生产 HTTP 已使用该入口，开发 HTTP、Broker 管理 HTTP 和通用模板 HTTP 使用经典 `serve()`；各平台与输入/流边界分别验收。

处理器、中间件和生成路由的控制器工厂均为零参数闭包；通用 `ActionHandler` 仍接收一个 `ServerRequestInterface` 并返回 `ResponseInterface`。由 `type-build` 生成的控制器动作可以接收同名 `int`/`string` 路径参数、至多一个可选 PSR 请求，并返回 `array`、`void` 或 `ResponseInterface`；生成适配负责 JSON/204 转换。`Authentication` 的认证器签名为 `(string $token): ?Identity`，授权器为 `(Identity $identity, CanonicalRequest $request, string $method): bool`；`TenantResolver` 的授权器为 `(Identity $identity, Tenant $tenant): bool`。未使用的上下文参数仍按公开回调合同显式声明。

认证器可用 `new Identity($subject, $roles, $attributes)` 传递已验证的身份元数据，`attributes(): array` 返回值副本，供应用记录会话来源和审计。组件不解释业务字段，不从客户端自报数据构造可信来源；元数据不代替每次请求的当前授权检查，禁止存放口令和可认证令牌。

控制器注解与 `config/route.php` 支持参数约束、嵌套分组、资源、命名路由和反向 URL，统一生成 `Http\RouteDefinition`。构建阶段检查名称与参数歧义，生产请求没有 Attribute 扫描；公开行为、真实 PHP HTTP 与原生验收的当前边界见[统一路由说明](https://github.com/zoujingli/typeapp/blob/main/docs/development/routing.md)。

独立安装会同时获得 PSR 接口和准确版本的编译适配；全量编译仍审计每个生产包，不能通过遗漏自动加载源码完成构建。

本包第一方源码按 Apache-2.0 提供；仓库可见性、分发批次和稳定版本仍由维护者按发布门槛管理。第三方 PSR 接口和 Swoole 依赖保留各自许可证。

## 声明式使用示例

以下代码可保存为应用的声明式入口；不在全局加载业务文件或自动启动服务，编译时与生产依赖一起纳入 AOT。

```php
<?php

declare(strict_types=1);

use Type\Core\Config\Environment;
use Type\Core\Config\Repository;

/**
 * 只读取启动配置，示例不会连接外部服务或加载配置 PHP。
 */
function main(): void
{
    $environment = Environment::load(null);
    $configuration = new Repository([
        'app' => [
            'name' => $environment->get('APP_NAME', 'type-example'),
            'port' => $environment->get('APP_PORT', 9501),
        ],
    ]);
    echo $configuration->text('app.name') . ':' . $configuration->integer('app.port') . "\n";
}
```

## 接口与源码组织

`src/` 根是既有 `Application/Command/Configuration/Events/Listener` 公共入口及原生 `TcpSocket/UdpSocket`；`Config/` 承担嵌套配置与环境数据；`Http/` 负责路由、接入安全、上传、背压和 HTTP 生命周期；`Http/Message/` 是 PSR-7/17 消息与流；`Http/Attribute/` 是构建期路由声明；`WebSocket/` 提供消息与连接会话双端。旧 `Type\Core\Configuration` 不改名，新的配置接口不偷换其字符串快照语义。

`Config\Environment::load(?string $file)` 明确选择外部 dotenv 文件，`null` 不自动搜索。`get()` 的进程环境优先于文件，按标量默认值执行受限类型转换，不 `putenv()`。`Config\Repository` 以点路径读取不可变快照，`has()` 区分不存在与已声明 null，`text/integer/boolean/array` 严格检查类型；范围约束仍由应用决定。配置文件编译和秘密不进入产物的约束见下方配置说明。`HttpControl` 的就绪/排空不是业务数据库结构已迁移的证明。

文件所有者已取得一致快照时可用 `Environment::parse($contents)` 复用同一有界dotenv解析；第二参数false仅检查文件自身，不更改全局环境。调用编译配置的 `get()` 后，`describe()` 返回所消费声明的类型、来源、文件是否声明、进程覆盖只读原因及未声明键，不返回值或默认值。文件路径、私有副本、并发锁、原子保存及实际依赖验证由应用配置所有者承担，组件不引入进程管理或业务配置仓库。

当前 `main` 的 `HttpControl(..., probes: true, readiness: $check)` 可接收零参数布尔回调，将应用的有界依赖状态合并到 `/readyz`，异常按未就绪处理。`/livez` 不调用该回调；停止接单或额度耗尽时也不额外探测依赖。`SwooleServer(..., probePolicy: $policy)` 将同一 `RequestPolicy` 用于探针的 Host/代理和路径校验，探针响应禁止缓存。组件不自动选择业务依赖或探测频率，应用应避免每次探针无限排队或连接服务。这两个新增参数尚未包含 RC14。

## AOT 与运行要求

源码开发必须满足 `ext-swoole >=6.3.1 <7`。HTTP、WebSocket、TCP、UDP 复用 Swoole 原生能力，各协议按目标平台选择并验收适用的 Server、协程 Server 或 Socket。TypePHP 编译核心与 PSR 生产源码；单程序构建从匹配 SDK 静态链接 PHPX、libphp、Swoole 及实际扩展，部署端无需安装这些扩展。

当前 `HttpServerInterface` 只管理 HTTP 请求与响应。`SwooleServer` 对带 `Upgrade` 的请求返回 `501 / upgrade_not_supported` 并关闭连接。需要 HTTP 与 WebSocket 共用服务和端口时，由一个 `WebSocket\Server` 实例持有监听，通过 `onRequest()` 显式处理普通 HTTP 请求。

`SwooleServer::serve()` 在 Unix 使用经典单 worker，在 Windows 使用协程 HTTP。Windows 由 `ProcessSignals` 接入 CTRL_C/CTRL_BREAK：CLI 使用控制台处理器，embed 使用编译的控制事件桥并要求可用控制台。编译业务线程由独立主控装配：`serveThread()` 接收共享监听副本，`serveThreadOwned()` 在线程内创建监听。各路径共用 PSR 处理链；已有实现与实际平台验收分别判断，见[平台与验收](https://iots.top/#/guide/platforms)。

连接池和日志可通过 `SwooleServer(..., onWorkerStop: $cleanup)` 注册零参数关闭回调。Unix `serve()` 在实际 worker 的同步停止阶段调用；Windows `serve()` 在协程 HTTP 事件循环退出后调用，没有独立 worker 进程。回调关闭当前宿主持有的长期资源，不再启动异步工作；调用者自己的资源仍在 `finally` 关闭。强制终止或关闭控制台窗口不能保证执行清理。

语言与整体编译约定见[TypePHP 0.10.1 基线](https://github.com/zoujingli/typeapp/blob/main/docs/standards/typephp.md)。文中的声明式示例不使用省略实参的回调兼容层；带上下文的闭包必须完整声明参数。

## WebSocket

`WebSocket\Server::create($budget, $ip, $port, $options)` 创建监听，`WebSocket\Client::create($budget, $host, $port, $path, $tls, $headers, $maxMessageBytes, $connectTimeout, $tlsOptions)` 创建客户端。握手、掩码、分帧重组、控制帧、关闭握手与 TLS **全部由 Swoole 原生持有**，本组件只负责升级授权、连接会话、每条消息的 `ExecutionScope`、发送排队上限和关闭结算，不实现 RFC 6455 的帧解析或状态机。

客户端仅在原生 `upgrade()` 成功、HTTP 状态为 101 且 `Upgrade` 包含 `websocket` 标记后进入活动状态；普通 HTTP 响应不能当作升级成功，Connection 和 Sec-WebSocket-Accept 校验继续由 Swoole 执行。握手失败自动关闭并归还本实例额度，同线程 `stop()` 可中断握手，等待中的实例不允许再次 `start()`，也不会在停止后重新激活。

同一服务实例用 `onRequest()` 处理普通 HTTP 请求，用 `onOpen()`、`onMessage()`、`onClose()` 处理 WebSocket 连接与消息，共用监听地址、端口、原生连接上限和生命周期。登记回调后调用一次 `start()`；`stop()` 停止整个共用服务，`disconnect()` 仅关闭指定 WebSocket 连接。明文监听提供 HTTP/WS，启用 TLS 后同一监听提供 HTTPS/WSS。

需要统计提交结果时使用 `tryDisconnect($fd, $code = 1000, $reason = ''): bool`：只对本实例已接受的连接返回原生 `disconnect` 或回退 `close` 的成功结果，未知、重复、已关闭和提交失败均为 `false`。成功表示提交，不代表对端确认或关闭结算完成；最终以 `onClose` 为准。仍须由服务所属进程/线程请求调用，失败后不重新开放业务投递或重复提交。原 `disconnect(): void` 保持兼容；新接口不属于原始 RC14，需安装包含修复的固定候选后重新 AOT。

`onRequest()` 接收 Swoole 原生请求和响应，未登记时普通请求返回 `404 / not_found`。PSR 消息转换、路由、HTTP 策略与请求资源清理需要应用显式装配；Upgrade 由 Swoole 握手入口处理，不自动经过普通 HTTP 回调和中间件。`onOpen()` 保留连接标识、请求头与 Origin 核对结果三个参数；在其中调用 `handshake($fd)` 读取 `path/query/remote_addr` 快照，业务自行解析原始查询和鉴权。组件不提供声明式 WebSocket 路由，也不自动获得 HTTP 业务线程模型，见[共用服务指南](https://github.com/zoujingli/typeapp/blob/main/docs/guide/communications/websocket.md#http-与-websocket-共用服务)。

`handshake()`、`onControl()`、`ping()`、`pong()` 与下面的容量扩展属于 RC14 之后的源码变更，官方 RC14 原版不包含。使用补丁包时固定其来源和内容摘要；RC14 兼容别名不代表已经发布了同名官方修复版。

`onMessage` 登记的回调以第四个参数接收本条消息的作用域：数据库连接必须挂在其上，回调返回后立即关闭，即使对端仍连接或尚未读取回显，事务也不会继续占用。当前服务端使用单 worker 并启用 Swoole 回调协程，同一连接经 Channel 顺序进入业务回调；可让出的 I/O 等待不阻塞其他连接，CPU 密集或不可让出的调用仍会占用当前线程。客户端的业务处理作用域由调用方管理。每条连接同一时刻只有一个消息所有者；`send($fd, $data, $binary, $seconds)` 对单条消息与排队字节双重设限，超限即关闭该连接而不静默丢弃。控制帧（PING/PONG/CLOSE）由原生处理，不进入业务消息路径。

客户端 `send($data, $binary, $seconds)` 使用 Swoole `write_timeout`，`receive($seconds)` 直接复用原生 `recv()` 的消息重组和控制帧处理；调用方在 `finally` 中 `stop()` 归还额度。发送失败、空消息、接收超时及持续控制帧/分片下的读取期限边界见[客户端生命周期](https://github.com/zoujingli/typeapp/blob/main/docs/guide/communications/websocket.md#应用设计与资源生命周期)。

WSS 通过 `open_ssl=true` 以及成对的 `ssl_cert_file`/`ssl_key_file` 启用，仅允许 TLS 1.2/1.3，不启用压缩或 0-RTT；本进程终止 TLS，四层透传同样走这一套证书，七层反代终止 TLS 后转到本进程时保持 `open_ssl=false`。客户端 `tls=true` 时强制校验证书链和主机名，可用 `ssl_cafile`/`ssl_host_name`。当前服务端固定使用经典 Swoole WebSocket Server，Windows `start()` 明确抛出 `websocket_unsupported_platform`；协程升级尚未接入本组件，普通 HTTP 的 Windows 路径不能代替 WS/WSS 验收。

TLS 配置直接沿用原生选项；当前经典 Server 的加密私钥限制及双端配置见[HTTPS 与 WSS 共用 TLS](https://github.com/zoujingli/typeapp/blob/main/docs/guide/communications/websocket.md#https-与-wss-共用-tls)。普通私钥的 TLS 1.2/1.3 握手、WS 消息与同端口 HTTPS 按实际产物验收。

边界与默认值：服务端消息上限与排队上限各为 1 B–64 MiB（默认仍为 1 MiB），连接数 1–4096（默认 64）。`package_max_length` 必须介于消息上限与两倍之间，并为帧头留空间；默认 2 MiB。`message_seconds` 为 (0,60] 秒（默认 30）。原生 `heartbeat_idle_time` / `heartbeat_check_interval` 使用整数秒，旧的 `package_max_bytes`、浮点秒 `idle_seconds` / `heartbeat_seconds` 继续兼容，冲突配置明确拒绝。客户端的默认消息上限仍为 1 MiB；`receive($seconds)` 返回原生已重组的完整消息，`null` 表示关闭或超时，不代表空消息。

默认由 Swoole 自动回复 Ping。开启 `open_websocket_ping_frame` 后，框架负责原样回复一次 Pong，再通过 `onControl(int $fd, int $opcode, string $data, ExecutionScope $scope)` 观察；业务不要再次应答。`ping()` / `pong()` 主动发送的控制载荷最多 125 字节。`onClose(int $fd, int $reactorId)` 对已接受连接结算一次，覆盖主动断开、异常、对端关闭及停止；第二参数是 reactor ID，服务退出兜底为 -1，不是 WebSocket 关闭状态码。

服务端可对 `subprotocol` 与 `allowed_origins` 设策略：**Swoole 原生的 `websocket_subprotocol` 会无条件回显配置值**（客户端不发或发其他值时也回显），因此本组件在握手完成时另行核对客户端是否真的提供该子协议，未提供按 1002 关闭；Origin 存在时必须与白名单精确匹配，不匹配按 1008 关闭。**Origin 缺失不直接拒绝**——那是非浏览器标准工具的常见情形，`onOpen` 第三参数为 `false` 交由业务鉴权。

可编译示例如 [examples/websocket/main.php](https://github.com/zoujingli/typeapp/blob/main/examples/websocket/main.php)。握手、分片、二进制、控制帧、上限、HTTP 共存、子协议/Origin、WSS 与消息作用域均由 Swoole 原生入口承载；各平台的 PHP、AOT、TLS 和资源回收结果按实际构建产物分别记录。MQTT over WS 由 `type-mqtt` 的 Broker 直接使用 Swoole WebSocket Server，未接入这里的 WebSocket 包装；当前 MQTT 对 core 的依赖用于受管 HTTP 客户端。

## TCP

`TcpSocket::client($budget, $host, $port, $maxChunkBytes, $options)` 创建客户端；`TcpSocket::listener($budget, $ip, $port, $maxChunkBytes, $options)` 创建监听。两者在所属线程的已有协程中用 `ExecutionScope::open()` 启动；也可以显式 `start($seconds)` 并在 finally 中停止。默认片段上限为 65536 字节，启动合计截止为 5 秒，覆盖 DNS、连接和 TLS。数字 IPv6 直接使用 AF_INET6，域名沿原生 AF_INET DNS 解析；监听仅接受数字 IP，端口 0 由系统分配。

监听调用 `accept($seconds)` 前预留连接额度，返回尚未 `start()` 的接入连接。同线程子任务可将其登记到自己的作用域，TLS 握手随后在该连接协程完成，监听可继续接入。交接失败必须停止该连接；同线程监听、等待接入的槽及已接入连接共享同一部署分额，不跨线程传递 PHP/TLS 对象。

同一地址与端口不允许重复监听，冲突时 `start()` 返回 `tcp_listen_failed` 并回收失败实例。Windows 使用原生独占地址选项；无需业务代码按平台设置端口复用。

`receive($seconds)` 返回至多一个配置片段的字节，空字符串仅表示 EOF。`send($data, $seconds)` 使用原生 `sendAll()`，超限在提交前拒绝；短写、超时或取消会停止连接，远端结果可能部分到达，不能自动重发。相同线程内允许一读一写并行，重复同方向操作明确拒绝。`shutdownWrite()` 保留读方向；业务协议自行限制总消息大小，不把一次读取视为一条消息。

TLS 通过 `open_ssl=true` 启用，沿用 `ssl_cert_file/ssl_key_file/ssl_cafile/ssl_host_name/ssl_verify_peer/ssl_protocols`，客户端默认验证证书链和主机名，仅允许 TLS 1.2/1.3。监听需要证书与私钥。`socket_buffer_size` 为 65536–1048576 字节，`backlog` 为 1–4096；它们不替代连接预算。网络等待、DNS、TLS、部分发送、取消和原生 FD 关闭均复用 Swoole，不另建 I/O 循环。

`stop()` 请求关闭并取消在途操作，原生 FD 关闭后才归还额度；同线程 `awaitClosed($seconds)` 等待真实完成，等待超时仍保留额度。状态、在途数量及字节预算通过 `statistics()` 观察。线程启动、示例及逐平台验证边界见[TCP/TLS 原生接入](https://github.com/zoujingli/typeapp/blob/main/docs/development/tcp-native-io.md)与[可编译示例](https://github.com/zoujingli/typeapp/blob/main/examples/tcp/main.php)。HTTP/WebSocket 和 MQTT 角色迁移仍按各自任务验收。

## UDP

`UdpSocket` 是客户端和服务端共用的原生协程入口。在已有协程中用 `ExecutionScope::open()` 启动，调用 `sendTo($ip, $port, $data)` 和 `receive($seconds)` 收发完整报文，退出时关闭作用域。`receive()` 返回 `['data' => string, 'address' => string, 'port' => int]`，空字符串仍是携带来源的有效报文；发送成功只表示本地提交。绑定和目标只接受数字 IP，IPv6 端点明确只接收 IPv6，不自动解析主机名。

构造参数为 `UdpSocket(ResourceBudget $budget, string $address, int $port = 0, int $maxDatagramBytes = 8192, array $options = [])`。相同线程和退役代次共享一份 `DeploymentBudget::poolBudget()`；收发固定在启动协程，其他协程只能观察统计或停止。原生选项沿用 `socket_buffer_size`（默认 65536 字节）和 `write_timeout`（默认 1 秒）；每个端点只有一个在途收发、零应用排队报文。单报文上限为 1–65507 字节，超长发送在提交前拒绝，超长接收完整消费后拒绝；不提供分包、可靠重试或顺序保证。

原生等待到期报告 `udp_timeout`，取消为 `udp_cancelled`，停止中的原等待为 `udp_stopped`；原生消息大小错误为 `udp_message_size`，不包装成截断成功。`stop()` 先禁止新操作，调用原生取消，等收发退出后释放 Socket；额度结算排在原生事件循环真正关闭 FD 之后。期间 `statistics()` 保持 `stopping` 和 `allocated=true`，直到状态为 `closed`，不能将停止意图当作已释放。已经关闭的实例不能重启，新一代端点重新构造。

当前固定的 Swoole 6.3 开发快照已在 Socket `recvfrom()` 中为空报文写回来源，直接复用官方实现；构建工具已删除 UDP 补丁，独立 TLS 入口仍为标准 stream hook 保留必要修正。来源缺失仍明确报告 `udp_peer_unavailable`。复现、原生预算与逐平台构建状态见[UDP 原生接入](https://github.com/zoujingli/typeapp/blob/main/docs/development/udp-native-io.md)，可执行例子见[UDP 示例](https://github.com/zoujingli/typeapp/blob/main/examples/udp/main.php)。

`write_timeout` 通过原生 `SO_SNDTIMEO` 设置，`statistics()['write_timeout']` 返回原生回读的实际秒数。Socket 的 `setProtocol()` 不接收发送期限，不能用它的 true 返回值判断超时配置有效。

## 主仓验证入口

以下命令在安装完整开发依赖的 [TypeApp 开发主仓](https://github.com/zoujingli/typeapp/blob/main/composer.json)根执行，不是分发子仓默认自带的脚本。需要真实数据库、Redis、Linux SDK 或容器的用例应按其文档准备专属测试环境；先构建相应产物，再运行 native 验收。

```sh
composer check:assembly
composer build:commands
composer test:commands
composer test:websocket
composer test:websocket-compat
composer test:websocket-native
composer build:http
composer test:http
composer test:routing
composer build:routing
composer test:routing-native
php tests/configuration.php
```

- [嵌套配置与 dotenv](https://github.com/zoujingli/typeapp/blob/main/docs/development/configuration.md)
- [成品案例：物联中心](https://github.com/zoujingli/typeapp/blob/main/docs/development/typeapp.md)
- [HTTP 接入安全](https://github.com/zoujingli/typeapp/blob/main/docs/development/http-trust.md)
- [开发通道目录教程：共同装配、同步事件与受管 HTTPS](https://iots.top/next/#/guide/catalog-reliability)
