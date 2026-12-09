# 普通 Windows 重装恢复

站点启用此功能后，App 在本机读取 Windows 硬件标识，在登录时登记该标识对应的站内设备码。卸载 App、删除 AppData 中的安装密钥，或者重装系统后，同一台电脑只要仍读到原值，面板就将新的安装密钥绑定到原设备。原设备在当前滚动窗口内符合哪一级就下发哪一级；当前门槛、已生效的限级、账号解绑及节点确认照常执行。

### 识别范围

- 提供方为 `windows_hwid_v1`。标识来源为 `smbios`（SMBIOS 类型 1 系统 UUID）或 `ek`（TPM 背书密钥公钥）。同一台电脑的两个来源会得到不同的 DVE，App 应对同一设备固定使用同一来源。选择顺序和无效值的排除规则由 App 实现。
- 更换主板通常会改变 SMBIOS UUID，更换或停用 TPM 会改变 EK 来源。读到新值时无法通过这条路径定位旧记录，按新设备开始积累。
- 同账号的另一台电脑通常得到不同的 DVE，有配额时从 L0 开始；账号名下其他电脑的等级不会自动继承。
- 恢复接口需要客户端计算的站内摘要和本次安装的签名。签名只能确认新安装持有该密钥。被修改的客户端如果能伪造相同的底层标识或摘要，可能接回原设备。这是站点为自动恢复体验接受的取舍，与[普通安卓重装恢复](android-ssaid-recovery.md)相同。
- 克隆系统、部分主板和虚拟机可能出现相同的 UUID。面板对 Windows 提供方设有接管上限，见下文“防重复保护”。

### App 与面板契约

1. 沿用 App 账号会话及 `hardware/challenge`，提供方为 `windows_hwid_v1`，安装公钥为 Ed25519。App 验证返回的七行挑战中的站点、提供方、账号、安装指纹、随机数和截止时间。
2. 标识值规则：
   - `smbios`：SMBIOS 类型 1 系统 UUID 的规范小写 8-4-4-4-12 形式，与 `(Get-CimInstance Win32_ComputerSystemProduct).UUID` 转为小写后的字符串相同。
   - `ek`：原始 `PCP_EKPUB` 数据块字节的 SHA-256 小写十六进制。
3. 将 `XV2B-WINDOWS-HWID-V1`、站点 ID、`<来源>:<值>` 依次用一个 LF 连接，无尾随换行，取 UTF-8 字节的 SHA-256 小写十六进制作为 `subject`。
4. App 用新安装私钥签署 `message + LF + subject`，向 `hardware/bind` 提交 `public_key, provider, challenge_id, subject, signature`，不带 `attestor_signature`。面板验证当前账号的单次挑战及签名，以 `XV2B-DVE-WINDOWS-HWID-V1`、站点、提供方、`subject` 按 LF 拼接，用站内密钥做 HMAC-SHA256 得到 DVE。该命名空间与安卓（`XV2B-DVE-ANDROID-SSAID-V1`）和独立证明（`XV2B-DVE-ID-V1`）互不相通，相同摘要不会落到同一 DVE。
5. 首次且有新席位资格时，面板返回 `409 hardware_new_seat_required`，App 经原账号配额流程入席后再登记。有效原席位已满也能直接复用。新安装取节点配置时按原设备的使用记录实时评估，旧安装签名者退役，节点确认新凭证后才有可用入口。
6. 面板返回 `409 hardware_identity_conflict` 时，App 放弃自动恢复，改用本次安装登录，即按新设备从 L0 开始。

固定测试值（站点 `fixture.example`，完整向量见 [windows-hwid-v1.json](../../tests/Fixtures/windows-hwid-v1.json)）：

| 来源 | 值 | `subject` |
| --- | --- | --- |
| `smbios` | `4c4c4544-0042-3510-8048-b4c04f564433` | `a6cf9475580544ae4ff6b91fb47768f2e6399dd3e1f8255eb762c2180ba5eff3` |
| `ek` | `fixture-ek-public-blob` 的 UTF-8 字节，取 SHA-256 得 `02ca0cc4b34daa6b92d084c07f7f0ee8422fcf0450793db8627f36a49a6f2c4e` | `7e45d86a1ee8658f89a3705930e818df27097ef899c60e99671d7bfb3f63fae4` |

### 站点配置

| 设置 | 默认 | 用途 |
| --- | --- | --- |
| `DEVICE_TRUST_WINDOWS_HWID_RECOVERY` | `false` | 开启 Windows 标识恢复。关闭时挑战和绑定均返回 `422 hardware_provider_unavailable`。 |
| `DEVICE_TRUST_WINDOWS_HWID_MAX_TAKEOVERS` | `3` | 窗口内允许的不同安装接管次数。 |
| `DEVICE_TRUST_WINDOWS_HWID_TAKEOVER_WINDOW_DAYS` | `7` | 接管计数的滚动窗口天数。 |

该开关依赖现有的设备和硬件登记开关、站点 ID、持久站内密钥及账号白名单，与安卓开关互相独立。若 `DEVICE_TRUST_HARDWARE_PROVIDERS` 中已有同名独立签发者，保留该签发者的双签模式。部署前须运行迁移 `2026_12_07_000009_create_device_trust_hardware_takeovers.php`；缺少接管表时 Windows 绑定返回 `503 hardware_schema_unavailable`，阈值小于 1 时返回 `503 hardware_configuration_unavailable`。

### 防重复保护

- 只对 `windows_hwid_v1` 生效。接管指另一个安装取代某个 DVE 的当前安装。首次登记和同一安装重复绑定不计入。
- 每次接受的接管记入 `v2_dt_hw_takeovers`。新的接管到来时，如果该 DVE 在过去 7 天内已有 3 个不同安装接管，面板返回 `409 hardware_identity_conflict`。本次请求不改变设备归属、安装密钥、席位、凭证代次和节点授权，也不换发密码，当前持有者继续可用。
- 每次拒绝都会在 `v2_dt_hw_conflicts` 中记录首次和最近一次拒绝时间及累计次数。早期接管移出窗口后，自动恢复重新可用，但冲突标记保留，供管理员查看。本版没有清除标记的后台操作。
- 安装评级查询 `GET /api/v1/{后台路径}/device-trust/install/{安装码或 DVE}/rating` 及其预览接口返回 `hardware_conflict`（是否曾拒绝）、`hardware_conflict_detail`（`refusal_count`、`first_refused_at`、`last_refused_at`，无记录时为 `null`）和 `hardware_takeovers`（当前窗口内的不同接管安装数）。设备信任策略页在设备码下方显示“设备码冲突”提示。

### 面板验收

[DeviceTrustHardwareTest](../../tests/Feature/DeviceTrustHardwareTest.php) 新增用例覆盖：两组固定测试值的摘要和 DVE；首次登记需要席位；已满的 1/1 席位下换安装密钥后接回原 DVE，凭证换代，席位和评级归属不变；相同摘要在安卓和 Windows 下得到不同 DVE 且互不接管；第 4 个不同安装在 7 天内被拒，两次拒绝前后状态逐字节一致且冲突计数递增，窗口滑出后恢复可用；开关关闭返回 422；安卓接管不计数；同名独立签发者保留双签。改造前先用原代码固定了一个安卓 DVE 值，改造后保持一致。[DeviceTrustHandshakeTest](../../tests/Feature/DeviceTrustHandshakeTest.php) 的满额恢复用例新增 Windows 提供方，验证节点换代、L3/L2 下发、凭证共享限级和 91 天后回到 L0。[DeviceTrustRatingTest](../../tests/Feature/DeviceTrustRatingTest.php) 验证评级接口的冲突字段。

本轮使用合成标识，未做真机验证。

### Windows 实机验收

待补充。
