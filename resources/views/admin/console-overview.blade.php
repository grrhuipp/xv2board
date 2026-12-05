<section x-show="tab==='overview'">
    <div class="kpis">
        <a class="kpi" href="#devices" @click="filterDevices()">
            <span>已绑定设备</span><strong x-text="metric('overview', overview.total_devices)"></strong>
            <small>查看账号与设备 ↗</small>
        </a>
        <div class="kpi">
            <span>近 24 小时活跃</span><strong x-text="metric('overview', overview.active_devices_24h)"></strong>
            <small x-text="ready('overview') && overview.total_devices ? '占已绑定设备的 '+percent(overview.active_devices_24h,overview.total_devices) : '按最近活跃时间统计'"></small>
        </div>
        <a class="kpi" href="#devices" @click="filterDevices('', 'blacklisted')">
            <span>封禁设备</span><strong x-text="metric('overview', overview.trust_distribution.blacklisted)" :class="overview.trust_distribution.blacklisted>0 && 'attention'"></strong>
            <small>筛选封禁设备 ↗</small>
        </a>
        <a class="kpi" href="#runtime">
            <span>上报队列待处理</span><strong x-text="metric('runtime', runtime.telemetry_queue.pending_batches)"></strong>
            <small>批次 · 查看队列状态 ↗</small>
        </a>
    </div>

    <div class="status-line">
        <a href="#runtime">上报队列 <b :class="queueTone()" x-text="queueLabel()"></b></a>
        <a href="#environment">蜂窝直通 <b :class="ready('config') && Number(baseline.cellular_bypass.enabled) ? 'warn' : ''" x-text="!ready('config')?'未读取':Number(baseline.cellular_bypass.enabled)?'已开启 · '+exposureTierShort(baseline.cellular_bypass.bypass_tier):'已关闭'"></b></a>
        <a href="#ingress">全局兜底 <b x-text="!ready('config')?'未读取':Number(baseline.global_ingress.fallback_enabled)?'已开启':'已关闭'"></b></a>
    </div>
    <a class="notice policy-note" href="#upgrade" x-show="ready('config') && ineffectiveFastCheck(baseline.fast_check)">
        <span>行为评级的快速检查已开启，但当前条件不会触发。</span><b>检查条件 →</b>
    </a>
    <a class="notice policy-note" href="#provider" x-show="ready('config') && !Number(baseline.provider.brokered_fetch_enabled)">
        <span>规则包设为直接链接，服务端尚未提供下载地址。</span><b>检查下发方式 →</b>
    </a>
    <div class="distribution" x-show="ready('overview')">
        <section class="card">
            <h2>设备入口层级</h2>
            <p>按设备记录的层级统计，点击可查设备。</p>
            <template x-for="o in tierOptions" :key="o.value">
                <a href="#devices" @click="filterDevices(o.value)" class="dist-row">
                    <span><em x-text="exposureTierShort(o.value)"></em> <span x-text="o.label"></span></span>
                    <div class="track"><i :style="{width:percent(overview.tier_distribution[o.value],overview.total_devices)}"></i></div>
                    <b x-text="num(overview.tier_distribution[o.value])"></b>
                    <small x-text="percent(overview.tier_distribution[o.value],overview.total_devices)"></small>
                </a>
            </template>
            <a href="#ingress" class="console-link">配置节点入口 →</a>
        </section>
        <section class="card trust">
            <h2>设备信任等级</h2>
            <p>信任等级与入口层级分别统计。</p>
            <template x-for="key in ['untrusted','observe','basic','trusted','blacklisted']" :key="key">
                <a href="#devices" @click="filterDevices('',key)" class="dist-row">
                    <span x-text="trustLevelLabel(key)"></span>
                    <div class="track"><i :class="key==='blacklisted' && 'banned'" :style="{width:percent(overview.trust_distribution[key],overview.total_devices)}"></i></div>
                    <b x-text="num(overview.trust_distribution[key])"></b>
                    <small x-text="percent(overview.trust_distribution[key],overview.total_devices)"></small>
                </a>
            </template>
        </section>
    </div>
    <div class="shortcuts">
        <template x-for="key in ['devices','audit','audience']" :key="key">
            <a :href="'#'+key"><svg viewBox="0 0 24 24" aria-hidden="true"><path :d="pages[key].icon"/></svg>
                <b x-text="pages[key].name"></b><span>→</span>
            </a>
        </template>
    </div>
</section>
<section x-show="tab==='audience' && ready('audience')">
    <div class="status-line">统计范围内有 <strong x-text="num(audience.total_devices)"></strong> 台已绑定设备。各项显示前 15 名，占比按全部统计设备计算。</div>
    <p class="notice" x-show="!audience.geo_available">IP 归属地库不完整，地区和运营商可能显示为未知。请检查 v4.xdb 和 v6.xdb。</p>
    <div class="distribution">
        <template x-for="[key,name] in Object.entries({versions:'App 版本',os_types:'操作系统',brands:'设备品牌',os_versions:'系统版本',regions:'IP 归属地',isps:'运营商'})" :key="key">
            <section class="card">
                <h2 x-text="name"></h2>
                <p x-show="!audience.dimensions[key]?.length">当前范围暂无数据</p>
                <template x-for="row in audience.dimensions[key]||[]" :key="row.name">
                    <div class="dist-row audience-row">
                        <span x-text="row.name"></span>
                        <div class="track"><i :style="{width:percent(row.count,audience.total_devices)}"></i></div>
                        <b x-text="num(row.count)"></b><small x-text="percent(row.count,audience.total_devices)"></small>
                    </div>
                </template>
            </section>
        </template>
    </div>
</section>
