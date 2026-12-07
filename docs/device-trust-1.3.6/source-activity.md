# 节点来源并发与凭证换代

本扩展由试点节点收集已认证连接的实传证据，适用于同一账号、同一安装凭证的同一代密码。面板迁移 `000007` 创建短期来源记录与操作审计。站点和节点分别显式启用，面板开关为 `DEVICE_TRUST_SOURCE_ENABLED`（默认关闭）。普通订阅和原套餐继续沿用既有账务路径。

## HTTP 契约

向 `POST /api/v1/device-trust/node/source-activity` 发送 JSON。节点认证与 `node/sync` 一致。每批 1–64 条，最多 64 KiB。下面是一条合成样本。

```json
{
  "schema_version": 1,
  "records": [{
    "sample_id": "3dc37c5b-48d1-42ce-bad4-4235f1c7e401",
    "credential_id": "12",
    "generation": 1,
    "started_at": 1800000000,
    "ended_at": 1800000005,
    "source_tag": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
    "region": "CN-GD"
  }]
}
```

- `sample_id` 为节点生成的小写 UUIDv4，重传保持原 ID 和内容。`credential_id` 为规范十进制字符串。`generation`、起止时刻为整数。半开区间 `[started_at,ended_at)` 最长 30 秒，每个秒桶都需有该已认证来源的实际数据传输。空闲、空连接、无有效负载的保活以及不同秒桶之间未观测的空档均不填入。
- `source_tag` 为小写十六进制 HMAC-SHA-256。密钥为本租户独立的 32 个随机字节，同站各节点使用相同密钥。消息是 ASCII 字符串 `source-v1:` 拼接规范来源地址（IPv4 点分，IPv4-mapped 地址先转 IPv4，IPv6 小写标准压缩）。节点只信任直连或经已知可信代理验证的来源，缺少可靠来源时略过采集。轮换标签密钥时在同站节点协同切换。
- `region` 由可信节点使用本地地址地理数据库或经站点配置的源网段映射取得，形式如 `CN-BJ` 或 `CN-GD`（两个大写国家字母、短横线、1–12 个大写字母或数字）。无法确定时填 JSON `null`。各节点应使用同一地域粒度。原始来源 IP、访问目标、App 自报城市、原连接密码均不属于这个接口。
- 面板校验完整时间段落在该节点确认的凭证代次和租约内。首次到达样本开始时间最多距当前 600 秒，结束时间必须已经过去。整个批次在一个事务提交。成功返回 `{"accepted":true,"records_received":1,"records_inserted":1}`；相同节点重复提交已存相同样本时，新增数为 0。改写同一 ID 内容返回 409，无有效租约、无效字段或非法时间返回 422，功能关闭返回 404。故障时按完整原始样本重试，旧账推送独立进行。
- 小时调度执行 `php artisan device-trust:prune-source-activity`，删除入库超过一小时的来源标签样本。调度正常时实际留存约一到两小时。命令同时删除超过 90 天的换代及限级审计，关闭采集后仍可运行。审计只记录凭证、设备、地区、重叠开始时刻、持续时间和处理结果。

## 换代与重复并发

面板观察最近 120 秒。同一标签在不同节点的相邻或重复实传区间先合并。两个不同标签且来自不同已知地区，双方各自在同一段时间连续有实传，重叠时长达到阈值才触发。来源标签地域互相矛盾时跳过该标签。两份设备凭证、先后跨城、同城多出口、仅有登录或先后不连续的短时交叠均可继续正常使用。

首次触发时，仅该凭证换成新的随机节点 UUID，代次加一。旧代可上报截至切换秒的有效用量。App 用原安装签名走已有配置接口，等待至少一个对应节点完成新代加载与 ACK，再取新密码。节点收到新快照或旧租约到期后，终止旧代连接；面板换代到节点应用之间有传播时间。普通计费、安装累计证据不因换代清零。

如果刚换出的这一代在重犯窗口内再次出现独立的持续异地并发，面板再次换密，同时给该设备加有时限的 L0 限制。审计可查看触发地区、代次和到期时间。暂停来源上报后，已经生效的限级继续到原定时间。到期后按站点当前门槛和最近使用记录重新评估。旧代码或跨站转发隐藏来源时，单凭计费明细无法得出设备实际地理位置。

| 可调参数 | 默认值 | 有效范围 |
| --- | ---: | ---: |
| 单次连续重叠秒数 | 10 秒 | 2–60 秒 |
| 换发后重复冲突窗口 | 7 天 | 60 秒–30 天 |
| 再次冲突的临时 L0 期限 | 1 天 | 60 秒–30 天 |

环境默认值分别为 `DEVICE_TRUST_SOURCE_MIN_OVERLAP_SECONDS`、`DEVICE_TRUST_SOURCE_REPEAT_WINDOW_SECONDS` 和 `DEVICE_TRUST_SOURCE_HOLD_SECONDS`。管理设置覆盖环境默认值。来源观测与设备使用的服务归类分开存储，来源记录不计入升级评分或套餐流量。

## 独立验收

`vendor/bin/phpunit tests/Feature/DeviceSourceRiskTest.php` 通过 Laravel HTTP 内核和 SQLite 校验上报、重传、换代、撤销及临时限级的处理结果。

`php tests/Integration/DeviceSourceRotationRace.php` 使用多个 PHP 进程和独立 MySQL 连接。运行前设置 `APP_ENV=testing`、测试用 `APP_KEY` 和本机测试数据库连接，并指定以 `qa_` 开头的全新空库。脚本会在该库建表，完成后保留数据以供查看。Windows 下若本机 Symfony Process 依赖 COM 扩展，使用 `php -d extension=com_dotnet tests/Integration/DeviceSourceRotationRace.php`。

在隔离 MySQL 8.4.3 中验证了三个场景。旧 ACK 读取候选快照后发生换代，恢复执行时收到 409，旧租约截止前的合法用量仍可补报。两个节点同时提交来自不同地区的持续实传，同一代仅发生一次换密。迟到超过判定窗口的数据只存证，重犯窗口到期后新发生的并发只触发换密。
