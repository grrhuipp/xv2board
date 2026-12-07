# 设备硬件身份与重装恢复（v1 试点）

`DVE_` 标识同一站点、同一证明提供方确认的物理设备。安装密钥标识当前 App 安装，节点凭证按设备和账号分别生成。卸载或重装系统后，只有证明提供方仍能确认同一物理设备、旧设备此前登记成功且原账号席位仍有效，面板才恢复原设备的评级历史。实际可用的平台和重装场景取决于证明提供方。

## 端点和签名

两个端点均为 JSON POST，路径前缀是 `/api/v1/{AppClientSettings::path()}/device-trust/hardware`。使用现有 App 账号授权头。仅允许设备试点和硬件试点均启用、列入测试范围且订阅有效的账号。先取得账号会话，再请求硬件恢复，最后调用现有签名配置端点。同账号配额已满时可沿用账号登录会话，在新安装占用普通设备席位之前申请恢复。

1. 向 `/challenge` 发送 `{"public_key":"…","provider":"…"}`。公钥为安装的 Ed25519 原始 32 字节，使用标准 Base64 和填充。成功响应为 `{"code":"ok","data":{…}}`，其中含 `provider`、`install_id`、`challenge_id`、`expires_at` 和 `message`。`install_id` 是公钥原始字节的 SHA-256 小写十六进制。随机挑战为 64 位小写十六进制，120 秒过期，每个账号最多保留 32 个未到期的挑战。
2. App 核对服务端消息中的站点、提供方、账户、当前安装公钥指纹、挑战和有效期。将挑战交给独立证明提供方。提供方验证可信的平台证据、物理设备的稳定身份、以及同一设备对该挑战和新安装密钥的绑定，返回 `subject` 和 `attestor_signature`。可单凭另一台机器提供的序列号或可复制证明签发的提供方不满足此契约。提供方在自己的受信服务器持有签发私钥。
3. 双方对**完全相同的字节**分别进行 Ed25519 detached 签名。输入是返回的 `message`、一个 LF、再接 `subject`，均为 ASCII，无尾随换行。独立提供方给出的 `subject` 是 64 个小写十六进制字符，应为该站点范围内稳定且不暴露序列号的身份。不要在客户端根据 IP、硬件序列号或普通系统 ID 自行签发。
4. 向 `/bind` 发送 `public_key, provider, challenge_id, subject, attestor_signature, signature`。两个签名分别来自签发者和新安装私钥，均为 64 个原始字节的标准 Base64。面板通过账号会话取得账号 ID。成功结果中的 `device_id` 是 DVE，`install_id` 是当前安装公钥指纹，`state` 是 `registered`、`current` 或 `recovered`。成功消耗挑战。

签名消息中的 `ACCOUNT` 和 `EXPIRES_AT` 均为十进制整数。最后一行 `SUBJECT` 由签发方给出，前七行由面板返回为 `message`。

```text
XV2B-DVE-BIND-V1
SITE
PROVIDER
ACCOUNT
INSTALL_ID
CHALLENGE_ID
EXPIRES_AT
SUBJECT
```

## 站点配置

| 设置 | 用途 |
| --- | --- |
| `DEVICE_TRUST_HARDWARE_ENABLED` | 默认关闭。开启后才允许提出新的硬件挑战与绑定。 |
| `DEVICE_TRUST_HARDWARE_SITE_ID` | 品牌站点命名空间。首字符为 ASCII 字母或数字，其余允许字母、数字、点、下划线、短横，最多 128 字符。 |
| `DEVICE_TRUST_HARDWARE_ID_KEY` | 站点独有的随机 32 字节密钥，标准 Base64。妥善备份，维护期间保留原值。 |
| `DEVICE_TRUST_HARDWARE_PROVIDERS` | JSON 对象，把提供方名映射至其受信 Ed25519 公钥的标准 Base64；提供方名首字符为小写字母或数字，其余允许小写字母、数字、点、下划线、短横，最多 64 字符。 |

面板生成 `DVE_` 后接 `HMAC-SHA256` 的 64 位小写十六进制串。HMAC 输入按 LF 拼接 `XV2B-DVE-ID-V1`、站点、提供方、已验证的 `subject`，无尾随换行。数据库固定站点和密钥的校验值，错误更换会返回 503。更换提供方名字也会进入不同的身份空间。数据库保存 DVE、安装归属和账号席位，硬件接口不会保存原始 `subject`、证明签名或原始硬件标识。不要把签名消息、提供方回执和签发私钥写入 App 诊断或代理日志。

## 恢复与并发

- 首次绑定将安装指纹固定为内部评级归属。后续恢复只更换当前安装签名者，原设备的使用、限级、账务和多个账号各自的节点凭证仍可按原记录解释。硬件绑定不会创建、扩充或重新激活普通账号席位。
- 有效恢复在同一事务中为各账号尚未撤销的凭证更换代次与协议密钥。旧代次仅接收原授权时间内的迟到用量。在节点同步并确认新代次后才能领取新连接参数。
- 一个 DVE 只允许一个当前安装。一次换绑使该设备所有已经发出的竞争恢复挑战失效。真正发生在其后的另一次重装可重新发起证明。已退役签名者无法再取配置；暂停硬件登记、移除签发配置均不会恢复旧钥权限。
- 同一账号的原设备席位继续占用原一席，设备额度已满也可复用。若普通登录已为新安装另立活跃席位，或者新安装已经独立积累过凭证、评级或限制，返回冲突并保持原数据；App 应在试点恢复流程中先绑定，再创建独立设备凭证。已解绑或被明确撤销的席位不能靠恢复重新启用。
- 若当前平台缺少可独立验证的稳定身份，走现有安装密钥流程。Android 或 Windows 在卸载、重装甚至恢复出厂后能否提供同一可信身份，需要对应提供方和真机单独验收。面板的合成签发者用例验证接口、密码学绑定与数据库恢复行为。

## 调试与验收

| 返回 | 含义 |
| --- | --- |
| 403 `invalid_hardware_proof` | 两份签名中至少一份无法验证。 |
| 403 `hardware_seat_unavailable` / `credential_revoked` | 原账号席位不可用，或凭证明令撤销。 |
| 409 `hardware_new_seat_required` | 硬件和新安装的签名有效，当前账号有配额且首次为该安装申请席位。App 经现有账号设备登记流程取得席位后，重新申请挑战并绑定；仅返回该提示时不创建任何席位或凭证。已满额、曾解绑以及换绑其他持有者时不会给出此提示。 |
| 409 `challenge_unavailable` / `hardware_holder_superseded` | 挑战已经消费、到期、归属不符，或该安装与挑战已被后续恢复取代。 |
| 409 `install_already_associated` / `install_has_separate_history` / `hardware_duplicate_seat` | 新安装已归属于其他设备、已有独立历史，或存在重复活跃席位。 |
| 422 `hardware_provider_unavailable` / `invalid_hardware_encoding` | 面板未启用该提供方，或签名、公钥编码无效。 |
| 503 `hardware_identity_scope_changed` | 站点标识或派生密钥被更换。核对原站点配置。 |

本地运行 `vendor/bin/phpunit --filter DeviceTrustHardwareTest`。在全新的本地 `qa_*` MySQL 8 数据库中，使用 `APP_ENV=testing php tests/Integration/DeviceTrustHardwareRace.php` 可复现两个独立 PHP 进程代表不同账号同时申请恢复、稍后再次恢复，以及两代旧节点用量的截止检查。使用该集成工具前须另外创建空库并配置本地连接。
