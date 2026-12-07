<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">

    <title>App 管理 · SmartRoute · {{$title}}</title>
    <link rel="icon" href="{{$logo ?: 'data:,'}}">
    <link href="/assets/admin/sr-utilities.css?v={{filemtime(public_path('assets/admin/sr-utilities.css'))}}" rel="stylesheet">
    <link href="/assets/admin/smart-route.css?v={{filemtime(public_path('assets/admin/smart-route.css'))}}" rel="stylesheet">
    <script defer src="/assets/admin/alpine-3.14.3.min.js" onerror="document.getElementById('boot').textContent='后台脚本加载失败。请刷新页面或检查本地静态资源。'"></script>
    <style>
        [x-cloak]{display:none!important}
        .tier-badge{display:inline-block;padding:2px 10px;border-radius:9999px;font-size:12px;font-weight:500}
        .tier-intl{background:#dbeafe;color:#1d4ed8}
        .tier-public{background:#d1fae5;color:#059669}
        .tier-limited{background:#fef3c7;color:#d97706}
        .tier-sensitive{background:#fee2e2;color:#dc2626}
        .trust-blacklisted{background:#fee2e2;color:#dc2626}
        .trust-untrusted{background:#fef3c7;color:#d97706}
        .trust-observe{background:#dbeafe;color:#2563eb}
        .trust-basic{background:#d1fae5;color:#059669}
        .trust-trusted{background:#e0e7ff;color:#4f46e5}
    </style>
</head>
<body>
<div id="boot" class="notice" x-data x-show="false">正在打开 App 后台… <noscript>请启用 JavaScript。</noscript></div>
<div class="console" data-monitor="/{{ trim(config('horizon.path', 'monitor'), '/') }}" x-data="smartRoute()" x-cloak>
    @include('admin.console-navigation')
    <main>
        <header class="page-head">
            <div>
                <div class="breadcrumb">App 管理 <span>/</span> <span x-text="groups.find(g=>g.keys.includes(tab)).name"></span></div>
                <h1 x-text="page.name"></h1>
                <p x-text="page.note"></p>
            </div>
            <div class="head-actions" x-show="!needsLogin && ['overview','runtime','audience'].includes(tab)">
                <select class="input-field" aria-label="统计范围" x-show="tab==='audience'" x-model.number="days" @change="read('audience')">
                    <option value="0">不限时间</option>
                    <option value="7">近 7 天</option><option value="30">近 30 天</option><option value="90">近 90 天</option>
                </select>
                <small x-show="ready(tab)" x-text="'更新于 '+reads[tab]?.time"></small>
                <button class="btn-back" @click="refresh()" :disabled="requests.some(k=>reads[k]?.loading)">↻ 刷新数据</button>
            </div>
        </header>
        <section class="card" x-show="needsLogin" aria-label="管理员登录">
            <h2>请先使用管理员账号登录</h2>
            <p class="text-sm text-gray-600 mt-2 mb-4">登录后返回本页，重新加载即可查看数据。</p>
            <div class="flex flex-wrap gap-2">
                <a class="btn-primary" :href="'/'+securePath" target="_blank" rel="noopener">去主后台登录 ↗</a>
                <button type="button" class="btn-back" @click="location.reload()">已登录，重新加载</button>
            </div>
        </section>
        <div x-show="!needsLogin">
        @if(config('device_trust.enabled'))
        <section x-show="tab==='upgrade'" class="card">
            <a class="btn-back" href="/{{$secure_path}}/device-trust-policy">管理安装设备试点评级 →</a>
        </section>
        @endif
        <template x-for="k in requests" :key="k">
            <div>
                <div role="alert" class="notice error" x-show="reads[k]?.error">
                    <span x-text="(pages[k]?.name||'配置')+'读取失败。'+reads[k]?.error"></span>
                    <button class="console-link" @click="read(k)">重试</button>
                </div>
            </div>
        </template>
        <p class="notice" role="status" x-show="requests.some(k=>reads[k]?.loading)">正在读取数据…</p>
        <p class="notice error" x-show="page.sections && loaded && !partialSave">后台接口尚未支持按字段保存。为保护现有配置，请同步升级后端后再编辑。</p>

        @include('admin.console-overview')

        <!-- ========== 运行状态 ========== -->
        <div x-show="tab==='runtime' && ready('runtime')" class="runtime">
            <div class="status-line">
                <span>上报队列 <b :class="queueTone()" x-text="queueLabel()"></b></span>
                <span x-text="(runtime.queue_health?.reasons||[]).join(' · ')"></span>
                <button class="console-link" @click="openHorizon()">打开队列监控 ↗</button>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-6">
                <div class="stat-card blue"><div class="text-sm opacity-80">节点清单请求 · 1 分钟</div><div class="text-3xl font-bold mt-1" x-text="runtime.manifest.requests_1m"></div></div>
                <div class="stat-card green"><div class="text-sm opacity-80">缓存命中率 · 5 分钟</div><div class="text-3xl font-bold mt-1" x-text="runtime.manifest.cache_hits_5m || runtime.manifest.cache_misses_5m ? runtime.manifest.cache_hit_rate_5m + '%' : '—'"></div></div>
                <div class="stat-card purple"><div class="text-sm opacity-80">入队事件 · 1 分钟</div><div class="text-3xl font-bold mt-1" x-text="runtime.telemetry_queue.enqueued_events_1m"></div></div>
                <div class="stat-card orange"><div class="text-sm opacity-80">队列待处理批次</div><div class="text-3xl font-bold mt-1" x-text="num(runtime.telemetry_queue.pending_batches)"></div></div>
            </div>
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <div class="card">
                    <div class="section-title">节点清单下发</div>
                    <div class="grid grid-cols-2 gap-3 text-sm">
                        <div>5分钟请求数：<span class="font-bold" x-text="runtime.manifest.requests_5m"></span></div>
                        <div>缓存命中：<span class="font-bold" x-text="runtime.manifest.cache_hits_5m"></span></div>
                        <div>缓存未命中：<span class="font-bold" x-text="runtime.manifest.cache_misses_5m"></span></div>
                        <div>平均耗时：<span class="font-bold" x-text="runtime.manifest.avg_latency_ms_5m + ' ms'"></span></div>
                        <div>缓存时长：<span class="font-bold" x-text="runtime.manifest.ttl_seconds + ' 秒'"></span></div>
                    </div>
                </div>
                <div class="card">
                    <div class="section-title">入口状态</div>
                    <div class="space-y-2 text-sm">
                        <div>全局兜底：<span class="font-bold" :class="Number(runtime.ingress.fallback_enabled)===1?'text-yellow-600':'text-gray-500'" x-text="Number(runtime.ingress.fallback_enabled)===1?'已开启':'已关闭'"></span></div>
                        <div><span x-text="exposureTierLabel('intl_only')"></span>：<span class="font-mono" x-text="formatIngress(runtime.ingress.intl_only_host, runtime.ingress.intl_only_port)"></span></div>
                        <div><span x-text="exposureTierLabel('public_intl')"></span>：<span class="font-mono" x-text="formatIngress(runtime.ingress.public_intl_host, runtime.ingress.public_intl_port)"></span></div>
                        <div><span x-text="exposureTierLabel('domestic_limited')"></span>：<span class="font-mono" x-text="formatIngress(runtime.ingress.domestic_limited_host, runtime.ingress.domestic_limited_port)"></span></div>
                        <div><span x-text="exposureTierLabel('domestic_sensitive')"></span>：<span class="font-mono" x-text="formatIngress(runtime.ingress.domestic_sensitive_host, runtime.ingress.domestic_sensitive_port)"></span></div>
                        <div>清单版本号：<span class="font-bold" x-text="runtime.ingress.manifest_generation"></span></div>
                        <div>最后更新：<span x-text="runtime.ingress.updated_at || '暂无记录'"></span></div>
                    </div>
                </div>
                <div class="card">
                    <div class="section-title">设备活跃写入 · 5 分钟</div>
                    <div class="grid grid-cols-3 gap-3 text-sm">
                        <div>写库：<span class="font-bold" x-text="runtime.device_touch.written_5m"></span></div>
                        <div>跳过：<span class="font-bold" x-text="runtime.device_touch.skipped_5m"></span></div>
                        <div>跳过率：<span class="font-bold" x-text="runtime.device_touch.skip_rate_5m + '%'"></span></div>
                    </div>
                </div>
                <div class="card">
                    <div class="section-title">遥测队列</div>
                    <div class="grid grid-cols-2 gap-3 text-sm">
                        <div>队列：<span class="font-mono" x-text="runtime.telemetry_queue.queue"></span></div>
                        <div>已处理事件（1 分钟）：<span class="font-bold" x-text="runtime.telemetry_queue.processed_events_1m"></span></div>
                        <div>失败批次（1 小时）：<span class="font-bold" x-text="runtime.telemetry_queue.failed_batches_1h"></span></div>
                        <div>平均延迟：<span class="font-bold" x-text="runtime.telemetry_queue.avg_delay_ms_5m + ' ms'"></span></div>
                        <div class="col-span-2">最后处理：<span x-text="runtime.telemetry_queue.last_processed_at || '暂无'"></span></div>
                    </div>
                </div>
            </div>
            <div class="card mt-4">
                <div class="section-title">最近10分钟趋势</div>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead><tr class="text-left text-gray-500 border-b"><th class="pb-2">分钟</th><th class="pb-2">清单请求</th><th class="pb-2">事件入队</th><th class="pb-2">已处理事件</th><th class="pb-2">失败批次</th></tr></thead>
                        <tbody>
                            <template x-for="(m, idx) in runtime.series.minutes" :key="m">
                                <tr class="border-b border-gray-50"><td class="py-2" x-text="m"></td><td x-text="runtime.series.manifest_requests[idx]"></td><td x-text="runtime.series.telemetry_enqueued[idx]"></td><td x-text="runtime.series.telemetry_processed[idx]"></td><td x-text="runtime.series.telemetry_failed[idx]"></td></tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>


        <fieldset class="settings" x-show="isSettings && loaded" :disabled="!loaded || !partialSave || saving">
            <div class="card" x-show="tab==='environment'">
                <div class="section-title">蜂窝网络直通</div>
                <p class="text-sm text-gray-600 mb-4">开启后，未封禁的蜂窝设备在行为评级时跳过常规条件，计 100 分，记录为所选入口层级。节点清单仍受网络环境的层级范围限制。</p>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <label class="label">直通模式
                        <select class="input-field" x-model.number="cfg.cellular_bypass.enabled">
                            <option value="0">关闭 · 正常评级</option><option value="1">开启 · 跳过常规条件</option>
                        </select>
                    </label>
                    <label class="label">直通设备入口层级
                        <select class="input-field" x-model="cfg.cellular_bypass.bypass_tier">
                            <template x-for="o in tierOptions"><option :value="o.value" x-text="exposureTierShort(o.value)+' · '+o.label"></option></template>
                        </select>
                    </label>
                </div>
            </div>
        <!-- ========== 环境信任分层 ========== -->
        <div x-show="tab==='environment'" class="mt-6">
            <div class="card">
                <h2 class="section-title">节点清单的自动分层范围</h2>
                <p class="text-sm text-gray-600 mb-4">默认层是起点，最高层是上限。设备冷却时使用默认层。管理员单独指定的层级可以超出这个范围。</p>
                <fieldset class="border-t pt-2 mb-4 min-w-0">
                    <legend class="text-sm font-semibold pr-2">桌面设备</legend>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <label class="block min-w-0">
                            <span class="label">默认层</span>
                            <select class="input-field" x-model="cfg.environment.desktop_default_tier" required>
                                <template x-for="o in tierOptions" :key="o.value"><option :value="o.value" x-text="exposureTierShort(o.value)+' · '+o.label"></option></template>
                            </select>
                        </label>
                        <label class="block min-w-0">
                            <span class="label">最高层</span>
                            <select class="input-field" x-model="cfg.environment.desktop_max_tier" required>
                                <template x-for="o in tierOptions" :key="o.value"><option :value="o.value" x-text="exposureTierShort(o.value)+' · '+o.label"></option></template>
                            </select>
                        </label>
                    </div>
                    <p x-show="exposureTierShort(cfg.environment.desktop_default_tier) > exposureTierShort(cfg.environment.desktop_max_tier)" class="text-sm text-yellow-800 bg-yellow-50 rounded-lg px-3 py-2 mt-3" role="status">默认层高于最高层，请调整后再保存。</p>
                </fieldset>
                <fieldset class="border-t pt-2 mb-4 min-w-0">
                    <legend class="text-sm font-semibold pr-2">Android · 非蜂窝网络</legend>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <label class="block min-w-0">
                            <span class="label">默认层</span>
                            <select class="input-field" x-model="cfg.environment.android_wifi_default_tier" required>
                                <template x-for="o in tierOptions" :key="o.value"><option :value="o.value" x-text="exposureTierShort(o.value)+' · '+o.label"></option></template>
                            </select>
                        </label>
                        <label class="block min-w-0">
                            <span class="label">最高层</span>
                            <select class="input-field" x-model="cfg.environment.android_wifi_max_tier" required>
                                <template x-for="o in tierOptions" :key="o.value"><option :value="o.value" x-text="exposureTierShort(o.value)+' · '+o.label"></option></template>
                            </select>
                        </label>
                    </div>
                    <p x-show="exposureTierShort(cfg.environment.android_wifi_default_tier) > exposureTierShort(cfg.environment.android_wifi_max_tier)" class="text-sm text-yellow-800 bg-yellow-50 rounded-lg px-3 py-2 mt-3" role="status">默认层高于最高层，请调整后再保存。</p>
                </fieldset>
                <fieldset class="border-t pt-2 mb-4 min-w-0">
                    <legend class="text-sm font-semibold pr-2">iOS · 非蜂窝网络</legend>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <label class="block min-w-0">
                            <span class="label">默认层</span>
                            <select class="input-field" x-model="cfg.environment.ios_wifi_default_tier" required>
                                <template x-for="o in tierOptions" :key="o.value"><option :value="o.value" x-text="exposureTierShort(o.value)+' · '+o.label"></option></template>
                            </select>
                        </label>
                        <label class="block min-w-0">
                            <span class="label">最高层</span>
                            <select class="input-field" x-model="cfg.environment.ios_wifi_max_tier" required>
                                <template x-for="o in tierOptions" :key="o.value"><option :value="o.value" x-text="exposureTierShort(o.value)+' · '+o.label"></option></template>
                            </select>
                        </label>
                    </div>
                    <p x-show="exposureTierShort(cfg.environment.ios_wifi_default_tier) > exposureTierShort(cfg.environment.ios_wifi_max_tier)" class="text-sm text-yellow-800 bg-yellow-50 rounded-lg px-3 py-2 mt-3" role="status">默认层高于最高层，请调整后再保存。</p>
                </fieldset>
                <fieldset class="border-t pt-2 mb-4 min-w-0">
                    <legend class="text-sm font-semibold pr-2">手机 · 蜂窝网络</legend>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <label class="block min-w-0">
                            <span class="label">默认层</span>
                            <select class="input-field" x-model="cfg.environment.mobile_cellular_default_tier" required>
                                <template x-for="o in tierOptions" :key="o.value"><option :value="o.value" x-text="exposureTierShort(o.value)+' · '+o.label"></option></template>
                            </select>
                        </label>
                        <label class="block min-w-0">
                            <span class="label">最高层</span>
                            <select class="input-field" x-model="cfg.environment.mobile_cellular_max_tier" required>
                                <template x-for="o in tierOptions" :key="o.value"><option :value="o.value" x-text="exposureTierShort(o.value)+' · '+o.label"></option></template>
                            </select>
                        </label>
                    </div>
                    <p x-show="exposureTierShort(cfg.environment.mobile_cellular_default_tier) > exposureTierShort(cfg.environment.mobile_cellular_max_tier)" class="text-sm text-yellow-800 bg-yellow-50 rounded-lg px-3 py-2 mt-3" role="status">默认层高于最高层，请调整后再保存。</p>
                </fieldset>
                <p class="hint">这里设置的是 App 节点清单。Clash 配置的入口映射使用设备记录的层级，优先采用管理员指定的层级。</p>
                <details class="mt-3">
                    <summary class="cursor-pointer text-sm font-medium">清单如何根据评分自动分层？</summary>
                    <p class="text-sm text-gray-600 mt-2">系统从高到低取第一个符合条件的入口层级，再按当前环境的范围调整。</p>
                    <ul class="text-sm text-gray-600 mt-2">
                        <li>L4 · 行为分至少 80，且设备为<span x-text="trustLevelLabel('trusted')"></span></li>
                        <li>L3 · 行为分至少 50，且设备为<span x-text="trustLevelLabel('basic')"></span></li>
                        <li>L2 · 行为分至少 30</li>
                        <li>L1 · 其余设备</li>
                    </ul>
                </details>
            </div>
        </div>

        <!-- ========== 升级阈值 ========== -->
        <div x-show="tab==='upgrade'" class="mt-6">
            <div class="card">
                <h2 class="section-title">评分数据</h2>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <label class="block min-w-0">
                        <span class="label">使用哪些记录</span>
                        <select class="input-field" x-model="cfg.evaluation.data_scope" required>
                            <option value="recent_device">当前设备 · 分层回看</option>
                            <option value="device_history">当前设备 · 统一回看</option>
                            <option value="account_history">账号下所有设备 · 统一回看</option>
                        </select>
                    </label>
                    <label class="block min-w-0">
                        <span class="label">统一回看天数</span>
                        <input type="number" class="input-field" x-model.number="cfg.evaluation.history_max_scan_days" min="0" max="3650" required :disabled="cfg.evaluation.data_scope === 'recent_device'">
                    </label>
                </div>
                <p class="hint mt-3" x-show="cfg.evaluation.data_scope !== 'recent_device'">统一回看从 <strong x-text="Math.max(Number(cfg.evaluation.history_max_scan_days) || 90, cfg.fast_check.window_days, cfg.upgrade_public_intl.window_days, cfg.upgrade_domestic_limited.window_days, cfg.upgrade_domestic_sensitive.window_days)"></strong> 天前算起。填 0 按 90 天计算，范围至少覆盖最长的分层和快速检查窗口。</p>
                <p class="hint mt-3" x-show="cfg.evaluation.data_scope === 'recent_device'">各层和快速检查分别按下方填写的天数回看，包含今天和起始日。</p>
                <p x-show="cfg.evaluation.data_scope === 'account_history'" class="text-sm text-yellow-800 bg-yellow-50 rounded-lg px-3 py-2 mt-3" role="status">同一账号下的设备会共享行为记录，可能互相影响评级。</p>
            </div>
            <div class="card">
                <h2 class="section-title">快速检查</h2>
                <p class="text-sm text-gray-600 mb-4">有活跃记录时，若站点数不足，且流量或会话数中至少一项已开启并低于下限，设备层级记为 L1。信任分仍正常计算。</p>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <label class="block min-w-0">
                        <span class="label">快速检查</span>
                        <select class="input-field" x-model.number="cfg.fast_check.enabled" required>
                            <option value="1">开启</option>
                            <option value="0">关闭</option>
                        </select>
                    </label>
                    <label class="block min-w-0">
                        <span class="label">单独回看天数</span>
                        <input type="number" class="input-field" x-model.number="cfg.fast_check.window_days" min="1" max="30" required :disabled="!Number(cfg.fast_check.enabled) || cfg.evaluation.data_scope !== 'recent_device'">
                    </label>
                </div>
                <p x-show="ineffectiveFastCheck(cfg.fast_check)" class="text-sm text-yellow-800 bg-yellow-50 rounded-lg px-3 py-2 mt-3" role="status">当前组合不会触发。需要开启站点检查，再开启流量或会话检查，并设置大于 0 的下限。</p>
                <div x-show="Number(cfg.fast_check.enabled)" class="mt-4">
                    <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
                        <div class="space-y-3">
                            <label class="block min-w-0">
                                <span class="label">站点检查</span>
                                <select class="input-field" x-model.number="cfg.fast_check.check_destinations" required :disabled="!Number(cfg.fast_check.enabled)">
                                    <option value="1">开启</option>
                                    <option value="0">关闭</option>
                                </select>
                            </label>
                            <label class="block min-w-0">
                                <span class="label">站点数峰值下限</span>
                                <input type="number" class="input-field" x-model.number="cfg.fast_check.distinct_destinations" min="0" max="100000" required :disabled="!Number(cfg.fast_check.enabled) || !Number(cfg.fast_check.check_destinations)">
                            </label>
                        </div>
                        <div class="space-y-3">
                            <label class="block min-w-0">
                                <span class="label">流量检查</span>
                                <select class="input-field" x-model.number="cfg.fast_check.check_traffic" required :disabled="!Number(cfg.fast_check.enabled)">
                                    <option value="1">开启</option>
                                    <option value="0">关闭</option>
                                </select>
                            </label>
                            <label class="block min-w-0">
                                <span class="label">有效流量下限（MiB）</span>
                                <input type="number" class="input-field" x-model.number="cfg.fast_check.effective_bytes_mb" min="0" max="1048576" required :disabled="!Number(cfg.fast_check.enabled) || !Number(cfg.fast_check.check_traffic)">
                            </label>
                        </div>
                        <div class="space-y-3">
                            <label class="block min-w-0">
                                <span class="label">会话检查</span>
                                <select class="input-field" x-model.number="cfg.fast_check.check_sessions" required :disabled="!Number(cfg.fast_check.enabled)">
                                    <option value="1">开启</option>
                                    <option value="0">关闭</option>
                                </select>
                            </label>
                            <label class="block min-w-0">
                                <span class="label">稳定会话下限（次）</span>
                                <input type="number" class="input-field" x-model.number="cfg.fast_check.stable_sessions" min="0" max="100000" required :disabled="!Number(cfg.fast_check.enabled) || !Number(cfg.fast_check.check_sessions)">
                            </label>
                        </div>
                    </div>
                </div>
            </div>
            <div class="card">
                <h2 class="section-title">设备层级判定</h2>
                <p class="text-sm text-gray-600 mb-4">按 L4、L3、L2 的顺序检查，取第一个达标层级，均未达标则记为 L1。该结果用于 Clash 配置的入口映射。App 节点清单另按信任分、信任等级和网络环境分层。</p>
                <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
                    <fieldset class="min-w-0 rounded-lg border border-gray-200 px-3 pb-3 pt-2 space-y-3">
                        <legend class="tier-badge tier-public">L2 · 国际＋公共</legend>
                        <p class="text-sm font-medium">五项中达到指定项数</p>
                        <label class="block min-w-0">
                            <span class="label">单独回看天数</span>
                            <input type="number" class="input-field" x-model.number="cfg.upgrade_public_intl.window_days" min="1" max="30" required :disabled="cfg.evaluation.data_scope !== 'recent_device'">
                        </label>
                        <label class="block min-w-0">
                            <span class="label">活跃天数下限</span>
                            <input type="number" class="input-field" x-model.number="cfg.upgrade_public_intl.active_days" min="0" max="30" required>
                        </label>
                        <label class="block min-w-0">
                            <span class="label">稳定会话下限（次）</span>
                            <input type="number" class="input-field" x-model.number="cfg.upgrade_public_intl.stable_sessions" min="0" max="100000" required>
                        </label>
                        <label class="block min-w-0">
                            <span class="label">稳定连接下限（分钟）</span>
                            <input type="number" class="input-field" x-model.number="cfg.upgrade_public_intl.stable_connected_minutes" min="0" max="1000000" required>
                        </label>
                        <label class="block min-w-0">
                            <span class="label">有效流量下限（MiB）</span>
                            <input type="number" class="input-field" x-model.number="cfg.upgrade_public_intl.effective_bytes_mb" min="0" max="1048576" required>
                        </label>
                        <label class="block min-w-0">
                            <span class="label">站点数峰值下限</span>
                            <input type="number" class="input-field" x-model.number="cfg.upgrade_public_intl.distinct_destinations" min="0" max="100000" required>
                        </label>
                        <label class="block min-w-0">
                            <span class="label">至少需要达标几项（1–5）</span>
                            <input type="number" class="input-field" x-model.number="cfg.upgrade_public_intl.min_conditions" min="1" max="5" required>
                        </label>
                    </fieldset>
                    <fieldset class="min-w-0 rounded-lg border border-gray-200 px-3 pb-3 pt-2 space-y-3">
                        <legend class="tier-badge tier-limited">L3 · 有限国内</legend>
                        <p class="text-sm font-medium">五项与两项比率均达标</p>
                        <label class="block min-w-0">
                            <span class="label">单独回看天数</span>
                            <input type="number" class="input-field" x-model.number="cfg.upgrade_domestic_limited.window_days" min="1" max="30" required :disabled="cfg.evaluation.data_scope !== 'recent_device'">
                        </label>
                        <label class="block min-w-0">
                            <span class="label">活跃天数下限</span>
                            <input type="number" class="input-field" x-model.number="cfg.upgrade_domestic_limited.active_days" min="0" max="30" required>
                        </label>
                        <label class="block min-w-0">
                            <span class="label">稳定会话下限（次）</span>
                            <input type="number" class="input-field" x-model.number="cfg.upgrade_domestic_limited.stable_sessions" min="0" max="100000" required>
                        </label>
                        <label class="block min-w-0">
                            <span class="label">稳定连接下限（分钟）</span>
                            <input type="number" class="input-field" x-model.number="cfg.upgrade_domestic_limited.stable_connected_minutes" min="0" max="1000000" required>
                        </label>
                        <label class="block min-w-0">
                            <span class="label">有效流量下限（MiB）</span>
                            <input type="number" class="input-field" x-model.number="cfg.upgrade_domestic_limited.effective_bytes_mb" min="0" max="1048576" required>
                        </label>
                        <label class="block min-w-0">
                            <span class="label">站点数峰值下限</span>
                            <input type="number" class="input-field" x-model.number="cfg.upgrade_domestic_limited.distinct_destinations" min="0" max="100000" required>
                        </label>
                        <label class="block min-w-0">
                            <span class="label">探测无连接比率上限（0–1）</span>
                            <input type="number" class="input-field" x-model.number="cfg.upgrade_domestic_limited.probe_without_connect_ratio_max" min="0" max="1" step="any" required>
                        </label>
                        <label class="block min-w-0">
                            <span class="label">流量突发比率上限（0–1）</span>
                            <input type="number" class="input-field" x-model.number="cfg.upgrade_domestic_limited.burstiness_ratio_max" min="0" max="1" step="any" required>
                        </label>
                    </fieldset>
                    <fieldset class="min-w-0 rounded-lg border border-gray-200 px-3 pb-3 pt-2 space-y-3">
                        <legend class="tier-badge tier-sensitive">L4 · 高敏感国内</legend>
                        <p class="text-sm font-medium">五项全部达标</p>
                        <label class="block min-w-0">
                            <span class="label">单独回看天数</span>
                            <input type="number" class="input-field" x-model.number="cfg.upgrade_domestic_sensitive.window_days" min="1" max="30" required :disabled="cfg.evaluation.data_scope !== 'recent_device'">
                        </label>
                        <label class="block min-w-0">
                            <span class="label">活跃天数下限</span>
                            <input type="number" class="input-field" x-model.number="cfg.upgrade_domestic_sensitive.active_days" min="0" max="30" required>
                        </label>
                        <label class="block min-w-0">
                            <span class="label">稳定会话下限（次）</span>
                            <input type="number" class="input-field" x-model.number="cfg.upgrade_domestic_sensitive.stable_sessions" min="0" max="100000" required>
                        </label>
                        <label class="block min-w-0">
                            <span class="label">稳定连接下限（分钟）</span>
                            <input type="number" class="input-field" x-model.number="cfg.upgrade_domestic_sensitive.stable_connected_minutes" min="0" max="1000000" required>
                        </label>
                        <label class="block min-w-0">
                            <span class="label">有效流量下限（MiB）</span>
                            <input type="number" class="input-field" x-model.number="cfg.upgrade_domestic_sensitive.effective_bytes_mb" min="0" max="1048576" required>
                        </label>
                        <label class="block min-w-0">
                            <span class="label">站点数峰值下限</span>
                            <input type="number" class="input-field" x-model.number="cfg.upgrade_domestic_sensitive.distinct_destinations" min="0" max="100000" required>
                        </label>
                    </fieldset>
                </div>
                <p class="hint mt-3">站点数取各设备每日记录中的最大值。下限填 0 视为该项达标。两项比率取每日记录的平均值，超限还可能扣分。</p>
                <p class="text-sm text-gray-600 border-t mt-4 pt-3"><strong>暂未生效</strong>　L4 未校验蜂窝网络、设备完整性或连续无高风险行为的天数。</p>
            </div>
        </div>

        <!-- ========== 降级策略 ========== -->
        <div x-show="tab==='downgrade'" class="mt-6">
            <div class="card">
                <h2 class="section-title">不活跃设备降级</h2>
                <p class="text-sm text-gray-600 mb-4">服务端计划每天 03:00 检查一次。超过天数的设备每次降一级，直到 L1。需启用站点的定时任务。</p>
                <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
                    <label class="block min-w-0">
                        <span class="label">自动降级</span>
                        <select class="input-field" x-model.number="cfg.downgrade.auto_downgrade_enabled" required>
                            <option value="1">开启</option>
                            <option value="0">关闭</option>
                        </select>
                    </label>
                    <label class="block min-w-0">
                        <span class="label">不活跃天数</span>
                        <input type="number" class="input-field" x-model.number="cfg.downgrade.inactive_days_threshold" min="1" max="365" required :disabled="!Number(cfg.downgrade.auto_downgrade_enabled)">
                    </label>
                    <label class="block min-w-0">
                        <span class="label">冷却时长（小时）</span>
                        <input type="number" class="input-field" x-model.number="cfg.downgrade.cooldown_hours" min="1" max="8760" required>
                    </label>
                </div>
                <p class="hint">自动降级和手动解除封禁都会进入冷却期，期间节点清单使用当前环境的默认层。</p>
                <p class="text-sm text-gray-600 border-t mt-4 pt-3"><strong>暂未生效</strong>　签名校验失败不会按累计次数自动降级。</p>
            </div>
            <div class="card">
                <h2 class="section-title">异常测速处理</h2>
                <p class="text-sm text-gray-600 mb-4">独立于自动降级开关。只统计本设备复核后、最多近 14 天内的记录，并剔除有实际连接证据的测速。</p>
                <!-- Keep the input and following hint byte-compatible with scripts/brand-upgrade/merge.php. -->
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <label class="block min-w-0" x-init="$el.querySelector('input').step = 'any'; $el.querySelector('input').required = true">
                        <span class="label">纯探测会话占比上限（0–1）</span>
                        <input type="number" step="0.01" class="input-field" x-model.number="cfg.downgrade.probe_anomaly_threshold" min="0" max="1">
                        <p class="hint">同一设备累计至少 5 次纯探测，且占比超过此值时，信任分归零。系统不会自动拉黑设备。</p>
                    </label>
                </div>
            </div>
        </div>

        <!-- ========== 首开检测 ========== -->
        <div x-show="tab==='first_open'" class="mt-6">
            <div class="card">
                <h2 class="section-title">首次打开 App 时</h2>
                <p class="text-sm text-gray-600 mb-4">当 App 请求节点清单并标记为首次打开时，服务端会下发以下策略。实际执行取决于 App 版本。</p>
                @if (config('v2board.app_name') === '旧巷')
                <p class="notice">旧巷 Windows 1.3.6（构建 91）没有上报首次打开标记。该版本的测速也未使用这里下发的节点上限、检测窗口和手动检测权限。</p>
                @endif
                <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
                    <label class="block min-w-0">
                        <span class="label">自动检测节点上限（个）</span>
                        <input type="number" class="input-field" x-model.number="cfg.first_open.max_probe_nodes" min="0" max="1000" required>
                    </label>
                    <label class="block min-w-0">
                        <span class="label">检测窗口（秒）</span>
                        <input type="number" class="input-field" x-model.number="cfg.first_open.probe_window_seconds" min="0" max="86400" required>
                    </label>
                    <label class="block min-w-0">
                        <span class="label">手动检测全部可见节点</span>
                        <select class="input-field" x-model.number="cfg.first_open.allow_full_probe" required>
                            <option value="1">允许</option>
                            <option value="0">禁止</option>
                        </select>
                    </label>
                </div>
                <p class="hint">常规请求下发的自动检测上限为 6 个可见节点，手动全量检测权限为禁止。客户端需要支持这些限制才能生效。</p>
            </div>
            <div class="card">
                <h2 class="section-title">每次打开都适用</h2>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <label class="block min-w-0">
                        <span class="label">跨入口层检测</span>
                        <select class="input-field" x-model.number="cfg.first_open.allow_cross_ingress_probe" required>
                            <option value="1">允许</option>
                            <option value="0">禁止</option>
                        </select>
                    </label>
                </div>
                <p class="text-sm text-gray-600 border-t mt-4 pt-3"><strong>暂未生效</strong>　服务端未下发深度测速开关。</p>
            </div>
        </div>

        <!-- ========== 下发与验签 ========== -->
        <div x-show="tab==='provider'" class="mt-6">
            <div class="card">
                <h2 class="section-title">规则包授权</h2>
                <p class="text-sm text-gray-600 mb-4">App 从节点清单取得授权后拉取规则包。有效期和次数上限适用于新签发的授权。</p>
                <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
                    <label class="block min-w-0">
                        <span class="label">拉取方式</span>
                        <select class="input-field" x-model.number="cfg.provider.brokered_fetch_enabled" required>
                            <option value="1">授权拉取</option>
                            <option value="0" disabled>直接链接 · 暂不可用</option>
                        </select>
                    </label>
                    <label class="block min-w-0">
                        <span class="label">授权有效期（秒）</span>
                        <input type="number" class="input-field" x-model.number="cfg.provider.grant_ttl_seconds" min="30" max="86400" required>
                    </label>
                    <label class="block min-w-0">
                        <span class="label">每份授权可拉取次数</span>
                        <input type="number" class="input-field" x-model.number="cfg.provider.grant_max_fetch_count" min="1" max="100" required>
                    </label>
                </div>
                <p x-show="!Number(cfg.provider.brokered_fetch_enabled)" class="text-sm text-yellow-800 bg-yellow-50 rounded-lg px-3 py-2 mt-3" role="status">当前选择了直接链接，但节点清单未提供 URL。请切换为授权拉取。</p>
                <div class="mt-4">
                    <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
                        <label class="block min-w-0">
                            <span class="label">规则包编码</span>
                            <select class="input-field" x-model="cfg.provider.payload_encoding" required>
                                <option value="gzip+base64">Gzip 压缩＋Base64</option>
                                <option value="base64">Base64</option>
                                <option value="plain">原文</option>
                            </select>
                        </label>
                        <label class="block min-w-0">
                            <span class="label">授权复用窗口（秒）</span>
                            <input type="number" class="input-field" x-model.number="cfg.provider.grant_reuse_window_seconds" min="0" max="86400" required>
                        </label>
                        <label class="block min-w-0">
                            <span class="label">编码结果缓存（秒）</span>
                            <input type="number" class="input-field" x-model.number="cfg.provider.package_cache_ttl_seconds" min="0" max="86400" required>
                        </label>
                    </div>
                </div>
                <p class="hint">同一设备和层级可复用尚未过期、仍有余量的授权。复用窗口和缓存时长填 0 可分别关闭。</p>
            </div>
            <div class="card">
                <h2 class="section-title">设备请求验签</h2>
                <p class="text-sm text-gray-600 mb-4">强制验签会拦截缺少签名或签名无效的智能路由请求，设备注册除外。开启前请先确认旧版客户端兼容。</p>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <label class="block min-w-0">
                        <span class="label">强制验签</span>
                        <select class="input-field" x-model.number="cfg.provider.require_device_signature" required>
                            <option value="1">开启</option>
                            <option value="0">关闭</option>
                        </select>
                    </label>
                    <label class="block min-w-0">
                        <span class="label">只记录验签失败</span>
                        <select class="input-field" x-model.number="cfg.provider.signature_audit" required :disabled="Number(cfg.provider.require_device_signature)">
                            <option value="1">开启</option>
                            <option value="0">关闭</option>
                        </select>
                    </label>
                </div>
                <p class="hint">只记录模式仅在未强制验签时生效，只检查带签名的请求。失败写入服务端日志，不拦截。</p>
            </div>
        </div>

        <!-- ========== 注册限制 ========== -->
        <div x-show="tab==='device'" class="mt-6">
            <div class="card">
                <h2 class="section-title">同一账号的新设备注册频率</h2>
                <p class="text-sm text-gray-600 mb-4">在统计时段内，新建设备记录达到上限后，下一个新设备会被拒绝注册。已解绑但尚未删除的记录也计入。</p>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <label class="block min-w-0">
                        <span class="label">统计时段（小时）</span>
                        <input type="number" class="input-field" x-model.number="cfg.device.new_device_burst_window_hours" min="1" max="8760" required>
                    </label>
                    <label class="block min-w-0">
                        <span class="label">最多新增（台）</span>
                        <input type="number" class="input-field" x-model.number="cfg.device.new_device_burst_threshold" min="1" max="100" required>
                    </label>
                </div>
            </div>
            <div class="card">
                <h2 class="section-title">可绑定的设备总数</h2>
                <p class="text-sm text-gray-600 mb-4">设备总数使用账号的套餐额度，额度小于或等于 0 时不限数量。旧版全局设备数设置不生效。</p>
            </div>
        </div>

        <!-- ========== 请求安全 ========== -->
        <div x-show="tab==='security'" class="mt-6">
            <div class="card">
                <h2 class="section-title">防重放与限流</h2>
                <p class="text-sm text-gray-600 mb-4">请求时间与服务器时间的偏差须在容差内。限流按设备分别计算。</p>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <label class="block min-w-0">
                        <span class="label">一次性随机数保留时长（秒）</span>
                        <input type="number" class="input-field" x-model.number="cfg.security.nonce_ttl_seconds" min="30" max="86400" required>
                    </label>
                    <label class="block min-w-0">
                        <span class="label">时间戳容差（秒）</span>
                        <input type="number" class="input-field" x-model.number="cfg.security.timestamp_tolerance_seconds" min="10" max="3600" required>
                    </label>
                    <label class="block min-w-0">
                        <span class="label">节点清单（次 / 分钟）</span>
                        <input type="number" class="input-field" x-model.number="cfg.security.rate_limit_manifest_per_minute" min="1" max="10000" required>
                    </label>
                    <label class="block min-w-0">
                        <span class="label">规则包拉取（次 / 分钟）</span>
                        <input type="number" class="input-field" x-model.number="cfg.security.rate_limit_provider_per_minute" min="1" max="10000" required>
                    </label>
                </div>
                <p x-show="Number(cfg.security.nonce_ttl_seconds) <= 2 * Number(cfg.security.timestamp_tolerance_seconds)" class="text-sm text-yellow-800 bg-yellow-50 rounded-lg px-3 py-2 mt-3" role="status">建议保留时长大于时间戳容差的两倍，否则请求可能在有效期内被重复接受。</p>
                <p class="text-sm text-gray-600 border-t mt-4 pt-3"><strong>暂未生效</strong>　此处无法强制 HTTPS、更改 JWT 算法或限制遥测请求频率。防重放使用站点默认缓存。</p>
            </div>
            <div class="card">
                <h2 class="section-title">下发给 App 的证书指纹</h2>
                <p class="text-sm text-gray-600 mb-4">最多 20 个，格式为证书 DER 内容的 SHA-256 摘要，经 Base64 编码。换证书前先添加新指纹，过渡期间保留旧指纹。</p>
                <template x-for="(pin, idx) in (cfg.security.ssl_pins || [])" :key="idx">
                    <div class="flex items-center gap-2 mb-2">
                        <input type="text" class="input-field flex-1 min-w-0 font-mono" :aria-label="'证书指纹 ' + (idx + 1)" x-model.trim="cfg.security.ssl_pins[idx]" autocomplete="off" spellcheck="false" placeholder="粘贴 44 个字符的指纹" pattern="[A-Za-z0-9+\/]{42}[AEIMQUYcgkosw048]=" title="请输入 SHA-256 证书指纹的 Base64 值（44 个字符，以 = 结尾）" required>
                        <button type="button" class="text-red-600 text-sm flex-shrink-0" :aria-label="'移除证书指纹 ' + (idx + 1)" @click="cfg.security.ssl_pins.splice(idx, 1)">移除</button>
                    </div>
                </template>
                <p x-show="!cfg.security.ssl_pins?.length" class="text-sm text-gray-600 mb-3">指纹列表为空，服务端不会下发证书指纹。</p>
                <button type="button" class="btn-back" :disabled="cfg.security.ssl_pins?.length >= 20" @click="if (!cfg.security.ssl_pins) cfg.security.ssl_pins = []; cfg.security.ssl_pins.push('')">添加指纹</button>
                <details class="mt-4"><summary class="cursor-pointer text-sm text-gray-600">从本地证书计算指纹</summary><p class="hint">将 cert.pem 换成可信证书文件名，在终端中执行。</p><code class="block bg-gray-50 rounded p-2 text-xs break-all">openssl x509 -in cert.pem -outform DER | openssl dgst -sha256 -binary | openssl base64 -A</code></details>
            </div>
        </div>

        <!-- ========== 上报与缓存 ========== -->
        <div x-show="tab==='telemetry'" class="mt-6">
            <div class="card">
                <h2 class="section-title">批量事件上报</h2>
                <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
                    <label class="block min-w-0">
                        <span class="label">事件写入方式</span>
                        <select class="input-field" x-model.number="cfg.telemetry.queue_enabled" required>
                            <option value="1">队列处理</option>
                            <option value="0">同步处理</option>
                        </select>
                    </label>
                    <label class="block min-w-0">
                        <span class="label">每批最多接受（条）</span>
                        <input type="number" class="input-field" x-model.number="cfg.telemetry.batch_max_events" min="1" max="1000" required>
                    </label>
                    <label class="block min-w-0">
                        <span class="label">入队失败时同步处理上限（条）</span>
                        <input type="number" class="input-field" x-model.number="cfg.telemetry.sync_fallback_max_events" min="0" max="1000" required :disabled="!Number(cfg.telemetry.queue_enabled)">
                    </label>
                </div>
                <p class="hint">超出每批上限的部分会被拒收。入队失败时，如果有效事件数超过同步上限，整批丢弃。</p>
            </div>
            <div class="card">
                <h2 class="section-title">会话结束后的校验与评分</h2>
                <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
                    <label class="block min-w-0">
                        <span class="label">评分处理方式</span>
                        <select class="input-field" x-model.number="cfg.telemetry.session_async_enabled" required>
                            <option value="1">队列处理</option>
                            <option value="0">同步处理</option>
                        </select>
                    </label>
                    <label class="block min-w-0">
                        <span class="label">对照服务端流量</span>
                        <select class="input-field" x-model.number="cfg.telemetry.cross_validate_with_server" required>
                            <option value="1">开启</option>
                            <option value="0">关闭</option>
                        </select>
                    </label>
                    <label class="block min-w-0">
                        <span class="label">累计超报阈值（0–1）</span>
                        <input type="number" class="input-field" x-model.number="cfg.telemetry.suspicious_deviation_threshold" min="0" max="1" step="any" required :disabled="!Number(cfg.telemetry.cross_validate_with_server)">
                    </label>
                </div>
                <p class="hint">按账号合计各设备已结束的会话，与同期节点记录的原始流量比较。跨日连接按覆盖的自然日合计。填 0.5 表示累计上报高出节点记录 50% 以上才预警。少报不触发。</p>
                <p class="hint">当天超限会在最后一天结束 1 小时后由定时任务复核。节点统计不足时不作异常判断。告警记在审计日志，同一账号、同一时段只提醒一次，不自动封禁设备。</p>
                <p class="text-sm text-gray-600 border-t mt-4 pt-3"><strong>暂未生效</strong>　服务端可接收会话结束上报，无法强制 App 上报。</p>
            </div>
            <div class="card">
                <h2 class="section-title">缓存与写入频率</h2>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <label class="block min-w-0">
                        <span class="label">节点清单服务端缓存</span>
                        <select class="input-field" x-model.number="cfg.performance.manifest_cache_enabled" required>
                            <option value="1">开启</option>
                            <option value="0">关闭</option>
                        </select>
                    </label>
                    <label class="block min-w-0">
                        <span class="label">清单有效期（秒）</span>
                        <input type="number" class="input-field" x-model.number="cfg.performance.manifest_ttl_seconds" min="1" max="86400" required>
                    </label>
                    <label class="block min-w-0">
                        <span class="label">减少设备活跃记录写入</span>
                        <select class="input-field" x-model.number="cfg.performance.device_touch_throttle_enabled" required>
                            <option value="1">开启</option>
                            <option value="0">关闭</option>
                        </select>
                    </label>
                    <label class="block min-w-0">
                        <span class="label">重复写入间隔（秒）</span>
                        <input type="number" class="input-field" x-model.number="cfg.performance.device_touch_ttl_seconds" min="1" max="86400" required :disabled="!Number(cfg.performance.device_touch_throttle_enabled)">
                    </label>
                </div>
                <p class="hint">关闭服务端缓存后，清单有效期仍会下发给 App。减少写入仅作用于节点清单请求。</p>
            </div>
        </div>


        </fieldset>
        <div class="save-panel" x-show="isSettings && loaded">
            <div class="text-red-700 text-sm mb-2" role="alert" x-show="saveErrors[tab]" x-text="saveErrors[tab]"></div>
            <div class="save-actions">
                <span :class="dirty(tab) && 'unsaved'" x-text="saving?'正在提交并核对…':dirty(tab)?'本页有未保存的更改':'本页没有改动'"></span>
                <button class="btn-back" x-show="dirty(tab)" :disabled="saving" @click="resetPage()">撤销更改</button>
                <button class="btn-primary" :disabled="!partialSave || reads.config?.loading || !dirty(tab) || saving" @click="savePage()">保存本页</button>
            </div>
        </div>

        <!-- ========== 设备管理 ========== -->
        <fieldset x-show="tab==='devices'" :disabled="deviceBusy" class="mt-6 min-w-0" style="overflow-wrap:anywhere">
            <div class="card">
                <div class="grid grid-cols-1 md:grid-cols-4 gap-3 items-end">
                    <label class="md:col-span-2"><span class="label">查找账号或设备</span>
                        <input type="search" class="input-field" placeholder="邮箱、用户 ID、设备 ID 或 IP" x-model="deviceSearch" @keyup.enter="devicePage=1;loadDevices()">
                    </label>
                    <label><span class="label">入口层级</span>
                        <select class="input-field" x-model="deviceFilterTier" @change="devicePage=1;loadDevices()">
                            <option value="">全部入口层级</option>
                            <template x-for="o in tierOptions"><option :value="o.value" x-text="o.label"></option></template>
                        </select>
                    </label>
                    <label><span class="label">设备信任</span>
                        <select class="input-field" x-model="deviceFilterTrust" @change="devicePage=1;loadDevices()">
                            <option value="">全部信任等级</option>
                            <option value="blacklisted">封禁</option>
                            <option value="untrusted">L1 · 未信任</option>
                            <option value="observe">L2 · 观察中</option>
                            <option value="basic">L3 · 基础信任</option>
                            <option value="trusted">L4 · 已信任</option>
                        </select>
                    </label>
                </div>
                <div class="flex flex-wrap items-center gap-3 mt-3">
                    <button class="btn-primary" @click="devicePage=1;loadDevices()">搜索</button>
                    <button class="btn-back" @click="resetDeviceFilter()">重置</button>
                    <label class="flex items-center gap-2 text-sm cursor-pointer">
                        <input type="checkbox" x-model="deviceShowUnbound"> 显示已解绑设备
                    </label>
                </div>
                <p class="hint mt-2">查找只有登录记录的设备，请清空层级筛选后搜索账号、设备 ID 或 IP。</p>
                <details class="border-t mt-4 pt-3 text-sm">
                    <summary class="cursor-pointer text-gray-600">跨账号批量清理</summary>
                    <p class="text-xs text-red-700 my-3">对所有账号生效，不受搜索与筛选限制。先预览数量，确认后永久删除。封禁中的设备会保留。清理已解绑设备时跳过绑定状态冲突的记录，按天数清理时跳过活跃时间未知的记录。</p>
                    <div class="flex flex-wrap gap-2">
                        <button class="btn-back" @click="bulkPurgeAllUnbound()">清理已解绑设备</button>
                        <button class="btn-back" @click="bulkPurgeInactive()">按未活跃天数清理</button>
                    </div>
                </details>
                <p class="mt-2 text-sm" x-show="deviceBusy" role="status">正在处理设备操作…</p>
            </div>
            <div class="card">
                <p class="py-4 text-sm text-gray-500" x-show="operationReads.device.busy" role="status">正在读取账号设备…</p>
                <div class="py-3 text-sm text-red-700" x-show="operationReads.device.error" role="alert">
                    <span x-text="'账号设备读取失败 · ' + operationReads.device.error"></span>
                    <button class="btn-back" @click="loadDevices()">重试</button>
                </div>
                <div x-show="operationReads.device.ready">
                    <div class="flex flex-wrap items-center gap-3 mb-3">
                        <strong class="mr-auto text-sm">共 <span x-text="deviceTotal"></span> 个账号</strong>
                        <button class="btn-back" @click="expandAllAccounts()" :disabled="!deviceList.length">展开本页</button>
                        <button class="btn-back" @click="collapseAllAccounts()" :disabled="!deviceList.length">收起本页</button>
                    </div>
                    <p class="hint mb-3" x-show="deviceList.length">按账号分组，展开可查看同账号下的其他设备。符合设备 ID、IP 或层级筛选的已解绑设备也会显示。</p>
                    <p class="text-center text-sm py-6 text-gray-500" x-show="!deviceList.length">没有找到账号，可重置条件后再试。</p>
                    <template x-for="account in deviceList" :key="account.user_id">
                        <div class="border border-gray-200 rounded-lg mb-3">
                            <button class="w-full flex items-center gap-3 text-left p-4 hover:bg-gray-50" @click="toggleAccount(account)" :aria-expanded="accountExpanded(account)">
                                <span class="text-lg text-blue-700" aria-hidden="true" x-text="accountExpanded(account)?'−':'+'"></span>
                                <span class="min-w-0 flex-1">
                                    <span class="flex flex-wrap gap-2 items-center">
                                        <strong class="text-sm" x-text="account.user_email || '邮箱未知'"></strong>
                                        <span class="text-xs text-gray-500" x-text="'#'+account.user_id"></span>
                                        <span x-show="account.total_device_count" class="tier-badge bg-gray-100" x-text="'已绑定 ' + account.active_device_count + ' / 共 ' + account.total_device_count"></span>
                                        <span x-show="account.ghost_device_count > 0" class="tier-badge bg-yellow-100 text-yellow-900" x-text="'仅有登录记录 · 占用 ' + account.ghost_device_count + ' 个名额'"></span>
                                        <span x-show="account.total_device_count" class="tier-badge" :class="trustBadgeClass(account.highest_risk_trust_level)" x-text="'最低信任 · ' + trustLevelLabel(account.highest_risk_trust_level)"></span>
                                        <span x-show="account.total_device_count" class="tier-badge bg-indigo-50 text-indigo-700" x-text="'最高入口 · ' + exposureTierLabel(account.highest_exposure_tier)"></span>
                                    </span>
                                    <span class="flex flex-wrap gap-x-5 gap-y-1 mt-2 text-xs text-gray-600">
                                        <span x-text="'最后活跃 ' + (account.last_active_at || '未知')"></span>
                                        <span class="font-mono" x-text="account.last_ip"></span>
                                        <span x-show="account.total_device_count" x-text="riskSummaryText(account)"></span>
                                        <span x-show="account.match_scope" x-text="account.match_scope==='device'?'命中 '+account.matched_device_ids.length+' 台设备':'账号命中'"></span>
                                    </span>
                                </span>
                            </button>
                            <div class="border-t bg-gray-50 p-3" x-show="accountExpanded(account)" x-cloak>
                                <p class="text-xs text-gray-500 mb-3">最近设备 <span class="font-mono" x-text="account.last_device_id || '未知'"></span></p>
                                <div x-show="account.ghost_device_count > 0" class="mb-3 rounded border border-yellow-200 bg-yellow-50 px-3 py-2">
                                    <div class="text-xs font-medium text-yellow-800">
                                        只有登录记录的设备（<span x-text="account.ghost_device_count"></span> 台）
                                    </div>
                                    <div class="mt-1 text-xs text-yellow-700">
                                        这些设备占用登录名额，尚无路由档案，无法逐台解绑。请先与用户核对是否仍在使用。
                                    </div>
                                    <template x-for="g in (account.ghost_devices || [])" :key="g.device_id">
                                        <div class="mt-1 text-xs text-yellow-900 flex flex-wrap gap-x-3">
                                            <span class="font-mono" x-text="g.device_id"></span>
                                            <span x-text="(g.device_name || '未上报') + ' / ' + (g.os_type || '-')"></span>
                                            <span class="font-mono" x-text="g.last_ip || '-'"></span>
                                            <span x-text="'最后活跃 ' + (g.last_active_at || '-')"></span>
                                        </div>
                                    </template>
                                </div>
                                <p x-show="account.total_device_count && !visibleDevices(account).length" class="text-sm mb-3 text-gray-600">没有可显示的设备，可勾选“显示已解绑设备”。</p>
                                <template x-for="d in visibleDevices(account)" :key="d.id">
                                    <div class="border rounded-lg p-3 mb-3 bg-white">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <strong class="text-sm" x-text="(d.platform || '未知平台') + ' · ' + (d.device_model || '未上报型号')"></strong>
                                            <span class="tier-badge" :class="deviceStatusClass(d.status)" x-text="d.status===1?'已绑定':deviceStatusLabel(d.status)"></span>
                                            <span class="tier-badge bg-yellow-100 text-yellow-900" x-show="d.matched">命中搜索</span>
                                            <span class="font-mono text-xs text-gray-500" x-text="d.device_id"></span>
                                        </div>
                                        <div class="mt-2 flex flex-wrap gap-2 items-center text-xs">
                                            <span class="tier-badge" :class="trustBadgeClass(d.trust_level)" x-text="trustLevelLabel(d.trust_level)"></span>
                                            <span class="tier-badge" :class="tierBadgeClass(d.exposure_tier)" x-text="exposureTierLabel(d.exposure_tier)"></span>
                                            <span x-text="'行为分 ' + (d.behavior_score ?? '未知')"></span>
                                            <span class="text-gray-600" x-text="'最后评估 ' + (d.last_evaluated_at || '未评估')"></span>
                                        </div>
                                        <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-gray-600">
                                            <span x-text="'系统 ' + (d.os_version || '未知') + ' · App ' + (d.app_version || '未知')"></span>
                                            <span x-text="environmentLabel(d.environment_class)"></span>
                                            <span x-text="networkLabel(d.last_network_type) + ' · ' + (d.last_ip || '未知 IP')"></span>
                                        </div>
                                        <div class="flex flex-wrap gap-x-4 text-sm mt-2">
                                            <button class="text-blue-700 py-1" @click="showDeviceDetail(d)">详情</button>
                                            <button class="text-blue-700 py-1" @click="showAdjustModal(d)">调级</button>
                                            <button class="text-red-700 py-1" x-show="d.status===1" @click="forceUnbindDevice(d)">解绑</button>
                                            <button class="text-red-700 py-1" x-show="d.status===0 && d.trust_level!=='blacklisted'" @click="purgeSingleDevice(d)">清理记录</button>
                                            <button class="text-red-700 py-1" x-show="d.trust_level!=='blacklisted'" @click="quickBlacklist(d)">拉黑</button>
                                            <button class="text-blue-700 py-1" x-show="d.trust_level==='blacklisted'" @click="quickUnblacklist(d)">解除封禁</button>
                                        </div>
                                    </div>
                                </template>
                                <details class="text-sm">
                                    <summary class="cursor-pointer text-gray-600">账号操作</summary>
                                    <div class="flex flex-wrap mt-2 gap-3">
                                        <button class="text-red-700 py-1" @click="resetAccountDevices(account)">重置该账号全部设备登录</button>
                                        <button class="text-red-700 py-1" @click="purgeAccountUnbound(account)">清理该账号已解绑记录</button>
                                    </div>
                                </details>
                            </div>
                        </div>
                    </template>
                    <div class="flex flex-wrap justify-end items-center mt-4 gap-2" x-show="deviceTotal>0">
                        <button class="btn-back" @click="devicePage--;loadDevices()" :disabled="devicePage<=1">上一页</button>
                        <span class="text-sm text-gray-500" x-text="devicePage+' / '+Math.ceil(deviceTotal/20)"></span>
                        <button class="btn-back" @click="devicePage++;loadDevices()" :disabled="devicePage*20>=deviceTotal">下一页</button>
                    </div>
                </div>
            </div>

            <!-- 调级弹窗 -->
            <div x-show="adjustModal" class="fixed inset-0 bg-black bg-opacity-30 flex items-center justify-center z-50" @click.self="if(!deviceBusy) adjustModal=false" @keydown.escape.window="if(!deviceBusy) adjustModal=false">
                <div role="dialog" aria-label="手动调整信任等级" class="bg-white rounded-lg p-5 w-full max-w-sm mx-3 shadow-xl overflow-y-auto" style="max-height:90vh">
                    <h3 class="text-lg font-bold mb-4">手动调整信任等级</h3>
                    <p class="text-sm text-gray-500 mb-3">设备 <span class="font-mono" x-text="adjustTarget.device_id"></span></p>
                    <p class="hint mb-3">保存后将手动指定该设备的入口层级。封禁期限为 30 天。</p>
                    <div class="space-y-3">
                        <div>
                            <label class="label">信任等级</label>
                            <select class="input-field" x-model="adjustForm.trust_level" @change="if (adjustForm.trust_level==='blacklisted') adjustForm.exposure_tier='intl_only'">
                                <option value="blacklisted">封禁</option>
                                <option value="untrusted">L1 · 未信任</option>
                                <option value="observe">L2 · 观察中</option>
                                <option value="basic">L3 · 基础信任</option>
                                <option value="trusted">L4 · 已信任</option>
                            </select>
                        </div>
                        <div>
                            <label class="label">入口层级</label>
                            <select class="input-field" x-model="adjustForm.exposure_tier" :disabled="adjustForm.trust_level==='blacklisted'">
                                <template x-for="o in tierOptions"><option :value="o.value" x-text="o.label"></option></template>
                            </select>
                        </div>
                        <div>
                            <label class="label">原因</label>
                            <input type="text" class="input-field" maxlength="200" x-model.trim="adjustForm.reason" placeholder="请填写调级原因">
                        </div>
                    </div>
                    <div class="flex justify-end gap-2 mt-4">
                        <button class="btn-back" @click="adjustModal=false">取消</button>
                        <button class="btn-primary" @click="submitAdjust()" :disabled="!adjustForm.reason">确认</button>
                    </div>
                </div>
            </div>

            <!-- 设备详情弹窗 -->
            <div x-show="detailModal" class="fixed inset-0 bg-black bg-opacity-30 flex items-start justify-center z-50 overflow-y-auto" @click.self="if(!deviceBusy) detailModal=false" @keydown.escape.window="if(!deviceBusy) detailModal=false" x-transition>
                <div role="dialog" aria-label="设备详情" class="bg-white rounded-lg shadow-xl min-w-0 w-full max-w-5xl mx-4 my-4">
                    <div class="sticky top-0 bg-white border-b px-4 py-3 flex items-center justify-between z-10 rounded-t-lg">
                        <h3 class="text-base font-bold">设备详情</h3>
                        <button class="text-gray-400 hover:text-gray-600 text-lg leading-none" aria-label="关闭设备详情" @click="detailModal=false">&times;</button>
                    </div>
                    <div class="p-4 space-y-3" x-show="detailData" style="font-size:13px">

                        <!-- 设备信息 + 信任状态 并排 -->
                        <div class="grid grid-cols-1 lg:grid-cols-2 gap-3">
                            <div class="bg-gray-50 rounded-lg p-3">
                                <div class="font-bold text-sm mb-2 text-gray-700">设备信息</div>
                                <div class="grid grid-cols-2 gap-x-4 gap-y-1 text-xs">
                                    <div class="text-gray-400">用户</div><div class="font-medium" x-text="detailData?.device?.user_email||'-'"></div>
                                    <div class="text-gray-400">设备ID</div><div class="font-mono" x-text="detailData?.device?.device_id||'-'"></div>
                                    <div class="text-gray-400">平台 / 型号</div><div x-text="(detailData?.device?.platform||'-')+' / '+(detailData?.device?.device_model||'未上报')"></div>
                                    <div class="text-gray-400">OS / APP</div><div x-text="(detailData?.device?.os_version||'未上报')+' / '+(detailData?.device?.app_version||'-')"></div>
                                    <div class="text-gray-400">环境分类</div><div x-text="environmentLabel(detailData?.device?.environment_class)"></div>
                                    <div class="text-gray-400">展示 IP</div><div class="font-mono" x-text="detailData?.device?.last_ip||'-'"></div>
                                    <div class="text-gray-400">客户端真实 IP</div><div class="font-mono" x-text="detailData?.device?.last_client_ip||'-'"></div>
                                    <div class="text-gray-400">请求来源 IP</div><div class="font-mono" x-text="detailData?.device?.last_request_ip||'-'"></div>
                                    <div class="text-gray-400">IP 来源</div><div x-text="ipSourceLabel(detailData?.device?.last_ip_source)"></div>
                                    <div class="text-gray-400">网络</div><div x-text="(({'wifi':'Wi-Fi','cellular':'蜂窝','ethernet':'有线'})[detailData?.device?.first_network_type]||'未知')+' → '+(({'wifi':'Wi-Fi','cellular':'蜂窝','ethernet':'有线'})[detailData?.device?.last_network_type]||'未知')"></div>
                                    <div class="text-gray-400">活跃时间</div><div x-text="(detailData?.device?.first_active_at||detailData?.device?.created_at||'-')+' ~ '+(detailData?.device?.last_active_at||'-')"></div>
                                </div>
                            </div>
                            <div class="bg-gray-50 rounded-lg p-3">
                                <div class="font-bold text-sm mb-2 text-gray-700">信任状态</div>
                                <div class="text-xs text-gray-500 mb-2" x-text="({'account_history':'当前按账号全量历史评估','device_history':'当前按该设备全量历史评估'})[detailData?.evaluation_scope]||'当前按判断窗口内当前设备近期动作评估'"></div>
                                <div class="flex items-center gap-4 mb-2">
                                    <div class="text-center">
                                        <div class="text-gray-400 text-xs">等级</div>
                                        <span class="tier-badge mt-1" :class="trustBadgeClass(detailData?.device?.trust_level)" x-text="trustLevelLabel(detailData?.device?.trust_level)"></span>
                                    </div>
                                    <div class="text-center">
                                        <div class="text-gray-400 text-xs">行为分</div>
                                        <div class="text-xl font-bold" :class="(detailData?.device?.behavior_score||0)>=80?'text-green-600':(detailData?.device?.behavior_score||0)>=50?'text-blue-600':(detailData?.device?.behavior_score||0)>=20?'text-yellow-600':'text-red-500'" x-text="detailData?.device?.behavior_score??0"></div>
                                    </div>
                                    <div class="text-center">
                                        <div class="text-gray-400 text-xs">入口层级</div>
                                        <span class="tier-badge mt-1" :class="{'tier-intl':detailData?.device?.exposure_tier==='intl_only','tier-public':detailData?.device?.exposure_tier==='public_intl','tier-limited':detailData?.device?.exposure_tier==='domestic_limited','tier-sensitive':detailData?.device?.exposure_tier==='domestic_sensitive'}" x-text="exposureTierLabel(detailData?.device?.exposure_tier)"></span>
                                    </div>
                                    <div class="text-center">
                                        <div class="text-gray-400 text-xs">冷却期</div>
                                        <div class="text-xs mt-1" x-text="detailData?.device?.is_in_cooldown?('至 '+detailData?.device?.cooldown_until):'无'"></div>
                                    </div>
                                </div>
                                <template x-if="detailData?.trust_profile">
                                    <div class="text-xs text-gray-500 border-t pt-2 space-y-0.5">
                                        <div x-show="detailData.trust_profile.last_upgrade_reason">升级: <span class="font-mono" x-text="detailData.trust_profile.last_upgrade_reason"></span></div>
                                        <div x-show="detailData.trust_profile.last_downgrade_reason">降级: <span class="font-mono" x-text="detailData.trust_profile.last_downgrade_reason"></span></div>
                                        <div>评估: <span x-text="detailData.trust_profile.last_evaluated_at||'从未'"></span></div>
                                    </div>
                                </template>
                                <template x-if="detailData?.fast_check_blocked">
                                    <div class="mt-2 px-2 py-1 bg-red-50 border border-red-200 rounded text-xs text-red-600">快速判断已拦截，入口层级被锁定为仅国际</div>
                                </template>
                            </div>
                        </div>

                        <!-- 升级条件对比 -->
                        <div class="bg-gray-50 rounded-lg p-3">
                            <div class="font-bold text-sm mb-2 text-gray-700">升级条件达成</div>
                            <div class="grid grid-cols-1 lg:grid-cols-3 gap-3">
                                <template x-for="(tier, tierKey) in (detailData?.upgrade_status||{})" :key="tierKey">
                                    <div class="bg-white rounded p-2 border">
                                        <div class="flex items-center gap-1 mb-1">
                                            <span class="tier-badge" :class="{'tier-public':tierKey==='public_intl','tier-limited':tierKey==='domestic_limited','tier-sensitive':tierKey==='domestic_sensitive'}" x-text="exposureTierLabel(tierKey)" style="font-size:11px"></span>
                                            <span class="text-xs" :class="tier.eligible?'text-green-600 font-bold':'text-gray-400'" x-text="tier.eligible?'✓ 达标':'✗ 未达标'"></span>
                                            <template x-if="tier.min_conditions"><span class="text-xs text-gray-400" x-text="tier.met_count+'/'+tier.min_conditions"></span></template>
                                        </div>
                                        <table class="w-full text-xs">
                                            <tbody>
                                                <template x-for="c in tier.conditions" :key="c.name">
                                                    <tr>
                                                        <td class="py-0.5 pr-1 text-gray-500" x-text="c.label"></td>
                                                        <td class="py-0.5 text-right font-mono" :class="c.met?'text-green-600':'text-red-500'" x-text="c.current+' / '+c.required"></td>
                                                        <td class="py-0.5 pl-1 w-4" x-text="c.met?'✓':'✗'" :class="c.met?'text-green-600':'text-red-500'"></td>
                                                    </tr>
                                                </template>
                                            </tbody>
                                        </table>
                                    </div>
                                </template>
                            </div>
                        </div>

                        <!-- 行为日聚合 + 最近会话 -->
                        <div class="grid grid-cols-1 lg:grid-cols-2 gap-3">
                            <div class="bg-gray-50 rounded-lg p-3">
                                <div class="font-bold text-sm mb-2 text-gray-700">行为日聚合 (14天)</div>
                                <div class="overflow-x-auto" style="max-height:240px;overflow-y:auto">
                                    <table class="w-full text-xs">
                                        <thead class="sticky top-0 bg-gray-50"><tr class="text-gray-400 border-b">
                                            <th class="pb-1 pr-1 text-left">日期</th><th class="pb-1 pr-1 text-center">活跃</th><th class="pb-1 pr-1 text-right">会话</th>
                                            <th class="pb-1 pr-1 text-right">时长(分)</th><th class="pb-1 pr-1 text-right">↓MB</th><th class="pb-1 pr-1 text-right">↑MB</th>
                                            <th class="pb-1 text-right">站点</th>
                                        </tr></thead>
                                        <tbody>
                                            <template x-for="a in (detailData?.behavior_daily||[])" :key="a.date">
                                                <tr class="border-b border-gray-100">
                                                    <td class="py-0.5 pr-1" x-text="a.date.substring(5)"></td>
                                                    <td class="py-0.5 pr-1 text-center" x-text="a.active_flag?'●':'○'" :class="a.active_flag?'text-green-500':'text-gray-300'"></td>
                                                    <td class="py-0.5 pr-1 text-right" x-text="a.stable_session_count"></td>
                                                    <td class="py-0.5 pr-1 text-right" x-text="a.stable_connected_minutes"></td>
                                                    <td class="py-0.5 pr-1 text-right" x-text="(a.effective_bytes_down/1048576).toFixed(1)"></td>
                                                    <td class="py-0.5 pr-1 text-right" x-text="(a.effective_bytes_up/1048576).toFixed(1)"></td>
                                                    <td class="py-0.5 text-right" x-text="a.distinct_destinations_daily||0"></td>
                                                </tr>
                                            </template>
                                        </tbody>
                                    </table>
                                </div>
                                <p x-show="!detailData?.behavior_daily?.length" class="text-xs text-gray-400 mt-1">暂无数据</p>
                            </div>
                            <div class="bg-gray-50 rounded-lg p-3">
                                <div class="font-bold text-sm mb-2 text-gray-700">最近会话 (20条)</div>
                                <p class="hint mb-2">流量标记仅供复核。新告警请查看审计日志中的“账号累计流量超额”。旧标记保留，不能据此认定单台设备异常。</p>
                                <div class="overflow-x-auto" style="max-height:240px;overflow-y:auto">
                                    <table class="w-full text-xs">
                                        <thead class="sticky top-0 bg-gray-50"><tr class="text-gray-400 border-b">
                                            <th class="pb-1 pr-1 text-left">类型</th><th class="pb-1 pr-1 text-left">网络</th>
                                            <th class="pb-1 pr-1 text-right">时长(秒)</th><th class="pb-1 pr-1 text-right">↓MB</th><th class="pb-1 pr-1 text-right">↑MB</th>
                                            <th class="pb-1 pr-1 text-left">开始</th><th class="pb-1 pr-1 text-left">流量标记</th>
                                        </tr></thead>
                                        <tbody>
                                            <template x-for="s in (detailData?.recent_sessions||[])" :key="s.session_id">
                                                <tr class="border-b border-gray-100" :class="s.telemetry_suspicious?'bg-red-50':''">
                                                    <td class="py-0.5 pr-1"><span class="px-1 rounded" :class="s.session_type==='stable_use_session'?'bg-green-100 text-green-700':s.session_type==='probe_only'?'bg-yellow-100 text-yellow-700':'bg-gray-100 text-gray-600'" x-text="s.session_type==='stable_use_session'?'稳定':s.session_type==='probe_only'?'探测':'其他'"></span></td>
                                                    <td class="py-0.5 pr-1" x-text="({'wifi':'WiFi','cellular':'蜂窝','ethernet':'有线'})[s.network_type]||'-'"></td>
                                                    <td class="py-0.5 pr-1 text-right font-mono" x-text="s.effective_connected_seconds"></td>
                                                    <td class="py-0.5 pr-1 text-right" x-text="(s.effective_bytes_down/1048576).toFixed(1)"></td>
                                                    <td class="py-0.5 pr-1 text-right" x-text="(s.effective_bytes_up/1048576).toFixed(1)"></td>
                                                    <td class="py-0.5 pr-1" x-text="(s.started_at||'').substring(5)"></td>
                                                    <td class="py-0.5 pr-1" x-text="Number(s.telemetry_suspicious)?'待复核':'—'"></td>
                                                </tr>
                                            </template>
                                        </tbody>
                                    </table>
                                </div>
                                <p x-show="!detailData?.recent_sessions?.length" class="text-xs text-gray-400 mt-1">暂无记录</p>
                            </div>
                        </div>

                        <!-- 危险操作 -->
                        <div class="border-t pt-3 flex flex-wrap items-center gap-3" x-show="detailData">
                            <div class="text-xs text-gray-500">
                                该账号已解绑设备：
                                <span class="font-mono" x-text="detailData?.account_unbound_count||0"></span>
                                <span class="text-gray-400">(SR)</span>
                                /
                                <span class="font-mono" x-text="detailData?.account_user_device_unbound_count||0"></span>
                                <span class="text-gray-400">(UserDevice)</span>
                            </div>
                            <div class="ml-auto flex gap-2">
                                <template x-if="detailData?.device?.status===1">
                                    <button class="px-3 py-1 rounded border border-orange-300 text-orange-600 text-xs hover:bg-orange-50" @click="forceUnbindDevice(detailData.device)">管理员解绑</button>
                                </template>
                                <template x-if="detailData?.device?.status===0 && detailData.device.trust_level!=='blacklisted'">
                                    <button class="px-3 py-1 rounded border border-gray-300 text-gray-600 text-xs hover:bg-gray-50" @click="purgeSingleDevice(detailData.device)">清理该设备</button>
                                </template>
                                <button class="px-3 py-1 rounded border border-orange-300 text-orange-600 text-xs hover:bg-orange-50 disabled:opacity-50"
                                    :disabled="(detailData?.account_unbound_count||0)===0 && (detailData?.account_user_device_unbound_count||0)===0"
                                    @click="purgeAccountUnbound({user_id: detailData.device.user_id, user_email: detailData.device.user_email})">
                                    清理该账号已解绑数据
                                </button>
                            </div>
                        </div>

                    </div>
                </div>
            </div>
        </fieldset>

        <!-- ========== 审计日志 ========== -->
        <div x-show="tab==='audit'" class="mt-6" style="overflow-wrap:anywhere">
            <div class="card">
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                    <label><span class="label">查找对象</span>
                        <input type="search" class="input-field" placeholder="邮箱、用户 ID 或设备 ID" x-model="auditFilterSearch" @keydown.enter="auditPage=1;loadAuditLogs()">
                    </label>
                    <label><span class="label">开始日期</span>
                        <input type="date" class="input-field" x-model="auditFilterStart" @change="auditPage=1;loadAuditLogs()">
                    </label>
                    <label><span class="label">结束日期</span>
                        <input type="date" class="input-field" x-model="auditFilterEnd" @change="auditPage=1;loadAuditLogs()">
                    </label>
                    <label><span class="label">操作类型</span>
                        <select class="input-field" x-model="auditFilterAction" @change="auditPage=1;loadAuditLogs()">
                            <option value="">全部操作</option>
                            <option value="trust.level_changed">信任等级变更</option>
                            <option value="trust.score_reset">设备信任分归零</option>
                            <option value="trust.auto_downgrade">自动降级</option>
                            <option value="trust.admin_adjust">管理员调级</option>
                            <option value="trust.blacklisted">标记黑名单</option>
                            <option value="trust.unblacklist">解除黑名单</option>
                            <option value="device.register">设备注册</option>
                            <option value="device.user_unbind">用户解绑设备</option>
                            <option value="device.force_unbind">管理员解绑设备</option>
                            <option value="traffic.account_excess">账号累计流量超额</option>
                            <option value="device.reset_account">重置账号设备登录</option>
                            <option value="device.purge_unbound">清理已解绑设备</option>
                            <option value="device.bulk_purge">批量清理设备</option>
                            <option value="audit.purge_logs">清理审计日志</option>
                        </select>
                    </label>
                </div>
                <div class="flex flex-wrap gap-2 mt-3">
                    <button class="btn-primary" @click="auditPage=1;loadAuditLogs()">查询</button>
                    <button class="btn-back" @click="resetAuditFilter()">重置</button>
                    <button class="ml-auto text-sm text-red-700" @click="openAuditPurge()" :disabled="auditPurging">清理日志</button>
                </div>
            </div>
            <div class="card">
                <p class="py-4 text-sm text-gray-500" x-show="operationReads.audit.busy" role="status">正在读取审计日志…</p>
                <div class="py-3 text-sm text-red-700" x-show="operationReads.audit.error" role="alert">
                    <span x-text="'审计日志读取失败 · ' + operationReads.audit.error"></span>
                    <button class="btn-back" @click="loadAuditLogs()">重试</button>
                </div>
                <p class="py-5 text-center text-sm text-gray-500" x-show="operationReads.audit.ready && !auditTotal">没有符合条件的日志</p>
                <div x-show="operationReads.audit.ready && auditTotal">
                    <div class="hidden md:grid grid-cols-4 gap-4 text-xs text-gray-500 pb-3">
                        <span>操作与时间</span><span>操作者与目标</span><span>变更内容</span><span>原因</span>
                    </div>
                    <template x-for="l in auditLogs" :key="l.id">
                        <div class="grid grid-cols-1 md:grid-cols-4 gap-x-4 gap-y-2 py-3 border-t text-sm">
                            <div>
                                <strong :title="l.action" x-text="l.action==='traffic.account_excess'?'账号累计流量超额':(l.action_label||l.action||'-')"></strong>
                                <div class="text-xs text-gray-500" x-text="l.created_at"></div>
                            </div>
                            <div>
                                <span x-text="l.operator_label || ((l.operator_type||'') + (l.operator_id?'#'+l.operator_id:''))"></span>
                                <div class="text-xs text-gray-500" x-text="'目标 · ' + (l.target_label || ((l.target_type||'') + ' #' + (l.target_id||'')))"></div>
                            </div>
                            <template x-if="l.action==='traffic.account_excess' && l.after">
                                <div class="text-xs">
                                    <div class="text-gray-500" x-text="l.after.first_day+' 至 '+l.after.last_day+' · '+l.after.session_count+' 次连接'"></div>
                                    <div x-text="'App 上报 '+Number(l.after.client_bytes).toLocaleString()+' 字节'"></div>
                                    <div x-text="'节点记录 '+Number(l.after.server_bytes).toLocaleString()+' 字节 · 阈值 '+Math.round(l.after.threshold*100)+'%'"></div>
                                </div>
                            </template>
                            <div class="text-xs" x-show="l.action!=='traffic.account_excess' || !l.after">
                                <div class="text-gray-500" x-text="'变更前 · ' + (l.before_label||'—')"></div>
                                <div class="mt-1" x-text="'变更后 · ' + (l.after_label||'—')"></div>
                            </div>
                            <div class="text-xs text-gray-600" x-text="l.reason_label||l.reason||'—'"></div>
                        </div>
                    </template>
                    <div class="flex flex-wrap gap-2 items-center mt-4">
                        <span class="text-sm text-gray-500 mr-auto">共 <span x-text="auditTotal"></span> 条</span>
                        <button class="btn-back" @click="auditPage--;loadAuditLogs()" :disabled="auditPage<=1">上一页</button>
                        <span class="text-sm text-gray-500" x-text="auditPage+' / '+Math.ceil(auditTotal/30)"></span>
                        <button class="btn-back" @click="auditPage++;loadAuditLogs()" :disabled="auditPage*30>=auditTotal">下一页</button>
                    </div>
                </div>
            </div>

            <!-- 清理日志弹窗 -->
            <div x-show="auditPurgeModal" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black bg-opacity-30" @click.self="if(!auditPurging) auditPurgeModal=false" @keydown.escape.window="if(!auditPurging) auditPurgeModal=false">
                <fieldset role="dialog" aria-label="清理审计日志" :disabled="auditPurging" class="bg-white rounded-xl shadow-xl w-full min-w-0 max-w-lg mx-3 p-5 overflow-y-auto" style="max-height:90vh">
                    <div class="text-lg font-semibold mb-1">清理审计日志</div>
                    <p class="text-xs text-gray-500 mb-4">影响所有账号，不受列表筛选条件限制。请核对下方范围和预览数量，删除后不可恢复。</p>

                    <div class="mb-3">
                        <div class="text-sm text-gray-700 mb-1">清理的操作类型</div>
                        <div class="flex flex-wrap gap-3 text-sm">
                            <label class="inline-flex items-center gap-1"><input type="checkbox" value="device.register" x-model="auditPurgeActions"> 注册设备</label>
                            <label class="inline-flex items-center gap-1"><input type="checkbox" value="trust.auto_downgrade" x-model="auditPurgeActions"> 自动降级</label>
                            <label class="inline-flex items-center gap-1"><input type="checkbox" value="trust.level_changed" x-model="auditPurgeActions"> 信任等级变更</label>
                        </div>
                        <div class="text-xs text-gray-400 mt-1">不限定操作类型时，必须填写保留天数。</div>
                    </div>

                    <div class="mb-3 bg-gray-50 rounded p-2">
                        <label class="inline-flex items-center gap-2 text-sm text-gray-700">
                            <input type="checkbox" x-model="auditPurgeKeepUnbind">
                            保留所有解绑日志（用户解绑 / 管理员解绑）
                        </label>
                    </div>

                    <div class="mb-4">
                        <div class="text-sm text-gray-700 mb-1">仅清理 N 天前的日志（可选）</div>
                        <input type="text" inputmode="numeric" class="input-field" style="width:120px" placeholder="如 7" x-model="auditPurgeBeforeDays">
                        <span class="text-xs text-gray-400 ml-2">填 7 保留最近七天，留空则不限时间。</span>
                    </div>

                    <div class="flex justify-end gap-2">
                        <button class="btn-back text-sm" @click="auditPurgeModal=false">取消</button>
                        <button class="text-sm px-4 py-1.5 rounded bg-red-600 text-white hover:bg-red-700" :disabled="auditPurging" @click="confirmAuditPurge()">
                            <span x-show="!auditPurging">预览并清理</span>
                            <span x-show="auditPurging">处理中…</span>
                        </button>
                    </div>
                </fieldset>
            </div>
        </div>

        <!-- ========== 入口映射 ========== -->
        <div x-show="tab==='ingress'" class="mt-6" style="overflow-wrap:anywhere">
            <div class="flex gap-2 flex-wrap mb-4" aria-label="入口设置">
                <template x-for="pane in [{key:'node', name:'单节点映射'}, {key:'pool', name:'入口池'}, {key:'global', name:'全局兜底'}]" :key="pane.key">
                    <button :class="ingressPane===pane.key?'btn-primary':'btn-back'" :aria-pressed="ingressPane===pane.key" @click="ingressPane=pane.key">
                        <span x-text="pane.name"></span>
                        <span title="有未保存的更改" x-show="pane.key==='node'?mappingDirty():(pane.key==='pool'?poolDirty():dirty('ingress'))">•</span>
                    </button>
                </template>
            </div>
            <div x-show="ingressPane==='global'">
                <p class="text-sm text-gray-600" x-show="!loaded">读取配置后才能编辑全局兜底。</p>
                <fieldset class="card min-w-0" :disabled="!loaded || saving" x-show="loaded">
                    <div class="section-title">全局兜底</div>
                    <label class="label">未配置单节点映射时
                        <select class="input-field mt-2" x-model.number="cfg.global_ingress.fallback_enabled">
                            <option value="0">保留节点原地址（推荐）</option>
                            <option value="1">使用以下兜底地址</option>
                        </select>
                    </label>
                    <p class="text-sm text-gray-600 my-4">开启后，L4 找不到地址时依次尝试 L3、L2。L3 可回退到 L2，L1 与 L2 各自独立。没有匹配的地址时保留原地址。端口留空或为 0 时保留原端口。</p>
                    <template x-for="tier in tierOptions" :key="tier.value">
                        <div class="grid grid-cols-1 md:grid-cols-4 items-center gap-3 py-3 border-t">
                            <div><span class="tier-badge" :class="tierBadgeClass(tier.value)" x-text="exposureTierShort(tier.value) + ' · ' + exposureTierLabel(tier.value)"></span></div>
                            <label class="md:col-span-2"><span class="label">入口地址</span>
                                <input type="text" class="input-field" maxlength="255" placeholder="IP 或域名" x-model.trim="cfg.global_ingress[tier.value + '_host']">
                            </label>
                            <label><span class="label">端口</span>
                                <input type="number" class="input-field" min="0" max="65535" placeholder="节点原端口" x-model.number="cfg.global_ingress[tier.value + '_port']">
                            </label>
                        </div>
                    </template>
                    <p class="text-sm text-red-700" role="alert" x-text="saveErrors.ingress"></p>
                    <div class="flex flex-wrap gap-2 justify-end mt-4">
                        <button class="btn-back" @click="resetPage()" :disabled="!dirty('ingress') || saving">撤销更改</button>
                        <button class="btn-primary" @click="savePage()" :disabled="!partialSave || reads.config?.loading || !dirty('ingress') || saving">保存全局兜底配置</button>
                    </div>
                </fieldset>
            </div>

            <fieldset class="card min-w-0" id="ingressPoolCard" :disabled="saving" x-show="ingressPane==='pool'">
                <div class="section-title">入口池</div>
                <p class="text-sm text-gray-600 mb-4">将常用地址存到入口池，供多个节点引用。修改地址或端口会影响所有引用它的节点。要删除入口，需先移除全部引用。</p>
                <p class="py-4 text-sm text-gray-500" x-show="operationReads.pool.busy" role="status">正在读取入口池…</p>
                <div class="py-3 text-sm text-red-700" x-show="operationReads.pool.error" role="alert">
                    <span x-text="'入口池读取失败 · ' + operationReads.pool.error"></span>
                    <button class="btn-back" @click="loadPools()">重试</button>
                </div>
                <div x-show="operationReads.pool.ready">
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <label><span class="label">名称</span><input type="text" class="input-field" x-ref="poolName" maxlength="80" x-model.trim="poolForm.name"></label>
                        <label><span class="label">入口地址</span><input type="text" class="input-field" placeholder="IP 或域名" maxlength="255" x-model.trim="poolForm.host"></label>
                        <label><span class="label">端口</span><input type="text" inputmode="numeric" class="input-field" placeholder="留空使用映射或原端口" x-model.trim="poolForm.port"></label>
                        <label><span class="label">备注</span><input type="text" class="input-field" maxlength="200" x-model.trim="poolForm.remark"></label>
                    </div>
                    <div class="flex gap-2 mt-3 mb-5">
                        <button class="btn-primary" @click="savePool()" :disabled="saving || !poolDirty()" x-text="poolForm.id ? '更新入口' : '新增入口'"></button>
                        <button class="btn-back" x-show="poolForm.id || poolDirty()" @click="resetPoolForm()">取消</button>
                    </div>
                    <p class="text-sm text-gray-500" x-show="!poolList.length">还没有可复用入口。</p>
                    <template x-for="p in poolList" :key="p.id">
                        <div class="grid grid-cols-1 md:grid-cols-4 gap-2 items-center py-3 text-sm border-t">
                            <div><strong x-text="p.name"></strong><span class="text-red-700" x-show="Number(p.status)!==1"> · 已停用</span>
                                <div class="text-xs text-gray-600" x-text="p.remark"></div>
                            </div>
                            <span class="font-mono" x-text="formatIngress(p.host,p.port)"></span>
                            <span class="text-gray-600" x-text="p.mapping_count==null?'引用数未知':p.mapping_count+' 条映射引用'"></span>
                            <div class="flex gap-4 md:justify-end">
                                <button class="text-blue-700 py-1" @click="editPool(p)">编辑</button>
                                <button class="text-red-700 py-1" @click="deletePool(p)" :disabled="p.mapping_count>0" :title="p.mapping_count?'请先移除引用':'删除入口'">删除</button>
                            </div>
                        </div>
                    </template>
                </div>
            </fieldset>

            <fieldset class="card min-w-0" x-show="ingressPane==='node'" :disabled="saving">
                <div class="section-title">单节点映射</div>
                <p class="text-sm text-gray-600 mb-4">为每层选择入口池或填写地址。两项都留空时，按全局兜底设置处理。端口优先使用入口池端口，其次是映射端口，最后是节点原端口。</p>
                <p class="py-4 text-sm text-gray-500" x-show="operationReads.server.busy" role="status">正在读取节点列表…</p>
                <div class="py-3 text-sm text-red-700" x-show="operationReads.server.error" role="alert">
                    <span x-text="'节点列表读取失败 · ' + operationReads.server.error"></span>
                    <button class="btn-back" @click="loadIngressServers()">重试</button>
                </div>
                <p class="py-4 text-sm text-gray-500" x-show="operationReads.pool.busy" role="status">正在读取入口池…</p>
                <div class="py-3 text-sm text-red-700" x-show="operationReads.pool.error" role="alert">
                    <span x-text="'入口池读取失败 · ' + operationReads.pool.error"></span>
                    <button class="btn-back" @click="loadPools()">重试</button>
                </div>
                <div x-show="operationReads.server.ready">
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-4">
                    <div>
                        <label class="label">协议类型</label>
                        <select class="input-field" :value="ingressFilterType" @change="changeMappingTarget($el,true)">
                            <option value="">全部协议</option>
                            <template x-for="type in ingressServerTypes" :key="type">
                                <option :value="type" :selected="type===ingressFilterType" x-text="serverTypeLabel(type)"></option>
                            </template>
                        </select>
                    </div>
                    <div class="md:col-span-2">
                        <label class="label">选择节点</label>
                        <select class="input-field" :value="selectedIngressServerKey" @change="changeMappingTarget($el,false)">
                            <option value="">请选择节点</option>
                            <template x-for="server in filteredIngressServers()" :key="serverKey(server)">
                                <option :value="serverKey(server)" :selected="serverKey(server)===selectedIngressServerKey" x-text="serverOptionLabel(server)"></option>
                            </template>
                        </select>
                        <div class="hint" x-show="operationReads.server.ready && !ingressServers.length">没有可选节点，请先在主后台启用节点显示。</div>
                    </div>
                </div>

                <div x-show="mappingReady()" class="bg-gray-50 rounded-lg p-4 mb-4 text-sm">
                    <div class="grid grid-cols-1 md:grid-cols-4 gap-3">
                        <div><span class="text-gray-500">节点 </span><span class="font-medium" x-text="selectedIngressServer?.name || '-' "></span></div>
                        <div><span class="text-gray-500">协议 </span><span class="font-mono" x-text="serverTypeLabel(selectedIngressServer?.server_type)"></span></div>
                        <div><span class="text-gray-500">原始入口 </span><span class="font-mono" x-text="formatIngress(selectedIngressServer?.host, selectedIngressServer?.port)"></span></div>
                        <div><span class="text-gray-500">映射数 </span><span x-text="selectedIngressMappingCount() + ' / ' + tierOptions.length"></span></div>
                    </div>
                </div>

                <p class="py-4 text-sm text-gray-500" x-show="operationReads.mapping.busy" role="status">正在读取节点映射…</p>
                <div class="py-3 text-sm text-red-700" x-show="operationReads.mapping.error" role="alert">
                    <span x-text="'节点映射读取失败 · ' + operationReads.mapping.error"></span>
                    <button class="btn-back" @click="loadSelectedIngressMappings()">重试</button>
                </div>
                <div x-show="mappingReady()">
                    <template x-for="tier in tierOptions" :key="tier.value">
                        <div class="border-t py-3">
                            <div class="flex flex-wrap gap-3 items-center mb-2">
                                <span class="tier-badge" :class="tierBadgeClass(tier.value)" x-text="exposureTierShort(tier.value) + ' · ' + exposureTierLabel(tier.value)"></span>
                                <span class="text-xs text-red-700" x-show="ingressForm[tier.value].status===0">已停用，更新这层映射会重新启用。</span>
                                <span class="text-xs text-gray-600" x-text="mappingDescription(ingressForm[tier.value])"></span>
                            </div>
                            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2">
                                <label><span class="label">入口池</span>
                                    <select class="input-field" x-model.number="ingressForm[tier.value].pool_id" @change="onPoolSelect(tier.value)">
                                        <option value="">不使用入口池</option>
                                        <template x-if="ingressForm[tier.value].pool_id && !selectedPool(ingressForm[tier.value])">
                                            <option :value="ingressForm[tier.value].pool_id" selected disabled>原入口已不存在</option>
                                        </template>
                                        <template x-for="p in poolList" :key="p.id">
                                            <option :value="p.id" :selected="Number(p.id)===Number(ingressForm[tier.value].pool_id)" :disabled="Number(p.status)!==1" x-text="p.name+' · '+p.host+(Number(p.status)===1?'':'（已停用）')"></option>
                                        </template>
                                    </select>
                                </label>
                                <label><span class="label">手填地址</span>
                                    <input type="text" class="input-field" maxlength="255" placeholder="IP 或域名" x-model.trim="ingressForm[tier.value].ingress_host" :disabled="!!ingressForm[tier.value].pool_id">
                                </label>
                                <label><span class="label">映射端口</span>
                                    <input type="text" inputmode="numeric" class="input-field" placeholder="可留空" x-model.trim="ingressForm[tier.value].ingress_port">
                                </label>
                                <label><span class="label">备注</span>
                                    <input type="text" class="input-field" maxlength="200" x-model.trim="ingressForm[tier.value].remark">
                                </label>
                            </div>
                        </div>
                    </template>
                    <div class="flex flex-wrap gap-2 justify-end items-center mt-4">
                        <span class="text-sm text-yellow-800 mr-auto" x-show="mappingDirty()">有未保存的映射</span>
                        <button class="btn-back" @click="clearIngressForm()" :disabled="!selectedIngressMappingCount()">清空表单</button>
                        <button class="btn-back" @click="ingressForm=JSON.parse(mappingSnapshot)" :disabled="!mappingDirty()">撤销更改</button>
                        <button class="btn-primary" @click="saveIngressMappings()" :disabled="saving || !mappingReady() || !mappingDirty()">保存单节点映射</button>
                    </div>
                </div>
                </div>
            </fieldset>
        </div>

        <!-- ========== 自定义规则（Provider Package）========== -->
        <fieldset x-show="tab==='rules'" class="mt-6 min-w-0" style="overflow-wrap:anywhere" :disabled="pkgSaving">
            <div class="card" x-show="packageEditor">
                <div class="section-title" x-text="pkgForm.id?'编辑规则包 #'+pkgForm.id:'新增规则包'"></div>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <label><span class="label">名称</span>
                        <input type="text" class="input-field" x-ref="packageName" maxlength="80" x-model.trim="pkgForm.name">
                    </label>
                    <label><span class="label">入口层级</span>
                        <select class="input-field" x-model="pkgForm.exposure_tier">
                            <template x-for="t in tierOptions" :key="t.value">
                                <option :value="t.value" x-text="exposureTierShort(t.value)+' · '+t.label"></option>
                            </template>
                        </select>
                    </label>
                    <label><span class="label">Provider 类型</span>
                        <input type="text" class="input-field" maxlength="30" placeholder="mihomo_proxy_provider" x-model.trim="pkgForm.provider_type">
                    </label>
                    <label><span class="label">状态</span>
                        <select class="input-field" x-model.number="pkgForm.enabled">
                            <option value="1">启用并参与合并</option>
                            <option value="0">停用</option>
                        </select>
                    </label>
                    <label class="md:col-span-2"><span class="label">规则内容（YAML）</span>
                        <textarea class="input-field font-mono" rows="9" style="resize:vertical" placeholder="rules:&#10;  - DOMAIN,example.org,DIRECT" spellcheck="false" x-model="pkgForm.payload"></textarea>
                    </label>
                </div>
                <p class="hint">仅合并 rules 和 rule-providers。启用前请在客户端检查规则语法和策略组名称。</p>
                <div class="flex flex-wrap gap-2 mt-4">
                    <button class="btn-primary" @click="savePackage()" :disabled="pkgSaving || !packageDirty()" x-text="pkgSaving?'保存中…':'保存规则包'"></button>
                    <button class="btn-back" @click="resetPkgForm()">取消</button>
                </div>
            </div>

            <div class="card">
                <div class="flex items-center flex-wrap gap-3 mb-3">
                    <select class="input-field" style="max-width:200px" aria-label="按入口层级筛选" x-model="pkgFilterTier" @change="loadPackages()">
                        <option value="">全部入口层级</option>
                        <template x-for="t in tierOptions" :key="t.value">
                            <option :value="t.value" x-text="exposureTierShort(t.value)+' · '+t.label"></option>
                        </template>
                    </select>
                    <button class="btn-back" @click="loadPackages()">刷新</button>
                    <button class="btn-primary ml-auto" @click="editPackage()" :disabled="!operationReads.pkg.ready" x-show="!packageEditor">新增规则包</button>
                </div>
                <p class="text-sm text-gray-600 mb-4">同层所有启用的规则包按 ID 从小到大合并。重复规则保留第一条，同名规则集使用最后一份。列表显示服务端配置，客户端应用结果需另行验证。</p>
                <p class="py-4 text-sm text-gray-500" x-show="operationReads.pkg.busy" role="status">正在读取规则包…</p>
                <div class="py-3 text-sm text-red-700" x-show="operationReads.pkg.error" role="alert">
                    <span x-text="'规则包读取失败 · ' + operationReads.pkg.error"></span>
                    <button class="btn-back" @click="loadPackages()">重试</button>
                </div>
                <div x-show="operationReads.pkg.ready">
                    <p x-show="!pkgList.length" class="text-sm text-gray-500 py-5 text-center">当前范围没有规则包</p>
                    <template x-for="p in pkgList" :key="p.id">
                        <div class="border-t py-4">
                            <div class="flex gap-2 items-center flex-wrap">
                                <strong class="text-sm" x-text="'#'+p.id+' · '+p.name"></strong>
                                <span class="tier-badge" :class="tierBadgeClass(p.exposure_tier)" x-text="exposureTierShort(p.exposure_tier)+' · '+exposureTierLabel(p.exposure_tier)"></span>
                                <span class="tier-badge" :class="!Number(p.enabled)?'bg-gray-100 text-gray-500':(p.validation_error?'bg-yellow-100 text-yellow-900':'bg-green-100 text-green-700')"
                                    x-text="!Number(p.enabled)?'已停用':(p.validation_error?'已启用 · 请修正':'参与合并')"></span>
                                <div class="flex gap-4 text-sm ml-auto">
                                    <button class="text-blue-700 py-1" @click="editPackage(p)">编辑</button>
                                    <button class="text-red-700 py-1" @click="deletePackage(p)">删除</button>
                                </div>
                            </div>
                            <div class="flex flex-wrap gap-x-4 gap-y-1 mt-2 text-xs text-gray-500">
                                <span x-text="'更新于 '+(p.updated_at || '未知')"></span>
                                <span class="font-mono" x-text="p.version || '—'"></span>
                                <span x-text="formatBytes(p.payload_bytes)"></span>
                            </div>
                            <p class="text-sm text-red-700 mt-2" x-show="p.validation_error" x-text="(p.validation_error||'')+(Number(p.enabled)?'。可解析的部分仍可能参与合并。':'')"></p>
                        </div>
                    </template>
                </div>
            </div>
        </fieldset>

        </div>
    </main>
</div><!-- end x-data -->

<script>
function smartRoute() {
    return {
        tab: 'overview',
        needsLogin: false,
        loaded: false,
        saving: false,
        securePath: @json($secure_path),
        toast: { show: false, msg: '', type: 'success' },
        overview: {
            total_devices: 0, active_devices_24h: 0,
            tier_distribution: { intl_only: 0, public_intl: 0, domestic_limited: 0, domestic_sensitive: 0 },
            trust_distribution: { blacklisted: 0, untrusted: 0, observe: 0, basic: 0, trusted: 0 }
        },
        runtime: {
            manifest: { requests_1m: 0, requests_5m: 0, cache_hits_5m: 0, cache_misses_5m: 0, cache_hit_rate_5m: 0, avg_latency_ms_5m: 0, ttl_seconds: 120 },
            ingress: { fallback_enabled: 0, intl_only_host: '', intl_only_port: 0, public_intl_host: '', public_intl_port: 0, domestic_limited_host: '', domestic_limited_port: 0, domestic_sensitive_host: '', domestic_sensitive_port: 0, manifest_generation: 1, updated_at: null },
            device_touch: { written_5m: 0, skipped_5m: 0, skip_rate_5m: 0 },
            telemetry_queue: { queue: 'smart_route_telemetry', pending_batches: 0, enqueued_events_1m: 0, processed_events_1m: 0, failed_batches_1h: 0, avg_delay_ms_5m: 0, last_processed_at: null },
            series: { minutes: [], manifest_requests: [], telemetry_enqueued: [], telemetry_processed: [], telemetry_failed: [] }
        },
        cfg: {
            environment: {},
            exposure: {},
            cellular_bypass: {},
            evaluation: {},
            fast_check: {},
            upgrade_public_intl: {},
            upgrade_domestic_limited: {},
            upgrade_domestic_sensitive: {},
            downgrade: {},
            first_open: {},
            provider: {},
            device: {},
            security: {},
            telemetry: {},
            performance: {},
            global_ingress: { fallback_enabled: 0, intl_only_host: '', intl_only_port: 0, public_intl_host: '', public_intl_port: 0, domestic_limited_host: '', domestic_limited_port: 0, domestic_sensitive_host: '', domestic_sensitive_port: 0 }
        },
        @include('admin.console-state')

        tierOptions: [
            { value: 'intl_only', label: '仅国际' },
            { value: 'public_intl', label: '国际+公共' },
            { value: 'domestic_limited', label: '有限国内' },
            { value: 'domestic_sensitive', label: '高敏感国内' }
        ],

        // 设备管理
        deviceList: [],
        deviceTotal: 0,
        devicePage: 1,
        deviceSearch: '',
        deviceShowUnbound: false,
        deviceFilterTier: '',
        deviceFilterTrust: '',
        expandedAccounts: {},
        adjustModal: false,
        adjustTarget: {},
        adjustForm: { trust_level: 'untrusted', exposure_tier: 'intl_only', reason: '' },
        detailModal: false,
        detailData: null,
        detailLoading: false,

        // 审计日志
        auditLogs: [],
        auditTotal: 0,
        auditPage: 1,
        auditFilterAction: '',
        auditFilterSearch: '',
        auditFilterStart: '',
        auditFilterEnd: '',
        // 审计日志清理
        auditPurgeModal: false,
        auditPurging: false,
        auditPurgeActions: [],
        auditPurgeKeepUnbind: true,
        auditPurgeBeforeDays: '',
        // 单节点入口映射
        ingressServers: [],
        // 入口池
        poolList: [],
        poolForm: { id: null, name: '', host: '', port: null, remark: '' },
        ingressFilterType: '',
        selectedIngressServerKey: '',
        // 自定义规则（Provider Package）
        pkgList: [],
        pkgFilterTier: '',
        pkgForm: { id: null, name: '', exposure_tier: 'intl_only', provider_type: 'mihomo_proxy_provider', payload: '', enabled: 1 },
        pkgSaving: false,
        ingressForm: {
            intl_only: { exposure_tier: 'intl_only', ingress_host: '', ingress_port: null, pool_id: null, remark: '' },
            public_intl: { exposure_tier: 'public_intl', ingress_host: '', ingress_port: null, pool_id: null, remark: '' },
            domestic_limited: { exposure_tier: 'domestic_limited', ingress_host: '', ingress_port: null, pool_id: null, remark: '' },
            domestic_sensitive: { exposure_tier: 'domestic_sensitive', ingress_host: '', ingress_port: null, pool_id: null, remark: '' }
        },

        getAuthData() {
            let auth = localStorage.getItem('authorization') || localStorage.getItem('auth_data') || '';
            if (!auth) {
                const cookies = document.cookie.split(';');
                for (const c of cookies) {
                    const [k, v] = c.trim().split('=');
                    if (k === 'authorization' || k === 'auth_data') { auth = decodeURIComponent(v); break; }
                }
            }
            return auth;
        },

        apiBase() {
            return '/api/v1/' + this.securePath;
        },

        async apiFetch(path, method='GET', body) {
            const auth = this.getAuthData();
            if (!auth) {
                this.needsLogin = true;
                throw new Error('请先返回主后台登录，再重试。');
            }
            const controller = new AbortController();
            const timeout = setTimeout(()=>controller.abort(), 45000);
            try {
                const res = await fetch(this.apiBase()+path, {
                    method, signal:controller.signal, cache:'no-store',
                    headers:{'Accept':'application/json','Content-Type':'application/json',authorization:auth},
                    body:body===undefined?undefined:JSON.stringify(body)
                });
                const result = await res.json().catch(()=>null);
                if (!res.ok || result?.data==null || result.data===false) {
                    const message = [401,403].includes(res.status) ? '无权访问，请返回主后台确认登录和管理员权限。'
                        : (result?.message || '接口未返回有效数据（HTTP '+res.status+'）。');
                    throw Object.assign(new Error(message), {status:res.status, data:result?.data});
                }
                if (path==='/smart-route/fetch') this.partialSave=res.headers.get('X-SmartRoute-Partial-Save')==='1';
                return result;
            } catch (e) {
                if (e.name==='AbortError' || e instanceof TypeError) {
                    throw new Error(method==='GET'?'连接超时或网络异常，请重试。':'连接中断，结果未知。请刷新核对后再操作。');
                }
                throw e;
            } finally {
                clearTimeout(timeout);
            }
        },

        async openHorizon() {
            const popup = window.open('about:blank','_blank');
            if (!popup) return this.showToast('请允许本站打开新窗口后重试。','error');
            popup.opener=null;
            try {
                const {data} = await this.apiFetch('/smart-route/horizon/grant','POST',{cookie:1});
                const url = new URL(data.redirect, location.origin);
                if (url.origin!==location.origin || url.pathname!==this.$root.dataset.monitor || url.search) {
                    throw new Error('监控授权地址不匹配，请检查后端版本。');
                }
                popup.location.replace(url.href);
            } catch (e) {
                popup.close();
                this.showToast('无法进入队列监控。'+e.message,'error');
            }
        },

        formatIngress(host, port) {
            if (!host) return '未配置';
            return port ? (host + ':' + port) : host;
        },

        formatBytes(bytes) {
            const n = Number(bytes) || 0;
            if (n < 1024) return n + ' B';
            if (n < 1024 * 1024) return (n / 1024).toFixed(1) + ' KB';
            return (n / 1024 / 1024).toFixed(2) + ' MB';
        },

        exposureTierShort(tier) {
            const map = {
                intl_only: 'L1',
                public_intl: 'L2',
                domestic_limited: 'L3',
                domestic_sensitive: 'L4'
            };
            return map[tier] || tier || '-';
        },

        exposureTierLabel(tier) {
            const map = {
                intl_only: '仅国际',
                public_intl: '国际+公共',
                domestic_limited: '有限国内',
                domestic_sensitive: '高敏感国内'
            };
            return map[tier] || tier || '-';
        },

        trustLevelLabel(level) {
            const map = {
                blacklisted: '封禁',
                untrusted: 'L1 · 未信任',
                observe: 'L2 · 观察中',
                basic: 'L3 · 基础信任',
                trusted: 'L4 · 已信任'
            };
            return map[level] || level || '-';
        },

        trustBadgeClass(level) {
            const map = {
                blacklisted: 'trust-blacklisted',
                untrusted: 'trust-untrusted',
                observe: 'trust-observe',
                basic: 'trust-basic',
                trusted: 'trust-trusted'
            };
            return map[level] || '';
        },

        tierBadgeClass(tier) {
            return {
                intl_only: 'tier-intl',
                public_intl: 'tier-public',
                domestic_limited: 'tier-limited',
                domestic_sensitive: 'tier-sensitive'
            }[tier] || '';
        },

        serverTypeLabel(type) {
            return ({
                vmess: 'VMess',
                trojan: 'Trojan',
                shadowsocks: 'Shadowsocks',
                vless: 'VLESS',
                hysteria: 'Hysteria',
                tuic: 'TUIC',
                anytls: 'AnyTLS',
                v2node: 'v2node'
            })[type] || type || '-';
        },

        serverKey(server) {
            if (!server) return '';
            return server.server_type + '_' + server.server_id;
        },

        serverOptionLabel(server) {
            if (!server) return '-';
            return '[' + this.serverTypeLabel(server.server_type) + '] ' + server.name + ' · ' + this.formatIngress(server.host, server.port);
        },

        filteredIngressServers() {
            if (!this.ingressFilterType) return this.ingressServers;
            return this.ingressServers.filter(s => s.server_type === this.ingressFilterType);
        },

        environmentLabel(env) {
            const map = {
                L0_desktop_low: '桌面低信任',
                L0_android_wifi: 'Android Wi-Fi',
                L0_ios_wifi: 'iOS Wi-Fi',
                L1_mobile_cellular: '移动蜂窝'
            };
            return map[env] || env || '-';
        },

        ipSourceLabel(source) {
            const map = {
                client_header: '客户端上报',
                request_ip: '请求来源',
                invalid_client_header: '客户端上报异常'
            };
            return map[source] || source || '-';
        },

        networkLabel(type) {
            return ({ wifi: 'Wi-Fi', cellular: '蜂窝', ethernet: '有线' })[type] || '未知';
        },

        deviceStatusLabel(status) {
            return Number(status) === 1 ? '有效' : '停用';
        },

        deviceStatusClass(status) {
            return Number(status) === 1 ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-500';
        },

        accountExpanded(account) {
            return !!this.expandedAccounts[account.user_id];
        },

        toggleAccount(account) {
            this.expandedAccounts = Object.assign({}, this.expandedAccounts, {
                [account.user_id]: !this.accountExpanded(account)
            });
        },

        expandAllAccounts() {
            const expanded = {};
            for (const account of this.deviceList) expanded[account.user_id] = true;
            this.expandedAccounts = expanded;
        },

        collapseAllAccounts() {
            this.expandedAccounts = {};
        },

        expandedAccountCount() {
            return Object.values(this.expandedAccounts).filter(Boolean).length;
        },

        riskSummaryText(account) {
            const risk = account.risk_summary || {};
            const parts = [];
            if (risk.blacklisted_count) parts.push('封禁 ' + risk.blacklisted_count);
            if (risk.untrusted_count) parts.push('未信任 ' + risk.untrusted_count);
            if (risk.high_exposure_count) parts.push('高暴露 ' + risk.high_exposure_count);
            if (risk.inactive_device_count) parts.push('停用 ' + risk.inactive_device_count);
            return parts.length ? parts.join(' / ') : '无异常';
        },

        get ingressServerTypes() {
            return [...new Set(this.ingressServers.map(s => s.server_type))];
        },

        get selectedIngressServer() {
            if (!this.selectedIngressServerKey) return null;
            return this.ingressServers.find(s => this.serverKey(s) === this.selectedIngressServerKey) || null;
        },

        // Keep loading, error and empty states separate. Ignore replies superseded by a later request.
        operationReads: Object.fromEntries(['device','audit','server','pool','mapping','pkg'].map(key =>
            [key, {seq: 0, busy: false, error: '', ready: false}])),
        mappingKey: '',
        mappingSnapshot: '',
        ingressPane: 'node',
        poolSnapshot: '',
        packageSnapshot: '',
        packageEditor: false,
        detailSeq: 0,
        deviceBusy: false,

        async readList(name, url, receive) {
            const state = this.operationReads[name];
            const seq = ++state.seq;
            state.ready = false;
            state.busy = true;
            state.error = '';
            try {
                const {data} = await this.apiFetch('/smart-route/' + url);
                if (seq !== state.seq) return;
                const paged = name === 'device' || name === 'audit';
                if (!Array.isArray(paged ? data?.items : data) || (paged && !Number.isInteger(data?.total))) {
                    throw new Error('返回的数据不完整，请重试');
                }
                receive(data);
                if (seq === state.seq) state.ready = true;
            } catch (e) {
                if (seq === state.seq) state.error = e.message || '请检查网络后重试';
            } finally {
                if (seq === state.seq) state.busy = false;
            }
        },

        hasOperationEdits() {
            return this.mappingDirty() || this.poolDirty() || this.packageDirty();
        },

        poolDirty() {
            return this.poolSnapshot
                ? JSON.stringify(this.poolForm) !== this.poolSnapshot
                : Boolean(this.poolForm.name || this.poolForm.host || this.poolForm.port != null || this.poolForm.remark);
        },

        packageDirty() {
            return this.packageEditor && JSON.stringify(this.pkgForm) !== this.packageSnapshot;
        },

        mappingDirty() {
            return !!this.mappingSnapshot && JSON.stringify(this.ingressForm) !== this.mappingSnapshot;
        },

        mappingReady() {
            return this.operationReads.mapping.ready && this.operationReads.server.ready && this.operationReads.pool.ready
                && !!this.selectedIngressServer && this.mappingKey === this.selectedIngressServerKey;
        },

        validPort(port) {
            return port == null || port === '' || (/^\d+$/.test(String(port)) && port >= 1 && port <= 65535);
        },

        emptyIngressForm() {
            const form = {};
            for (const tier of this.tierOptions) {
                form[tier.value] = { exposure_tier: tier.value, ingress_host: '', ingress_port: null, pool_id: null, remark: '' };
            }
            return form;
        },

        resetIngressForm() {
            this.ingressForm = this.emptyIngressForm();
        },

        selectedIngressMappingCount() {
            return Object.values(this.ingressForm).filter(m => m.pool_id || m.ingress_host).length;
        },

        loadPools() {
            return this.readList('pool', 'pool/list', data => this.poolList = data);
        },

        resetPoolForm(force = false) {
            if (!force && this.poolDirty() && !confirm('放弃未保存的入口池更改？')) return;
            this.poolForm = { id: null, name: '', host: '', port: null, remark: '', status: 1 };
            this.poolSnapshot = JSON.stringify(this.poolForm);
        },

        editPool(p) {
            if (this.poolDirty() && !confirm('放弃未保存的入口池更改？')) return;
            this.poolForm = { id: p.id, name: p.name, host: p.host, port: p.port, remark: p.remark || '', status: p.status };
            this.poolSnapshot = JSON.stringify(this.poolForm);
            this.$refs.poolName.focus();
        },

        async savePool() {
            if (this.saving || !this.operationReads.pool.ready) return;
            if (!this.poolForm.name.trim() || !this.poolForm.host.trim()) { this.showToast('请填写名称和地址', 'error'); return; }
            if (!this.validPort(this.poolForm.port)) { this.showToast('端口应为 1 到 65535 的整数或留空', 'error'); return; }
            if (this.poolForm.id && !confirm('更新入口「' + this.poolForm.name + '」会影响引用它的节点，确认保存？')) return;
            this.saving = true;
            try {
                await this.apiFetch('/smart-route/pool/save', 'POST', {
                    ...this.poolForm, port: this.poolForm.port ? Number(this.poolForm.port) : null
                });
                this.showToast(this.poolForm.id ? '入口已更新' : '入口已新增');
                this.resetPoolForm(true);
                await this.loadPools();
            } catch (e) { this.showToast('保存失败 · ' + e.message, 'error'); }
            finally { this.saving = false; }
        },

        async deletePool(p) {
            if (this.saving) return;
            if (Object.values(this.ingressForm).some(m => Number(m.pool_id) === Number(p.id))) {
                this.showToast('当前节点仍在使用此入口，请先修改映射', 'error'); return;
            }
            if (!confirm('删除入口「' + p.name + '」？请先移除节点引用，删除后不可恢复。')) return;
            this.saving = true;
            try {
                await this.apiFetch('/smart-route/pool/delete', 'POST', { id: p.id });
                this.showToast('入口已删除');
                if (this.poolForm.id === p.id) this.resetPoolForm(true);
                await this.loadPools();
            } catch (e) { this.showToast('删除失败 · ' + e.message, 'error'); }
            finally { this.saving = false; }
        },

        selectedPool(item) {
            return this.poolList.find(p => Number(p.id) === Number(item.pool_id));
        },

        mappingDescription(item) {
            const pool = this.selectedPool(item);
            if (item.pool_id && (!pool || Number(pool.status) !== 1)) return '原入口不可用，请重新选择';
            if (!item.pool_id && !item.ingress_host) return '按全局兜底设置处理';
            return this.formatIngress(pool?.host || item.ingress_host,
                pool?.port || item.ingress_port || this.selectedIngressServer?.port)
                + (pool?.port && item.ingress_port ? ' · 使用池端口' : '');
        },

        onPoolSelect(tier) {
            const item = this.ingressForm[tier];
            if (item.pool_id) item.ingress_host = '';
        },

        async loadIngressServers() {
            if (this.mappingDirty() || this.saving) return;
            await this.readList('server', 'server/list', data => {
                this.ingressServers = data;
                if (!this.ingressServerTypes.includes(this.ingressFilterType)) this.ingressFilterType = '';
                if (!this.selectedIngressServer) {
                    const first = this.filteredIngressServers()[0];
                    this.selectedIngressServerKey = first ? this.serverKey(first) : '';
                }
                this.loadSelectedIngressMappings();
            });
        },

        changeMappingTarget(select, byType) {
            if (this.saving || (this.mappingDirty() && !confirm('切换节点将放弃当前未保存的映射，继续吗？'))) {
                select.value = byType ? this.ingressFilterType : this.selectedIngressServerKey;
                return;
            }
            if (byType) {
                this.ingressFilterType = select.value;
                const first = this.filteredIngressServers()[0];
                this.selectedIngressServerKey = first ? this.serverKey(first) : '';
            } else {
                this.selectedIngressServerKey = select.value;
            }
            this.loadSelectedIngressMappings();
        },

        loadSelectedIngressMappings() {
            this.mappingKey = '';
            this.mappingSnapshot = '';
            this.resetIngressForm();
            const server = this.selectedIngressServer;
            if (!server) {
                this.operationReads.mapping.seq++;
                this.operationReads.mapping.busy = this.operationReads.mapping.ready = false;
                this.operationReads.mapping.error = '';
                return;
            }
            const key = this.serverKey(server);
            const params = new URLSearchParams({server_type: server.server_type, server_id: server.server_id});
            return this.readList('mapping', 'ingress/list?' + params, data => {
                const form = this.emptyIngressForm();
                for (const item of data) {
                    if (this.serverKey(item) !== key || !this.tierOptions.some(t => t.value === item.exposure_tier)) {
                        throw new Error('返回的节点或层级与所选不符，已禁止保存');
                    }
                    form[item.exposure_tier] = {
                        exposure_tier: item.exposure_tier,
                        status: Number(item.status ?? 1),
                        ingress_host: item.ingress_host || '',
                        ingress_port: item.ingress_port || null,
                        pool_id: item.pool_id || null,
                        remark: item.remark || ''
                    };
                }
                this.ingressForm = form;
                this.mappingSnapshot = JSON.stringify(form);
                this.mappingKey = key;
            });
        },

        clearIngressForm() {
            if (!this.mappingReady() || this.saving) return;
            if (!confirm('清空「' + this.selectedIngressServer.name + '」的所有映射？保存后才生效。')) return;
            this.resetIngressForm();
        },

        async saveIngressMappings() {
            if (this.saving || !this.mappingReady() || !this.mappingDirty()) return;
            const server = this.selectedIngressServer;
            const previous = JSON.parse(this.mappingSnapshot);
            const mappings = [];
            const removed = [];
            const reactivate = [];
            for (const tier of this.tierOptions) {
                const item = this.ingressForm[tier.value];
                if (JSON.stringify(item) === JSON.stringify(previous[tier.value])) continue;
                if (!this.validPort(item.ingress_port)) { this.showToast(tier.label + ' 的端口应为 1 到 65535 的整数或留空', 'error'); return; }
                if (item.pool_id && Number(this.selectedPool(item)?.status) !== 1) {
                    this.showToast('请为 ' + tier.label + ' 重新选择可用入口', 'error'); return;
                }
                const host = (item.ingress_host || '').trim();
                if (!item.pool_id && !host) {
                    if (previous[tier.value].pool_id || previous[tier.value].ingress_host) removed.push(tier.label);
                    else if (item.ingress_port || item.remark) { this.showToast(tier.label + ' 还需指定地址或入口池', 'error'); return; }
                }
                const {status, ...fields} = item;
                if (previous[tier.value].status === 0 && (item.pool_id || host)) reactivate.push(tier.label);
                mappings.push({...fields, ingress_host: host, ingress_port: item.ingress_port ? Number(item.ingress_port) : null, pool_id: item.pool_id || null});
            }
            if (reactivate.length && !confirm('保存将重新启用「' + server.name + '」的 ' + reactivate.join('、') + ' 映射，继续吗？')) return;
            if (removed.length && !confirm('保存将删除节点「' + server.name + '」的 ' + removed.join('、') + ' 映射，继续吗？')) return;
            this.saving = true;
            try {
                await this.apiFetch('/smart-route/ingress/batch-save', 'POST', {
                    server_type: server.server_type, server_id: server.server_id, mappings
                });
                this.showToast('节点映射已保存');
                await Promise.all([this.loadPools(), this.loadSelectedIngressMappings()]);
                this.loadRuntimeStatus();
            } catch (e) {
                this.showToast('保存映射失败 · ' + e.message, 'error');
            } finally {
                this.saving = false;
            }
        },

        // ===== 设备管理 =====
        visibleDevices(account) {
            const devices = (account && account.devices) ? account.devices : [];
            if (this.deviceShowUnbound) return devices;
            // 默认隐藏已解绑(status=0)设备；但若该设备命中了搜索，仍然展示
            return devices.filter(d => d.status === 1 || d.matched ||
                ((this.deviceFilterTier || this.deviceFilterTrust) &&
                (!this.deviceFilterTier || d.exposure_tier === this.deviceFilterTier) &&
                (!this.deviceFilterTrust || d.trust_level === this.deviceFilterTrust)));
        },

        loadDevices() {
            const search = this.deviceSearch.trim();
            const params = new URLSearchParams({page: this.devicePage, per_page: 20});
            if (search) params.set('search', search);
            if (this.deviceFilterTier) params.set('exposure_tier', this.deviceFilterTier);
            if (this.deviceFilterTrust) params.set('trust_level', this.deviceFilterTrust);
            return this.readList('device', 'device/account-list?' + params, data => {
                const last = Math.max(1, Math.ceil(data.total / 20));
                if (this.devicePage > last) { this.devicePage = last; this.loadDevices(); return; }
                this.deviceList = data.items;
                this.deviceTotal = data.total;
                if (search) this.expandAllAccounts();
            });
        },

        resetDeviceFilter() {
            this.deviceSearch = this.deviceFilterTier = this.deviceFilterTrust = '';
            this.deviceShowUnbound = false;
            this.collapseAllAccounts();
            this.devicePage = 1;
            return this.loadDevices();
        },

        async showDeviceDetail(device) {
            const seq = ++this.detailSeq;
            this.detailModal = true;
            this.detailData = null;
            this.detailLoading = true;
            try {
                const res = await this.apiFetch('/smart-route/device/detail?device_id=' + encodeURIComponent(device.device_id));
                if (seq !== this.detailSeq) return;
                if (res.data?.device?.device_id !== device.device_id ||
                    (device.user_id != null && Number(res.data.device.user_id) !== Number(device.user_id))) {
                    throw new Error('账号或设备已变更，请重新查询');
                }
                this.detailData = res.data;
            } catch (e) {
                if (seq !== this.detailSeq) return;
                this.showToast('加载设备详情失败 · ' + e.message, 'error');
                this.detailModal = false;
            } finally {
                if (seq === this.detailSeq) this.detailLoading = false;
            }
        },

        showAdjustModal(device) {
            this.adjustTarget = device;
            this.adjustForm = {
                trust_level: device.trust_level,
                exposure_tier: device.exposure_tier,
                reason: ''
            };
            this.adjustModal = true;
        },

        async submitAdjust() {
            if (!this.adjustForm.reason.trim() || this.deviceBusy) return;
            if (this.adjustForm.trust_level === 'blacklisted' && !confirm('封禁设备 ' + this.adjustTarget.device_id + ' 30 天？')) return;
            this.deviceBusy = true;
            try {
                await this.apiFetch('/smart-route/device/adjust-trust', 'POST', {
                    device_id: this.adjustTarget.device_id, user_id: this.adjustTarget.user_id,
                    trust_level: this.adjustForm.trust_level,
                    exposure_tier: this.adjustForm.trust_level === 'blacklisted' ? 'intl_only' : this.adjustForm.exposure_tier,
                    reason: this.adjustForm.reason
                });
                this.adjustModal = false;
                this.showToast('调级成功');
                await this.loadDevices();
            } catch (e) { this.showToast('调级失败: ' + e.message, 'error'); }
            finally { this.deviceBusy = false; }
        },

        async quickBlacklist(device) {
            if (!confirm('封禁设备 ' + device.device_id + ' 30 天？')) return;
            if (this.deviceBusy) return;
            this.deviceBusy = true;
            try {
                await this.apiFetch('/smart-route/device/adjust-trust', 'POST', {
                    device_id: device.device_id, user_id: device.user_id,
                    trust_level: 'blacklisted',
                    exposure_tier: 'intl_only',
                    reason: '管理员手动拉黑'
                });
                this.showToast('已加入黑名单');
                await this.loadDevices();
            } catch (e) { this.showToast('操作失败: ' + e.message, 'error'); }
            finally { this.deviceBusy = false; }
        },

        async quickUnblacklist(device) {
            if (!confirm('解除设备 ' + device.device_id + ' 的封禁？')) return;
            if (this.deviceBusy) return;
            this.deviceBusy = true;
            try {
                await this.apiFetch('/smart-route/blacklist/remove', 'POST', {
                    device_id: device.device_id, user_id: device.user_id,
                    reason: '管理员手动解除'
                });
                this.showToast('已解除黑名单');
                await this.loadDevices();
            } catch (e) { this.showToast('操作失败: ' + e.message, 'error'); }
            finally { this.deviceBusy = false; }
        },

        async forceUnbindDevice(device) {
            const reason = prompt('请输入管理员解绑原因（也会写入审计日志）：', '用户旧设备无法登入，管理员协助解绑');
            if (!reason?.trim()) return;
            if (!confirm('解绑设备 ' + device.device_id + '？此操作会立即释放该用户的设备名额，并清除信任档案与凭证。')) return;
            if (this.deviceBusy) return;
            this.deviceBusy = true;
            try {
                await this.apiFetch('/smart-route/device/force-unbind', 'POST', {
                    device_id: device.device_id, user_id: device.user_id,
                    reason
                });
                this.showToast('设备已解绑');
                if (this.detailModal) await this.refreshDetail();
                await this.loadDevices();
            } catch (e) { this.showToast('解绑失败: ' + e.message, 'error'); }
            finally { this.deviceBusy = false; }
        },

        async resetAccountDevices(account) {
            const email = account.user_email || ('#' + account.user_id);
            const tip = '确认重置账号 ' + email + ' 的设备登录？\n\n'
                + '这会立即注销该账号现有 APP 登录、停用全部设备并释放名额。'
                + '不会影响其他账号。用户需彻底关闭 APP 后，用密码手动登录一次。';
            if (!confirm(tip)) return;
            const reason = prompt('请输入重置原因（写入审计日志）：', '同一手机产生重复设备，管理员协助恢复登录');
            if (!reason?.trim()) return;
            if (this.deviceBusy) return;
            this.deviceBusy = true;
            try {
                const res = await this.apiFetch('/smart-route/device/reset-account', 'POST', {
                    user_id: account.user_id,
                    reason
                });
                const data = res.data || {};
                this.showToast('已重置设备档案 ' + (data.sr_devices_reset || 0)
                    + ' 台、登录记录 ' + (data.user_devices_reset || 0) + ' 条');
                if (this.detailModal) this.detailModal = false;
                await this.loadDevices();
            } catch (e) { this.showToast('重置失败: ' + e.message, 'error'); }
            finally { this.deviceBusy = false; }
        },

        // Send exactly the previewed conditions and token once. Never replay a rejected deletion.
        async confirmedPurge(url, body, scope) {
            const {data} = await this.apiFetch(url, 'POST', {...body, dry_run: true});
            const count = data.estimated_affected;
            if (count === 0 || data.purged === 0 || (data.sr_purged === 0 && data.user_devices_purged === 0)) {
                this.showToast('没有符合条件的记录');
                return null;
            }
            if (data.dry_run !== true || !Number.isInteger(count) || count < 0 || !data.confirm_token) {
                throw new Error('预览结果不完整，已停止操作');
            }
            if (!confirm(scope + '\n\n预计影响 ' + count + ' 条记录。删除后不可恢复，确认继续吗？')) return null;
            return this.apiFetch(url, 'POST', {...body, confirm_token: data.confirm_token});
        },

        async purgeDevices(path, body, scope) {
            if (this.deviceBusy) return;
            this.deviceBusy = true;
            try {
                const res = await this.confirmedPurge('/smart-route/device/' + path, body, scope);
                if (!res) return;
                this.showToast('已清理设备档案 ' + res.data.sr_purged + ' 台、登录记录 ' + res.data.user_devices_purged + ' 条');
                this.detailModal = false;
                await this.loadDevices();
            } catch (e) { this.showToast('清理失败 · ' + e.message, 'error'); }
            finally { this.deviceBusy = false; }
        },

        purgeSingleDevice(device) {
            if (device.status !== 0) { this.showToast('请先解绑设备', 'error'); return; }
            return this.purgeDevices('purge-unbound', {
                user_id: device.user_id, device_id: device.device_id, reason: '管理员手动清理已解绑设备'
            }, '删除账号 #' + device.user_id + ' 下设备 ' + device.device_id + ' 的档案、信任、会话和行为记录。');
        },

        purgeAccountUnbound(account) {
            return this.purgeDevices('purge-unbound', {
                user_id: account.user_id, reason: '管理员清理账号已解绑设备'
            }, '删除账号 ' + (account.user_email || '#' + account.user_id) + ' 下全部已解绑设备的历史记录。');
        },

        bulkPurgeAllUnbound() {
            return this.purgeDevices('bulk-purge', {
                mode: 'unbound', reason: '管理员清理所有已解绑设备'
            }, '删除所有账号下已解绑设备的历史记录，不受当前筛选条件限制。');
        },

        bulkPurgeInactive() {
            const days = prompt('解绑并删除超过多少天未活跃的设备？请输入 1 到 365 的整数。', '15');
            if (days === null) return;
            const d = Number(days);
            if (!/^\d+$/.test(days.trim()) || d < 1 || d > 365) { this.showToast('请输入 1 到 365 的整数', 'error'); return; }
            return this.purgeDevices('bulk-purge', {
                mode: 'inactive', inactive_days: d, reason: '管理员清理 ' + d + ' 天未活跃设备'
            }, '对所有账号解绑并清理超过 ' + d + ' 天未活跃的设备，跳过缺少活跃时间的记录。此操作不受当前筛选条件限制。');
        },

        refreshDetail() {
            if (this.detailData?.device) return this.showDeviceDetail(this.detailData.device);
        },

        // ===== 审计日志 =====
        loadAuditLogs() {
            const params = new URLSearchParams({page: this.auditPage, per_page: 30});
            if (this.auditFilterStart && this.auditFilterEnd && this.auditFilterStart > this.auditFilterEnd) {
                this.operationReads.audit.seq++;
                this.operationReads.audit.busy = this.operationReads.audit.ready = false;
                this.operationReads.audit.error = '请将开始日期设在结束日期之前或同一天';
                return;
            }
            if (this.auditFilterAction) params.set('action', this.auditFilterAction);
            if (this.auditFilterSearch.trim()) params.set('search', this.auditFilterSearch.trim());
            if (this.auditFilterStart) params.set('start_date', this.auditFilterStart);
            if (this.auditFilterEnd) params.set('end_date', this.auditFilterEnd);
            return this.readList('audit', 'audit-logs?' + params, data => {
                const last = Math.max(1, Math.ceil(data.total / 30));
                if (this.auditPage > last) { this.auditPage = last; this.loadAuditLogs(); return; }
                this.auditLogs = data.items;
                this.auditTotal = data.total;
            });
        },

        resetAuditFilter() {
            this.auditFilterAction = '';
            this.auditFilterSearch = '';
            this.auditFilterStart = '';
            this.auditFilterEnd = '';
            this.auditPage = 1;
            this.loadAuditLogs();
        },

        openAuditPurge() {
            this.auditPurgeActions = ['device.register'];
            this.auditPurgeKeepUnbind = true;
            this.auditPurgeBeforeDays = '';
            this.auditPurgeModal = true;
        },

        buildAuditPurgeBody() {
            const body = {};
            if (this.auditPurgeActions.length) body.actions = [...this.auditPurgeActions];
            if (this.auditPurgeKeepUnbind) body.keep_actions = ['device.user_unbind', 'device.force_unbind'];
            const raw = String(this.auditPurgeBeforeDays).trim();
            if (raw) {
                if (!/^\d+$/.test(raw) || Number(raw) < 1 || Number(raw) > 3650) {
                    throw new Error('保留天数应为 1 到 3650 的整数');
                }
                body.before_days = Number(raw);
            }
            if (!body.actions && !body.before_days) throw new Error('请至少选择一种操作或填写保留天数');
            return body;
        },

        async confirmAuditPurge() {
            if (this.auditPurging) return;
            this.auditPurging = true;
            try {
                const body = this.buildAuditPurgeBody();
                const labels = {'device.register':'注册设备', 'trust.auto_downgrade':'自动降级', 'trust.level_changed':'信任等级变更'};
                const scope = '删除所有账号的审计日志，不受列表筛选条件限制。\n'
                    + (body.actions ? body.actions.map(a => labels[a]).join('、') : '全部操作类型')
                    + (body.keep_actions ? '，保留解绑日志' : '')
                    + (body.before_days ? '，仅限 ' + body.before_days + ' 天前。' : '，不限时间。');
                const res = await this.confirmedPurge('/smart-route/audit-logs/purge',
                    {...body, reason:'管理员清理审计日志'}, scope);
                if (!res) return;
                this.showToast('已清理 ' + res.data.purged + ' 条日志');
                this.auditPurgeModal = false;
                this.auditPage = 1;
                await this.loadAuditLogs();
            } catch (e) {
                this.showToast('清理失败 · ' + e.message, 'error');
            } finally {
                this.auditPurging = false;
            }
        },

        // ==================== 自定义规则（Provider Package）====================
        loadPackages() {
            const qs = this.pkgFilterTier ? '?exposure_tier=' + encodeURIComponent(this.pkgFilterTier) : '';
            return this.readList('pkg', 'provider-package/list' + qs, data => this.pkgList = data);
        },

        resetPkgForm(force = false) {
            if (!force && this.packageDirty() && !confirm('放弃未保存的规则更改？')) return;
            this.packageEditor = false;
            this.pkgForm = { id: null, name: '', exposure_tier: this.pkgFilterTier || 'intl_only', provider_type: 'mihomo_proxy_provider', payload: '', enabled: 1 };
        },

        editPackage(p) {
            if (this.packageDirty() && !confirm('放弃未保存的规则更改？')) return;
            this.resetPkgForm(true);
            if (p) this.pkgForm = {
                id: p.id, name: p.name, exposure_tier: p.exposure_tier,
                provider_type: p.provider_type || 'mihomo_proxy_provider',
                payload: p.payload || '', enabled: Number(p.enabled)
            };
            this.packageEditor = true;
            this.packageSnapshot = JSON.stringify(this.pkgForm);
            this.$nextTick(() => this.$refs.packageName.focus());
        },

        async savePackage() {
            if (this.pkgSaving || !this.packageDirty()) return;
            if (!this.pkgForm.name.trim() || !this.pkgForm.payload.trim()) {
                this.showToast('请填写规则名称和内容', 'error'); return;
            }
            this.pkgSaving = true;
            try {
                await this.apiFetch('/smart-route/provider-package/save', 'POST', this.pkgForm);
                this.showToast('规则包已保存');
                if (this.pkgFilterTier) this.pkgFilterTier = this.pkgForm.exposure_tier;
                this.resetPkgForm(true);
                await this.loadPackages();
            } catch (e) { this.showToast('保存失败 · ' + e.message, 'error'); }
            finally { this.pkgSaving = false; }
        },

        async deletePackage(p) {
            if (this.pkgSaving) return;
            if (!confirm('删除规则包「' + p.name + '」？该包将退出合并，删除后不可恢复。')) return;
            this.pkgSaving = true;
            try {
                await this.apiFetch('/smart-route/provider-package/delete', 'POST', { id: p.id });
                this.showToast('规则包已删除');
                if (this.pkgForm.id === p.id) this.resetPkgForm(true);
                await this.loadPackages();
            } catch (e) { this.showToast('删除失败 · ' + e.message, 'error'); }
            finally { this.pkgSaving = false; }
        }
    };
}
</script>
</body>
</html>
