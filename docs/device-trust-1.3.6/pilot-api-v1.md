# XV2B 安装凭证与节点用量联调契约 v1

已支持能力协商的 App 和原生节点可继续接入[节点观测与 L0–L3 分层扩展](observation-tiers.md)。本页保留早期固定 L0、只核对原始字节的兼容契约和当时的验收记录。

适用对象是待发 App 1.3.6 和 V2Node 的开发者。本轮在独立测试站上打通一台 VLESS/TCP 节点，使用合成账号和 L0 测试入口。试点接口均使用 POST、JSON，返回 private/no-store。旧 App 的登录、设备名额、SmartRoute、普通 SUB、UniProxy 继续由各自原接口处理。切换生产认证、停收旧 App 上报及等级迁移需要另行联合验收。

## 普通 App 的新账号注册

在「App 管理 → 行为评级」调整注册模式、滚动窗口和每个已验证安装可成功创建的账号数。新站初始关闭，预填上限 3 个、窗口 1,440 分钟。兼容模式接受旧 App 的原注册请求，对新版签名注册执行上限。强制模式要求所有通过 App 注册接口新建账号的请求提供证明。网页和兑换注册继续执行 Passport 自身规则。三种模式均不改变登录、切换账号、设备席位和第三方订阅。申请挑战、密码或邀请码校验失败均不占次数。

启用前需执行 `2026_12_08_000001_create_device_registration_limits.php` 和 `2026_12_08_000002_create_device_registration_settings.php`。未保存管理设置时读取 `DEVICE_TRUST_REGISTRATION_MODE`、`DEVICE_TRUST_REGISTRATION_MAX_ACCOUNTS` 及 `DEVICE_TRUST_REGISTRATION_WINDOW_MINUTES`；全站设备试点开关关闭时，注册限额随之关闭。

1. 从原 App `GET /api/v1/{App路径}/config` 读取 `data.registration_proof`。启用时为 `{"version":1,"mode":"compatible"}` 或 `{"version":1,"mode":"required"}`。关闭时省略该字段。临时读不到策略时返回模式 `unavailable`，客户端保留其他 App 功能，并暂停新注册。
2. 在已确认的站点向 `POST /api/v1/{App路径}/device-trust/registration/challenge` 提交与注册时一致的 `email` 和标准 Base64 编码的 32 字节 Ed25519 安装公钥 `public_key`。成功响应含 `code=ok` 及 `data.challenge`、`data.message`、`data.expires_at`。挑战有效期为 120 秒。
3. 消息包含六行，以单个 LF 相连，末尾没有换行。各行依次为 `XV2B-APP-REGISTER-V1`、站点摘要、邮箱摘要、公钥摘要、64 位小写十六进制随机数、十进制 Unix 到期秒数。摘要均采用 SHA-256 和小写十六进制。邮箱按提交文本的 UTF-8 字节计算，保留大小写，公钥按解码后的 32 字节计算。站点显式配置 `device_trust_hardware.site_id` 时对前缀 `id`、一个零字节及该标识求摘要，否则使用前缀 `url`、一个零字节及移除末尾斜杠的面板 `app.url`。客户端核对来源、用途和消息内容后用本机私钥签名。
4. 在正常 App 注册请求上附加 `registration_proof` 对象，其中 `challenge` 为原挑战令牌，`public_key` 为同一公钥，`signature` 为 64 字节签名的标准 Base64 编码。注册成功仍返回原 App 的 `status=1`。挑战仍有效时，已成功的同一证明再次提交返回 409；新请求触及上限返回 429 与 `Retry-After` 秒数。无效或过期证明返回 422，已被替换的安装钥返回 403。失败后不得无提示去掉签名重试。

面板依据私钥持有证明计数。尚无已认证硬件映射的安装按公钥指纹独立计算。新钥经站内既有恢复流程归到原设备后，按该硬件身份下历代安装钥在窗口内的成功记录合并计算。清除应用数据后重新生成、又尚未与原设备关联的密钥可能被当作新安装。公开 DVE、账号 UUID 和请求 IP 都不能代替持钥证明。

冻结提交 `14dfd2e` 的面板全量回归通过 275 项、3,251 条断言。独立 MySQL 8.4.3 测试中，两个请求同时等待同一安装的最后一个注册名额，放行后一个成功、一个得到 429。数据库的账号数、唯一成功记录数及已用邀请码数均为 2（含一个预置账号）；被拒请求的邀请码仍可使用。另在写成功记录时模拟失败，账号与邀请码一并回滚，重新提交原证明只创建一次。[HTTP 回归](../../tests/Feature/DeviceRegistrationLimitTest.php) · [并发验收](../../tests/Integration/DeviceRegistrationConcurrencySmoke.php)

App 产品提交 `16ee75d` 的普通注册表单也通过本地 HTTPS 访问了该版本 Laravel。关闭限制时可以按旧流程注册；要求签名时，持有安装钥的测试安装第一次成功，额度用完后留在注册页，显示服务端返回的 60 秒等待时间。缺少安装钥或注册策略暂不可用时，界面直接显示原因。五次表单提交共创建两个测试账号，其中一个带签名。此处使用合成安装钥；旧用户覆盖升级的 +98 候选包来自较早的 App 提交。

## 普通 App 的账号准入

普通 App 从已有的 `user/getSubscribe` 读取账号档案。`data.uuid` 有两种既存格式：32 个十六进制字符，或按 8-4-4-4-12 分组的 36 字符 UUID。注册时面板独立生成 `uuid` 和 `token`，该接口分别返回数据库里对应字段的原值。客户端须保留账号 UUID 的原字符串。与准入或挑战响应中的 `account_uuid_sha256` 比对时，仅转小写、按 UTF-8 编码后取 SHA-256。增加或删除连字符都会改变这个摘要。安装专属的 VLESS 凭证由面板另行生成，节点配置中的 `proxy.uuid` 仍采用 36 字符格式。

在同一 PHP 8.3.30 进程配置的两组独立测试中，启用 Windows COM 扩展后，64 次 `Helper::guid(true)` 均得到 32 字符账号 UUID。关闭该扩展后，64 次均得到带连字符的 UUIDv4。两组测试各自生成的 64 个账号 token 全部为独立的 32 字符值。Windows 双安装测试站使用前一种配置，能通过真实注册流程复现旧 +98 试点客户端的账号读取错误。

已登录 App 在允许启用设备凭证的站点向 `POST /api/v1/{App路径}/device-trust/admission` 发送 `Authorization` 和空 JSON 对象 `{}`。面板从已认证会话读取账号。查询可以在读取设备标识或生成安装公钥之前调用，重试不创建席位、挑战或节点凭证。

成功示例为 `{"code":"ok","data":{"account_id":"41","account_uuid_sha256":"a3414ff0e9139bc82330c8850a8c9add876af1da06e48b029120139164d2c706","state":"device_required"}}`。`account_id` 是十进制字符串。摘要字段与迁移挑战一致，按当前账号 UUID 的小写 UTF-8 文本计算 SHA-256，编码为 64 位小写十六进制。旧 App 已登录会话只保留账号 UUID 时，也能核对本次响应属于当前账号。客户端须核对当前站点和可用的账号标识，只使用本次请求的结果。

| `data.state` | 服务端判定 | App 处理 |
| --- | --- | --- |
| `device_required` | 账号在当前试点名单中 | 继续设备签名流程。设备无法提供公钥时暂停领取节点。 |
| `not_enrolled` | 账号不在名单内，主库中也没有该账号签发过的设备凭证 | 仅在客户端也无该站该账号的迁移或撤销标记时使用旧流程。 |
| `withdrawn` | 账号不在名单内，主库留有该账号的设备凭证，包括待节点确认或已撤销的记录 | 收回旧配置，保持凭证线路关闭。 |

冻结旧身份仅保存将来可供迁移的旧席位和公钥，完成认领的依据是通过双签名后签发的凭证行。账号移出名单时应保留凭证历史，以便识别 `withdrawn`。此查询只决定后续采用的登录流程，领取节点仍须由面板在 `challenge/config` 上重新验权。

试点总开关关闭时返回 404。历史记录查询失败时返回 503 和 `admission_unavailable`。只有当前账号明确收到 200、`code=ok` 和合法的 `state` 才能采用该结果。认证失败、超时、未识别的响应和账号切换后的过期响应都应保持入口关闭。响应带有 `Cache-Control: private, no-store` 和 `Vary: Authorization`。

## 测试站准备

### 1.3.5 已登录安装的试点迁移

隔离面板完成新增迁移表的数据库迁移，并显式开启 `DEVICE_TRUST_LEGACY_MIGRATION=true`。在旧客户端已完成 SmartRoute 注册、切换新版前，对已列入试点的测试账号运行 `php artisan device-trust:freeze-legacy <账号ID>`。命令在账号锁内冻结当时已有的活跃设备行、同账号同 canonical `dev_*` 的活跃 SmartRoute 档案和已登记 Ed25519 公钥。每个账号只冻结一次；重复执行保留第一次的结果，包括空快照。此流程信任切换前原站的设备注册记录。无对应档案、有效旧密钥或完整绑定的安装无法自动迁移。

客户端沿用旧账号的 token 和原测试站。向既有 challenge 请求添加 `legacy_device_id`。从返回的 `data.account_id`（十进制字符串）、`email` 和 `account_uuid_sha256`（小写账号 UUID 的 UTF-8 SHA-256）校验本地账号和试点范围。两把密钥分别对同一 UTF-8 消息签名，五行之间使用 LF，末尾无换行。

```text
XV2B-DEVICE-MIGRATE-V1
<account_id>
<legacy_device_id>
<SHA-256 of raw new public key, lowercase hex>
<challenge_id>
```

config 沿用 `public_key/challenge_id/signature`，另发相同的 `legacy_device_id` 和旧密钥的 `legacy_signature`（Base64）。202、Retry-After、节点 ACK、租约和计量沿用下文约定。两把密钥同时验证成功后，该凭证关联冻结的原设备行。这两个接口均不创建或重新激活设备。数据库账号锁串行化同一旧槽位的认领，同一新指纹可重试；另一把新密钥不能覆盖它。显式解绑或撤销后，旧槽位稍后重新绑定也不能复活已撤销的迁移凭证。

旧登录响应仍携带旧订阅配置。试点开启时，名单内账号以及有设备凭证签发历史的撤出账号，只有当前请求能匹配本账号活跃设备档案时才沿用该档案的旧入口；陌生设备不能借用同账号最近活跃设备的待遇，走基础地址或接口原有的设备名额校验。关闭试点或确认从未入组的旧账号继续沿用原有处理。旧接口中的设备码用于识别旧档案；新版保护入口由独立入口池和安装密钥签名控制。更改 DNS、实际转发和手工配置后，还应核对各入口的实际去向。

1. 使用独立测试库、测试 APP_KEY 和现有 XV2B 基表。运行 `php artisan migrate --path=database/migrations/2026_12_07_000001_create_device_trust_pilot.php` 建立六张 `v2_dt_*` 表。测试数据库需与线上隔离。
2. 未设置 `DEVICE_TRUST_ENABLED` 时，新接口在查询认证表之前返回 404。仅在测试站把它设为 `true`，把 `DEVICE_TRUST_TEST_USER_IDS` 设为测试账号 ID 列表，例如 `41,42`。Laravel 配置缓存启用时，按测试站既有方式刷新缓存。
3. `DEVICE_TRUST_TEST_NODES` 是以节点 ID 为键的 JSON 对象。每台测试节点配置独有的 `token`（可执行 `php -r "echo bin2hex(random_bytes(32));"` 随机生成）、`l0_host`、`l0_port`，可选 `l0_sni` 和 `lease_seconds`（默认 120，范围 30–300）。配置示意如下，替换占位值。

```json
{"7":{"token":"<独立生成的随机节点密钥>","l0_host":"pilot.example.test","l0_port":443,"l0_sni":"pilot.example.test","lease_seconds":120}}
```

节点须在测试站已有 V2Node 节点表内，账号有该组权限、有效套餐和可用流量。远端测试入口使用 VLESS TCP + TLS，校验证书和 SNI。明文测试仅支持 127.0.0.1 或 ::1。此阶段使用普通 TCP，无 Reality、Vision、ECH、自定义加密或传输伪装。

首轮原生节点只转发安装凭证的 TCP 流量，试点下发的 `proxies[].udp` 为 JSON 布尔值 `false`。早期面板 `5bbc450` 标成了 `true`。App 试点自 `222f281` 起兼容这两个布尔值，运行核心时统一关闭 UDP。普通订阅沿用其原有协议能力设置。

## App 领取连接配置

App 路由默认前缀为 `/api/v1/app/device-trust`。站点自定义 App 路径时替换 `app` 这一段。两个请求的 `Authorization` 头沿用 App 登录的账号令牌原值。试点安装生成 Ed25519 密钥对，私钥留在设备，`install_id` 为 32 字节原始公钥的 SHA-256 小写十六进制。使用测试账号的已有设备绑定流程登记此指纹，后台须能查到该账号下同一指纹的有效绑定。这里不会按旧设备码字符串认领历史。正式旧包原机迁移另行验收。

对首次使用的**合成测试账号**，调用原 `POST /api/v1/{App路径}/login`，发送 `email, password, device_id, app_version, os_type`，其中 `device_id` 填上述公钥指纹。读取响应的 `token` 后直接走下面的挑战流程。此试点路径跳过旧 SmartRoute 注册及旧登录响应里的内嵌配置。切账号时使用同一把安装私钥重新登录，两个账号各占自己的一个设备名额。原机覆盖升级、旧绑定已满等存量情况不走这个新装流程。

| 顺序 | 请求 | 预期响应 |
| --- | --- | --- |
| 1 | `POST /challenge`，正文 `{"public_key":"<标准 Base64 公钥>"}` | 200，`data` 含 `install_id, challenge_id, message, expires_at`。随机挑战有效 120 秒。 |
| 2 | `POST /config`，正文 `{"public_key":"…","challenge_id":"…","signature":"…"}` | 首次创建该账号与安装的凭证。节点未确认加载时返回 202、`code=node_pending` 和 `data.retry_after_seconds`，没有连接密码。 |
| 3 | 按 Retry-After 等待，再从步骤 1 获取新挑战并请求配置 | 节点确认后返回 200、`code=ok`。读取 `data.install_id, tier, credential_id, generation, valid_until, proxies`。本轮固定 L0。 |

签名对服务端返回的 `message` 取 UTF-8 原始字节，采用 Ed25519 detached signature，再将 64 字节结果用带填充的标准 Base64 编码。消息恰为四行，用 LF 连接，末尾无换行。字段依次是固定文本 `XV2B-DEVICE-CONFIG-V1`、十进制账号 ID、安装指纹、挑战编号。已消费或过期的挑战返回 409，应取新挑战。错误签名或失效绑定返回 403。测试 App 按当前站点、账号及安装隔离配置，在 `valid_until`（Unix 秒，取本次返回节点中最早的租约截止时间）之前重新验签刷新。节点登录使用 `proxies[].uuid` 内的独立随机 VLESS 密码。一个安装切换付费账号后领取另一份密码。

XV2B 验证的是安装私钥的持有证明。平台若允许导出或备份复制整份私钥，该副本也能生成有效签名。App 端的密钥保护与重装/迁移行为需要在各平台实机验收。已经交付给设备的标准 VLESS 密码同样可被复制，后续轮换入口的领取仍须重新验证安装身份。

## V2Node 拉取、加载和上报

节点前缀固定为 `/api/v1/device-trust/node`。每次携带 `Authorization: Bearer <本节点密钥>`、`X-Node-Id: <本节点十进制 ID>`、`Content-Type: application/json`。共用密钥、节点与密钥不匹配会返回 401。

1. `POST /sync`，正文 `{}`。响应给出 `revision, digest, lease_seconds, credentials[]`。每项含 `credential_id`（十进制字符串）、`generation, account_id, protocol, uuid, account_speed_limit, account_device_limit, expires_at`。两个摘要字段均按原字符串回送。响应包含**额外安装凭证的全量快照**。节点应保留原账号的普通认证用户，将新连接映射回实际付费账号，同账号的多个凭证共享账号限额。
2. 收到完整快照后，先把增删变更真正加载到核心，再 `POST /ack`，正文 `{"revision":"<本次 revision>","digest":"<本次 digest>","loaded_count":1}`。计数等于本次全部安装凭证数，清空时填 0。成功返回 `revision, lease_until`（Unix 秒）。加载失败不 ACK。过期或快照变化返回 409，重新同步。有效租约内同一份 ACK 可重试，截止时间固定。节点在截止前主动请求新快照、加载并确认；租约到期时停用试点凭证，普通账号仍走原认证。
3. `POST /usage` 只发已确认凭证的用量增量。不发送账号密码、设备码、域名、IP、URL 或 VLESS UUID。后台按节点、凭证编号/代次及发生时的有效租约查出归属账号和安装。只有已认证的连接才能产生设备用量。多节点并发的时长保留区间供后续合并。

```json
{
  "schema_version": 1,
  "batch_id": "00000000-0000-4000-8000-000000000010",
  "records": [{
    "sample_id": "00000000-0000-4000-8000-000000000011",
    "credential_id": "23",
    "generation": 1,
    "protocol": "vless",
    "started_at": 1800000000,
    "ended_at": 1800000005,
    "bytes_up": 100,
    "bytes_down": 200,
    "rule_version": 1,
    "observations": [{"service_id": null, "bytes_up": 90, "bytes_down": 180, "active": [[1800000000,1800000005]]}]
  }]
}
```

上例时间和凭证编号是合成值。连到测试站时，换为节点已 ACK 的实际编号、代次及已发生区间。`bytes_up` 为设备上传，`bytes_down` 为设备下载，单位均为原始字节。外层为含保活的总增量，`observations` 记录实际传输证据，各服务上下行分别相加不超过外层总数。只有保活时可用空数组。服务标识为站内跨节点稳定的 64 位十六进制摘要；未归类纯 IP 使用 JSON null，保留其传输和时间证据。首版固定 `rule_version=1`。正式站点规则下发、灰名单权重与等级计算在后续阶段接入。

- 时间统一为半开区间 `[started_at, ended_at)`（Unix 秒）。每条最多 1 小时，须在同一个站点自然日，使用面板 `app.timezone` 拆分；也要在租约出现空档和凭证代次变化处拆分。首次上报支持过去 90 天内完整有效的样本，结束时间不能晚于面板当前时间。
- 每批 1–128 条，最多 256 KiB。每条记录最多 64 个服务，每个服务最多 64 段已排序、无重叠的活跃区间。每个非空 observation 至少一段。不同服务可以同时活跃。
- 将 `sample_id` 与增量一并持久化，重启及重新打包后继续使用原 ID。首次成功返回 `{"accepted":true,"duplicate":false,"records_received":1,"records_inserted":1}`。原批重发返回 `duplicate:true, records_inserted:0`，换批重发原样本返回 `duplicate:false, records_inserted:0`。复用 ID 且内容变化返回 409，整批回滚。未知凭证区间、错误字段、规则或时间返回 422。遇到 409/422 须排查本地批次，不可通过重建样本 ID 再加一笔。

### 单个账号退出试点

将账号移出 `DEVICE_TRUST_TEST_USER_IDS` 并使新配置生效后，该账号再次请求试点 challenge 或 config 会收到 404。节点下一次同步时会从快照中移除其凭证。若节点提交的旧快照仍包含该账号，面板会拒绝这次确认。已经建立的试点连接在节点加载撤回快照或原租约到期时停止。保留在试点中的账号继续按各自的凭证连接。

保持节点接口开启时，已确认租约内发生的用量可以在撤回后首次送达。面板按节点、凭证代次和原租约核对整个采样区间，再归入原账号和设备。同一样本重传只记一次，跨过授权截止时间的样本返回 422。来源接口在原有十分钟补报窗口内收取有效历史证据，已退出账号的迟报不会触发新的换密或临时限级。关闭整个站点的试点开关会同时关闭这些接收接口。

## 一台节点对账

### 与原生 V2Node 联调的判定口径

以下口径适用于 `5bbc450` 的接口字段，供两个客户端用同一组条件验收。

| 情况 | 首轮如何处理和验收 |
| --- | --- |
| 节点首次启用凭证 | ACK 响应提供 `lease_until`。面板在确认事务内按面板时间写下授权起点，v1 没有返回 `applied_at` 或 `server_time`。节点和面板先校时，节点收到成功 ACK 后才允许首次连接。如果时钟偏差导致样本落在授权区间外，保留真实采样时间排查；App 遇到 202 时重新取挑战，直至面板给出有效配置。 |
| 撤销与迟报 | 样本结束时间等于撤销时刻且全段在有效租约内，可以迟报。跨过撤销时刻的样本整体返回 422，整批回滚。节点发现失效时可能已有真实字节；在本地保留有争议的原始样本供对账。可以把其他完整样本用原 sample_id 单独组批提交。不能按时长比例猜测撤销前后的字节，也不能换 sample_id 绕过校验。 |
| 跨午夜 | 本测试面板的 `app.timezone` 为 `Asia/Shanghai`。节点显式配置相同时区，在该时区的午夜拆分；其他测试站须核对自身配置。传输字段仍使用 Unix 秒。 |
| 只有字节计数 | 节点暂时只能可靠提供原始字节时，允许 `observations: []`，这表示缺少可用于分类或活跃时长的观测。同样的空数组也可出现在只有保活的样本中。此阶段只验收用量归属和对账，不能据此判断用户未使用服务、累计有效使用日或验收 L1–L3 评级。 |
| 旧扣量请求结果不明 | 新 `/usage` 的去重只覆盖设备明细。旧 `UniProxy/push` 没有幂等键。节点在旧请求发出后崩溃或未收到回执时，把对应父账号、时间窗和原始增量保留为待对账，避免自动重投。联合验收分别记录可确认的一次扣量，以及故意中断时能否识别结果不明的旧账。 |

有效服务分类、保活排除及活跃区间仍须用能观测实际传输的节点版本单独验收。原生 V2Node 与真实 App 构建的联调结果另记。

把每个试点样本的原始增量按 `account_id` 汇入节点原有账路，与该账号本次其他原始增量合并后，向原 `UniProxy/push` 记一遍。沿用面板既有倍率。不要把 `credential_id` 作为 V2B 用户 ID 投账。新 `/usage` 只写影子表，重试它不会触发任何扣量。旧 `push` 沿用既有语义，不能因影子批次超时而重放同一笔旧账。

```sh
php artisan device-trust:reconcile 7 2026-12-07T00:00:00Z 2026-12-07T00:10:00Z
```

命令只读指定节点的完整样本，输出 `totals`、`accounts[]`、`installs[]`，字节总数为十进制字符串。按账号和按安装求和都应回到同一总计。时间范围切开样本时会返回 `sample_crosses_window`，需把边界移到采样边界。对比旧账时要选可区分普通连接的独立测试流量，先核原始增量，再核原始增量乘节点倍率的扣量。

## 可运行示例与验收范围

- [公开签名和用量测试向量](../../tests/Fixtures/device-trust-v1.json)含完整请求、回执和对账预期。App 可用测试 seed 核对公钥、指纹和签名字节；节点可用 `usage.body` 验证样本序列化。冻结时钟下，样本首次入库 1 条、原批重送入库 0 条，按账号与安装分别对得上传 1180 字节、下载 2100 字节。seed 和固定挑战只用于测试。
- [旧版 HTTP 兼容用例](../../tests/Feature/DeviceTrustLegacyCompatibilityTest.php)分别在关闭试点、开启试点、误调试点接口被拒后运行旧版密码登录、设备注册、App 加密配置和第三方订阅，并核对实际入口、账号 UUID 和设备配额占用。
- `php vendor/bin/phpunit --filter DeviceTrust` 可跑接口、签名、快照、重传、归属及对账测试。PHP 需 SQLite PDO 和 Ed25519 支持。联合例程位于 `tests/Feature/DeviceTrustHandshakeTest.php`，使用两个账号、两台安装和一台节点，涵盖挑战、首次等待、确认下发、重复上报以及旧计费倍率。
- 可设置 `DEVICE_TRUST_V2NODE_BINARY` 指向测试夹具注明 SHA-256 的 Windows V2Node v0.4.6 二进制，并安装 Node.js，以运行回环传输验收。夹具通过旧节点协议适配器连接真实核心，验证两份标准 VLESS 凭证可区分用量。新版 V2Node 对上述三条 API 的原生加载与上报仍需单独联调。
- App Agent 可从挑战签名和 202 重试开始接入测试构建；V2Node Agent 可从附加用户清单、ACK 与持久化增量开始。当前线上包保持原来的认证、统计与入口下发。生产切换须另验旧 1.3.5 及更早实包、1.3.6 原机升级/新装、站点实际协议、额度共享、评分/缓存隔离以及回滚。

### 2026-12-07 本地验证记录

| 场景 | 结果 |
| --- | --- |
| 仓库 PHPUnit Unit + Feature | Windows、PHP 8.3、隔离 Redis、SQLite、启用 V2Node v0.4.6 回环测试，198 项、1577 条断言通过，无跳过。 |
| 旧 App 与后台 | 关闭试点，在全新 MySQL 8.4.3 库导入站点基表后运行 AppSmartRouteSmoke，117 项通过。SmartRoute 后台操作 JS 回归 5 项通过。 |
| 并发写入 | MySQL 8.4.3，14 个独立 PHP 进程，覆盖同批重送、跨批重送及相同样本 ID 内容冲突。最终 3 条唯一用量，上行 678、下行 963 字节。 |
| 标准协议互通 | 本机 Windows 原版 V2Node 核心经适配器接收同账号两份 VLESS 凭证，两路各收发 8192、12288 字节，可分别归属。原版节点不会调用新 ACK 或 usage。 |

### Windows 原生三方联调与真实计费复核（2026-12-07）

**App 到节点。** Windows 无界面 Flutter 引擎运行 App `222f281` 的实际试点会话、DPAPI、守护程序和 Mihomo 核心，经 XV2B `67b3cbc` 的真实 HTTP 路由取得 L0 配置，连接 V2Node `27f2834`。三个账号与安装组合均先收到 202，待原生节点加载并 ACK 后，重新签名取得 200。实际配置为 `udp:false`。下表为本机核心、回环目的端和面板设备明细逐项相符的字节数。

| 账号 | 安装 | 上传字节 | 下载字节 |
| --- | --- | ---: | ---: |
| 8 | A | 4213 | 8252 |
| 9 | A | 2165 | 4156 |
| 8 | B | 6261 | 12349 |

共 11 条设备样本，11 次重复回执后仍为 11 条。旧 App 评分接口收到 0 次请求。此场景使用合成账号、SQLite 和本机回环，旧扣量接收器为测试替身。修正 TCP 能力标记后的面板完整 PHPUnit 回归为 198 项、1578 条断言通过。

**节点到套餐。** 独立一轮使用同一原生节点二进制、XV2B `9085e94` 的真实 UniProxy/push 与 usage、隔离 Redis 异步队列、独立 PHP worker、traffic:update 及全新 MySQL 8.4.3 库。测试预置三份安装凭证，节点倍率为 2。

| 账号 | 节点原始上传 / 下载 | 入账前套餐已用上传 / 下载 | 入账后套餐已用上传 / 下载 |
| --- | ---: | ---: | ---: |
| 2 | 20480 / 20480 | 200 / 2000 | 41160 / 42960 |
| 3 | 4096 / 4096 | 300 / 3000 | 8492 / 11192 |

面板接受唯一一次旧 push 后，夹具故意丢弃回执。节点保留 `legacy_unknown` 供人工对账。独立 worker 处理了 1 条计量任务及 2 条统计任务。设备侧 10 条样本全部入库，节点重试 10 次；结算后再重放一批，新增 0 条。再次运行队列与结算，两账号套餐计数均与表中相同。该结果覆盖这一故障场景，旧 push 本身仍缺少幂等键。

以上两轮早期联调的 `observations` 均为空，只验证原始用量和账务。

后续 Android、Windows 与 XV2B 使用可上报服务与有效活跃区间的节点，结果见[平台、评级及计费验收记录](windows-android-acceptance.md)。
