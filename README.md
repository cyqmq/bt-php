# php-bt — 纯 PHP 实现的 BitTorrent 下载器 / 做种器

一个**零依赖**的 BitTorrent v1 客户端，用纯 PHP 实现：完整覆盖 `.torrent` 解析、HTTP/HTTPS/UDP Tracker、Peer Wire 协议、多文件存储、断点续传、下载、做种，以及 `.torrent` 创建工具。

- 单进程、非阻塞 socket + `stream_select()` 事件循环
- 支持多文件 / 单文件种子、compact peers、UDP Tracker (BEP 15)
- 下载完成后可继续做种（`--seed` 或 `seed` 子命令）
- 断点续传：启动时对已存在数据逐片 SHA-1 校验，只补齐缺失分片
- 分片选择：优先完成下载中的分片 → 稀有优先 → 末段 Endgame 重复请求
- 命令行进度条（进度、速度、连接数、ETA）与日志

> 已在 Windows + PHP 8.4.29 (NTS x64) 下通过全部单元测试与本地回环端到端测试（真实 TCP/UDP 通信）。

---

## 1. 快速开始

项目位置：`C:\Users\Administrator\bt-php`

本机 PHP 不在 `PATH` 中，`bt.cmd` 会自动按以下顺序查找 PHP：

1. 环境变量 `PHP_BT_PHP` 指定的 `php.exe`
2. `PATH` 中的 `php`
3. `%LOCALAPPDATA%\Temp\opencode\php\php.exe`（本机已有 PHP 8.4.29）

```bat
cd /d C:\Users\Administrator\bt-php

bt.cmd --help
bt.cmd info ubuntu.torrent
bt.cmd download ubuntu.torrent -d D:\Downloads
bt.cmd download ubuntu.torrent -d D:\Downloads --seed
bt.cmd seed ubuntu.torrent -d D:\Downloads -p 6881
bt.cmd create D:\share\myfile.iso -o myfile.torrent -t udp://tracker.example:6969/announce
```

如果你的 PHP 已在 `PATH` 中，也可以直接运行：

```bash
php bin/bt.php download xxx.torrent -d /path/to/save
```

没有 Tracker（或 Tracker 被墙 / 内网环境）时，可以直接指定做种端地址：

```bat
bt.cmd download xxx.torrent -d D:\out --no-tracker --peer 192.168.1.10:6881
```

要求：**PHP >= 8.1 CLI（64 位）**。核心只用标准库（`hash`、`stream`、`random`）；HTTPS Tracker 需要 `openssl` 扩展。

---

## 2. 命令说明

```
php bin/bt.php download <file.torrent> [options]   下载（可选下载完后继续做种）
php bin/bt.php seed <file.torrent> [options]       做种（要求数据已完整存在，--dir 目录下）
php bin/bt.php info <file.torrent>                 查看种子信息
php bin/bt.php create <file|directory> -o <out.torrent> -t <tracker-url> [options]   创建种子
```

### download / seed 选项

| 选项 | 说明 |
| --- | --- |
| `-d, --dir <path>` | 数据目录，默认当前目录。种子内文件路径（含种子名）拼在该目录下 |
| `-p, --port <port>` | 监听端口，默认 `6881`；`0` 表示由系统分配 |
| `--peer <ip:port>` | 手工添加 Peer，可重复；可配合 `--no-tracker` 完全不用 Tracker |
| `--no-tracker` | 忽略种子里的 Tracker 地址 |
| `--max-peers <n>` | 最大同时连接数（1–50，默认 30） |
| `--max-uploads <n>` | 上传槽位数（默认 6） |
| `--pipeline <n>` | 每个 Peer 的未完成块请求流水线深度（1–64，默认 16） |
| `--seed` | 下载完成后不退出，继续做种；配合 `Ctrl+C` 退出 |
| `--check` | 即使文件尺寸看起来完整也强制重新 SHA-1 校验全部已有数据 |
| `-q, --quiet` | 不显示进度条（日志仍输出） |
| `-v, --verbose` | 输出连接、握手、每片完成等详细日志 |

### create 选项

| 选项 | 说明 |
| --- | --- |
| `-o, --output <file>` | 输出 `.torrent` 路径（必填） |
| `-t, --tracker <url>` | Tracker 地址，可重复（至少一个；支持 http/https/udp） |
| `--piece-length <n>` | 分片大小，2 的幂，16 KiB – 4 MiB；默认按文件总大小自动选择（目标约 1000–1500 片） |
| `--private` | 标记为私有种子 |
| `--comment <text>` | 备注 |

### 退出码

- `0` 成功
- `1` 运行错误（文件不存在、端口占用、磁盘写入失败等）
- `2` 参数错误

---

## 3. 使用示例

**本地创建并做种**

```bat
bt.cmd create D:\share\demo -o D:\share\demo.torrent -t http://127.0.0.1:8080/announce --piece-length 32768
bt.cmd seed D:\share\demo.torrent -d D:\share -p 6881
```

**另一台机器 / 另一个目录下载**

```bat
bt.cmd download D:\share\demo.torrent -d D:\downloads
```

**无 Tracker，直连做种端**

```bat
bt.cmd download D:\share\demo.torrent -d D:\downloads --no-tracker --peer 192.168.1.10:6881
```

**下载完成后继续做种**

```bat
bt.cmd download xxx.torrent -d D:\downloads --seed
```

**查看种子**

```bat
bt.cmd info xxx.torrent
```

**断点续传**：直接用相同的 `-d` 目录重新运行 `download` 即可。程序启动时会扫描已存在且尺寸足够的数据并逐片校验，输出如 `Existing data: 30/80 pieces verified (37.5%)`，然后只下载缺失/损坏的分片。

---

## 4. 测试

```powershell
$php = "$env:LOCALAPPDATA\Temp\opencode\php\php.exe"
cd C:\Users\Administrator\bt-php
& $php tests\run.php     # 单元测试：26 项
& $php tests\e2e.php     # 端到端测试：7 个场景，真实回环 TCP/UDP 通信
```

- `tests/run.php`：Bencode 编解码/非法输入、Torrent 解析与路径安全、TorrentBuilder、Storage 跨文件读写/校验/修复/续传、DownloadState 选择器/接收/endgame/内存预算。
- `tests/e2e.php`：启动独立的 `tests/mock_tracker.php`（HTTP Tracker）、`tests/mock_udp_tracker.php`（UDP BEP 15 Tracker）、做种进程和下载进程，覆盖：
  1. 创建种子 + `info` 命令
  2. 做种端校验已有数据并 announce（`event=started`）
  3. 通过 HTTP Tracker 下载 80 片，逐字节比对文件
  4. `download --seed` 下载完成后继续做种，第二个客户端从它完成下载
  5. `--no-tracker --peer` 直连下载（`--port 0` 测试系统分配端口）
  6. 断点续传：预置半份数据，复用 30/80 片后补齐
  7. 通过 UDP Tracker（BEP 15）下载，逐字节比对
- E2E 每次运行都会创建临时目录与随机数据，结束时自动清理；全部文件对比使用 SHA-256。

---

## 5. 架构与实现要点

```
bt-php/
├─ bt.cmd                     Windows 启动脚本（自动寻找 PHP）
├─ bin/bt.php                 CLI 入口：参数解析、info/create/download/seed
├─ src/
│  ├─ autoload.php            简单 PSR-4 自动加载（无需 Composer）
│  ├─ Bencode.php             Bencode 编解码；rawDictValue() 取 "info" 原始字节用于 info-hash
│  ├─ Torrent.php             .torrent 解析、info-hash、分片表、文件映射、路径清理
│  ├─ TorrentBuilder.php      流式生成 .torrent（单文件/目录、跨文件连续分片哈希）
│  ├─ Storage.php             全局字节空间 ↔ 文件读写；惰性建目录/句柄；校验；空文件落地
│  ├─ DownloadState.php       分片/块状态机、bitfield、pending 计数、选择器、SHA-1 校验
│  ├─ Peer.php                Peer 连接状态 + 消息构造函数（握手/bitfield/have/request/piece…）
│  ├─ TrackerClient.php       HTTP(S) announce（compact/non-compact/peers6）与 UDP announce（BEP 15）
│  └─ Downloader.php          事件循环、连接管理、Tracker 调度、收发协议、做种上传播板、进度显示
└─ tests/
   ├─ run.php                 单元测试
   ├─ e2e.php                 端到端测试
   ├─ mock_tracker.php        测试用 HTTP Tracker
   └─ mock_udp_tracker.php    测试用 UDP Tracker
```

### 核心流程

1. **准备**：解析种子 → 计算 `info_hash = SHA1(raw info 字典字节)` → 清理文件路径 → 打开监听端口 → 逐片验证已有数据。
2. **发现 Peer**：向所有 Tracker 发送 `event=started`（HTTP GET 或 UDP BEP 15 握手 + announce），将返回的 compact peer 加入候选池；也支持 `--peer` 手工候选。非阻塞 TCP 连接，失败按指数退避重试。
3. **握手**：发送/校验 68 字节握手（协议串、info_hash、peer_id）；之后交换 bitfield/have。相同 `peer_id` 的重复连接按确定性规则去重：双方都保留由字典序较小 `peer_id` 发起的那条连接。
4. **下载**：
   - 每收到 unchoke 后填充流水线：每个 Peer 最多 `pipeline`（默认 16）个未完成块请求，块大小 16 KiB。
   - 选择顺序：① 优先完成已开始的分片（剩余块最少、且该块当前无人请求）；② 否则按稀有度（持有该片的已连接 Peer 数最少）随机打破平局开启新分片；③ 剩余分片 ≤ 4 时进入 endgame，允许对已 pending 的块发重复请求，谁先到算谁。
   - 分片缓冲在内存中按 bitfield 组装；收齐后校验 SHA-1：通过 → 落盘、标记 have、广播 `have`、更新 interested；失败 → 丢弃该片重下。
   - Peer 断开 / choke 时释放其未完成请求的 pending 计数，其他 Peer 可继续认领这些块。
   - 下载中分片缓冲总内存软上限约 64 MiB（按分片大小换算最大并行分片数，至少 4 片）。
5. **做种**：对 interested 的 Peer 按槽位 unchoke（周期性轮换），收到合法 16–32 KiB request 后从 Storage（带单片缓存）读出并回复 `piece`；队列积压超过 4 MiB 时暂不处理新请求形成背压。
6. **完成 / 退出**：全部校验通过 → 创建空文件 → 发送 `event=completed`；非 `--seed` 模式中断开并发送 `event=stopped` 退出；`--seed` 模式继续服务直到 `Ctrl+C`（Windows 通过 `sapi_windows_set_ctrl_handler`，Linux 通过 `pcntl` 若可用）。
7. **健壮性**：keep-alive 每 100 秒；请求 45 秒无任何块返回则断开该 Peer；300 秒无消息断开；连接/握手 15 秒超时；消息长度上限 256 KiB；所有写操作处理部分写与 `EAGAIN`；Tracker 失败按 15s×失败次数退避（上限 300s）。

### 路径与安全

- 种子内的名称与 `files.path` 每个组件都会清理：`/`、`\`、控制字符、Windows 非法字符 `< > : " | ? *` 替换为 `_`；去掉首尾空格/点；`..` 等退化为 `_`；Windows 保留设备名（`CON`、`NUL`、`COM1` 等）加 `_` 前缀，防止目录穿越与非法文件名。
- 所有文件只能落在 `--dir` 目录之下。
- 落盘只写通过 SHA-1 校验的分片；`readRange` 读不满即视为缺失/损坏。

---

## 6. 协议支持范围与限制

**已实现**

- BitTorrent v1 协议（BEP 3）：handshake、choke/unchoke/interested/not-interested/have/bitfield/request/piece/cancel（cancel 仅忽略，请求均即时回复）/port（忽略）/extended（忽略）
- Tracker：HTTP/HTTPS（BEP 3 + BEP 23 compact peers + `peers6` + 非 compact 字典列表）、UDP（BEP 15，含 `started`/`completed`/`stopped` 事件）
- `.torrent` 解析与创建（单文件 / 多文件，`announce` + `announce-list` BEP 12 多 Tracker）
- 断点续传、做种、`--peer` 手工对等端

**未实现（常见但本版本不包含）**

- 磁力链接、DHT（BEP 5）、PEX、`ut_metadata`（BEP 9/10 扩展握手仅忽略，不广告支持）——因此**不能**用 `magnet:?xt=...` 直接下载
- BEP 52（v2 / hybrid 种子的 v2 部分）、MSE/PE 协议加密
- 选择性下载（只下部分文件）、限速、UPnP/NAT-PMP 端口映射
- 多线程 / 多进程并发；Tracker announce 为同步阻塞调用（每个 Tracker 最长约 10 秒，UDP 单次 2 秒×3 次），启动阶段或 Tracker 超时期间会短暂阻塞事件循环
- 仅监听 IPv4 `0.0.0.0`（可向外连接 IPv6 Peer，取决于本机网络）
- 私有种子：不实现 DHT/PEX，不会通过它们泄露私有种子

**Windows 注意事项**

- PHP 在 Windows 上用 Winsock `select()` 限制单次监控的句柄数（上限 64），代码已将 `--max-peers` 限制在 1–50（另加 1 个监听 socket，≤ 51 个句柄）。
- 监听 `0.0.0.0:6881` 时如遇端口占用会报错并提示换 `--port`（或用 `--port 0` 自动分配）。
- 默认端口 6881 是常见 BT 端口；如被防火墙拦截需放行对应端口，或只做下载端（不一定要做种）。

---

## 7. 常见问题

| 现象 | 处理 |
| --- | --- |
| `Port 6881 in use` / 无法监听 | 换 `-p 6882` 或 `-p 0`；做种端需保证入站 TCP 端口可达 |
| 启动后一直 `No peers known yet` | Tracker 不可达或被墙：检查网络/换种子里的 Tracker；可加 `--peer` 直连；`-v` 查看 Tracker 报错 |
| 下载完后别人连不上你做种 | 做种端需要有公网/内网可达的监听端口（路由器端口映射或同机 `--peer` 测试） |
| `Cannot seed: data is incomplete` | `seed` 要求 `--dir` 下数据与种子完全一致；先 `download` 到该目录，或检查 `-d` 是否指对目录 |
| 想强行重验数据 | 加 `--check` |
| 想停止做种 | 按 `Ctrl+C`，程序会关闭连接并向 Tracker 发送 `stopped`（如网络可达） |
| 想看更多细节 | 加 `-v` |
