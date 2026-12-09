<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>安装设备试点评级</title>
    <link href="/assets/admin/smart-route.css?v={{filemtime(public_path('assets/admin/smart-route.css'))}}" rel="stylesheet">
    <script defer src="/assets/admin/alpine-3.14.3.min.js"></script>
    <style>
        [x-cloak]{display:none!important}body{margin:0;background:#f6f8fb;color:#192a45}.policy{box-sizing:border-box;max-width:68rem;margin:auto;padding:1.25rem;font:15px/1.6 system-ui,sans-serif}
        .policy h1{font-size:1.8rem}.policy h2{font-size:1.15rem;margin:0 0 .6rem}.policy .card{margin:1rem 0}
        .policy .row{display:flex;flex-wrap:wrap;gap:.75rem;align-items:end}.policy label{display:grid;grid-template-columns:minmax(0,1fr);gap:.25rem}.policy label.check{display:flex;align-items:center}
        .policy input:not([type=checkbox]),.policy select,.policy textarea{border:1px solid #94a3b8;border-radius:.4rem;padding:.4rem;color:inherit;background:white;max-width:100%}
        .policy fieldset,.policy label{min-width:0;max-width:100%}.policy input,.policy select,.policy textarea{box-sizing:border-box}
        .policy input[type=number]{width:9rem}.policy .scroll{overflow-x:auto}.policy th,.policy td{text-align:left;padding:.35rem}
        .policy .item{border-top:1px solid #dbe3ed;padding:.75rem 0}.policy .message{white-space:pre-wrap}.policy button:disabled{opacity:.55}
        .policy pre{white-space:pre-wrap;overflow-wrap:anywhere}
        .policy .preview-table{border-collapse:collapse;table-layout:fixed;width:100%;max-width:40rem}
        .preview-table th:first-child{width:3rem}.preview-table td,.preview-table th{border-bottom:1px solid #dbe3ed;vertical-align:top}
    </style>
</head>
<body>
<main class="policy" x-data="deviceTrustPolicy()" x-init="load(); loadRegistrationSettings(); @if($source_enabled) loadSourceSettings() @endif">
    <a href="/{{$secure_path}}/smart-route#upgrade">← 返回 App 行为评级</a>
    <h1>安装设备试点评级</h1>
    <p>评级依照节点上报的真实使用记录。门槛修改立即用于下一次评估，分组和计分口径修改从新规则生效起使用。</p>
    <div class="message" role="status" aria-live="polite" x-text="status"></div>
    <noscript>请启用 JavaScript 以读取管理员设置。</noscript>
    <template x-if="settings">
    <form x-ref="policyDraft" @submit.prevent="save()" @input="if ($event.target.matches('textarea')) invalidatePreview()">
        <fieldset :disabled="busy" style="border:0;padding:0">
        <section class="card">
            <h2>评估范围</h2>
            <label class="check"><input type="checkbox" x-model="settings.enabled"> 启用试点评级和节点分类</label>
            <div class="row">
                <label>回看天数<input type="number" required min="1" max="366" x-model.number="settings.window_days"></label>
                <label>阅读宽限（秒）<input type="number" required min="0" max="86400" x-model.number="settings.reading_grace_seconds"></label>
                <label>单日活跃上限（秒）<input type="number" required min="0" max="86400" x-model.number="settings.daily_active_cap_seconds"></label>
            </div>
            <small>单日活跃上限填 0 可取消上限。</small>
        </section>
        <section class="card">
            <h2>升级门槛</h2>
            <p>满足该等级启用的全部条件才能领到对应入口。条件填 0 可跳过该项。</p>
            <div class="scroll"><table><thead><tr><th>等级</th><th>使用日</th><th>服务数</th><th>有效流量（字节）</th><th>活跃时长（秒）</th></tr></thead><tbody>
                <template x-for="tier in tiers" :key="tier"><tr>
                    <td><label class="check"><input type="checkbox" x-model="settings.tiers[tier].enabled"><span x-text="tier"></span></label></td>
                    <template x-for="col in columns" :key="col.key"><td>
                        <input type="number" required min="0" :max="col.max" :aria-label="tier+' '+col.name" x-model.number="settings.tiers[tier][col.key]">
                    </td></template>
                </tr></template>
            </tbody></table></div>
        </section>
        <section class="card" x-data="deviceTrustGroupOrder()" x-init="$watch('settings.groups', () => clearOrder())" @input="clearOrder()">
            <h2>服务分组与灰名单</h2>
            <p>同组域名和 IP 按一个服务统计。域名匹配其子域，多个规则命中时取最长匹配。权重填 0 即加入零计分灰名单。</p>
            <p>域名和 IP 可以换行或用逗号分隔。国际化域名请填 Punycode，例如 xn--bcher-kva.example。</p>
            <template x-for="(group, i) in settings.groups" :key="i"><div class="item">
                <div class="row">
                    <label>名称<input required maxlength="100" x-model="group.name" placeholder="YouTube"></label>
                    <label>固定标识<input required maxlength="64" pattern="[a-z][a-z0-9_-]*" x-model="group.key" placeholder="youtube"></label>
                    <label>计分权重（%）<input type="number" required min="0" max="100" x-model.number="group.weight_percent"></label>
                </div>
                <div class="row">
                    <label>域名，每行一个<textarea rows="3" :value="group.domains.join('\n')" @change="group.domains=lines($event.target.value)" placeholder="youtube.com"></textarea></label>
                    <label>IP，每行一个<textarea rows="3" :value="group.ips.join('\n')" @change="group.ips=lines($event.target.value)"></textarea></label>
                    <button type="button" class="btn-back" @click="settings.groups.splice(i,1)">移除分组</button>
                </div>
            </div></template>
            <button type="button" class="btn-back" @click="settings.groups.push({name:'',key:'',weight_percent:100,domains:[],ips:[]})">添加服务分组</button>
            <button type="button" class="btn-back" :disabled="checkingOrder" @click="checkOrder()">预览规则命中顺序</button>
            <p role="status" aria-live="polite" x-show="orderStatus" x-text="orderStatus"></p>
            <template x-if="orderPairs.length"><ul>
                <template x-for="pair in orderPairs" :key="pair.first.domain"><li>
                    <span x-text="formatRule(pair.first)"></span> 优先于 <span x-text="formatRule(pair.then)"></span>
                </li></template>
            </ul></template>
        </section>
        <section class="card">
            <h2>试点入口</h2>
            <p>每行选择一个试点节点和一个等级。L0 未指定时使用该节点已配置的 L0 测试地址。跨等级的主机和端口需分开。域名别名、共用源站及旧订阅已公开的地址，请在部署时一并核对。</p>
            <template x-for="(entry, i) in settings.entries" :key="i"><div class="item row">
                <label>等级<select x-model="entry.tier"><option>L0</option><option>L1</option><option>L2</option><option>L3</option></select></label>
                <label>节点 ID<input type="number" required min="1" x-model.number="entry.node_id"></label>
                <label>公开入口域名或 IP<input required x-model="entry.host"></label>
                <label>端口<input type="number" required min="1" max="65535" x-model.number="entry.port"></label>
                <label>TLS SNI（可选）<input :value="entry.sni || ''" @input="entry.sni=$event.target.value.trim() || null"></label>
                <button type="button" class="btn-back" @click="settings.entries.splice(i,1)">移除入口</button>
            </div></template>
            <button type="button" class="btn-back" @click="settings.entries.push({tier:'L0',node_id:null,host:'',port:443,sni:null})">添加入口</button>
        </section>
        <div class="row">
            <button type="submit" class="btn-primary">保存设置</button>
            <a href="#install-rating">保存前预览单个安装</a>
            <button type="button" class="btn-back" @click="load()">重新读取</button>
            <small x-text="'设置修订 '+revision+' · 分类版本 '+ruleVersion"></small>
        </div>
        </fieldset>
    </form></template>
    <section class="card">
        <h2>同一安装注册新账号</h2>
        <p>按滚动时间窗口计算同一安装成功创建的 App 账号数。兼容模式允许旧 App 照常注册；强制模式下，注册新账号需要支持安装签名的 App。已有账号登录、网页注册和套餐设备名额各自沿用原规则。</p>
        <button type="button" class="btn-back" :disabled="registrationBusy" @click="loadRegistrationSettings()">重新读取注册设置</button>
        <p role="status" aria-live="polite" x-text="registrationStatus"></p>
        <template x-if="registrationPolicy"><form @submit.prevent="saveRegistrationSettings()">
            <fieldset class="row" :disabled="registrationBusy" style="border:0;padding:0">
                <label>新账号注册模式<select required x-model="registrationPolicy.settings.mode">
                    <option value="off">关闭安装注册限频</option>
                    <option value="compatible">兼容 · 仅对带安装签名的注册限频</option>
                    <option value="required">强制 · 所有 App 新注册均需安装签名</option>
                </select></label>
                <label>每个安装最多注册账号数<input type="number" required min="1" max="1000" step="1" x-model.number="registrationPolicy.settings.max_accounts"></label>
                <label>滚动窗口（分钟）<input type="number" required min="1" max="129600" step="1" x-model.number="registrationPolicy.settings.window_minutes"></label>
                <button type="submit" class="btn-primary">保存注册设置</button>
            </fieldset>
        </form></template>
    </section>
    @if($source_enabled)
    <section class="card">
        <h2>节点凭证共享</h2>
        <p>同一代密码从两个不同地区持续传输时，首次换发密码。新密码在复查期内再次命中时，该设备暂时只能领取 L0 入口。</p>
        <button type="button" class="btn-back" :disabled="sourceBusy" @click="loadSourceSettings()">读取共享设置</button>
        <p role="status" x-text="sourceStatus"></p>
        <template x-if="sourcePolicy"><form @submit.prevent="saveSourceSettings()"><fieldset class="row" :disabled="sourceBusy" style="border:0;padding:0">
            <label>连续重叠秒数<input type="number" min="2" max="60" required x-model.number="sourcePolicy.settings.min_overlap_seconds"></label>
            <label>复查期（秒）<input type="number" min="60" max="2592000" required x-model.number="sourcePolicy.settings.repeat_window_seconds"></label>
            <label>再次命中限级时长（秒）<input type="number" min="60" max="2592000" required x-model.number="sourcePolicy.settings.hold_seconds"></label>
            <button type="submit" class="btn-primary">保存共享设置</button>
        </fieldset></form></template>
    </section>
    @endif
    <section class="card" id="install-rating" x-show="settings" x-cloak>
        <h2>查看安装评级</h2>
        <form class="row" @submit.prevent="$event.submitter?.value === 'preview' ? previewDraft() : lookup()">
            <label style="width:32rem">安装指纹或 DVE 设备码<input required pattern="(DVE_)?[a-f0-9]{64}" maxlength="68" x-model="install" :disabled="checking" @input="rating=null; ratingStatus=''; invalidatePreview()"></label>
            <button type="submit" class="btn-back" :disabled="checking">查看评级</button>
            <button type="submit" value="preview" class="btn-back" :disabled="busy || checking || previewPending">预览草案评级</button>
        </form>
        <p>历史用量按采集时的分组和权重计算。保存设置后，下次评估会使用新门槛。</p>
        <p role="status" aria-live="polite" x-text="previewStatus"></p>
        <template x-if="comparison"><div>
            <h3>单安装评级预览</h3>
            <p x-text="'基于修订 '+comparison.revision+' · '+new Date(comparison.current.evaluated_at*1000).toLocaleString()"></p>
            <div class="scroll"><table class="preview-table">
                <thead><tr><th scope="col">等级</th>
                    <th scope="col" x-text="'现行设置 · '+comparison.current.tier"></th>
                    <th scope="col" x-text="'未保存草案 · '+comparison.preview.tier"></th>
                </tr></thead>
                <tbody><template x-for="tier in tiers" :key="tier"><tr>
                    <th scope="row" x-text="tier"></th>
                    <template x-for="side in ['current','preview']" :key="side"><td>
                        <span x-text="explain(comparison[side],tier,false)"></span>
                        <template x-if="shortfalls(comparison[side].levels[tier])"><div>
                            <small x-text="shortfalls(comparison[side].levels[tier])"></small>
                        </div></template>
                    </td></template>
                </tr></template></tbody>
            </table></div>
        </div></template>
        <p role="status" x-text="ratingStatus"></p>
        <template x-if="rating"><div>
            <p><strong x-text="'当前等级 '+rating.tier"></strong> <span x-text="' · 最近 '+rating.window_days+' 天'"></span></p>
            <p x-show="rating.device_id" style="overflow-wrap:anywhere" x-text="'已验证设备码 '+(rating.device_id || '')"></p>
            <p x-show="rating.hardware_conflict" role="alert" x-text="rating.hardware_conflict ? '设备码冲突：近期被 '+rating.hardware_takeovers+' 个不同安装接管，已拒绝 '+rating.hardware_conflict_detail.refusal_count+' 次自动恢复，最近一次 '+new Date(rating.hardware_conflict_detail.last_refused_at*1000).toLocaleString() : ''"></p>
            <p x-text="columns.map(c=>c.name+' '+rating.metrics[c.key]).join('　')"></p>
            <template x-for="tier in tiers" :key="tier"><p>
                <strong x-text="tier"></strong>
                <span x-text="explain(rating,tier)"></span>
                <small x-show="rating.legacy_days?.[tier]" x-text="'（含已验证旧记录 '+(rating.legacy_days?.[tier]||0)+' 天）'"></small>
            </p></template>
            <template x-if="rating.source_incidents?.length"><section>
                <h3>节点凭证共享记录</h3>
                <p x-show="rating.source_restriction" x-text="rating.source_restriction ? '重复异地并发，设备暂限 L0 至 '+new Date(rating.source_restriction.until*1000).toLocaleString() : ''"></p>
                <ul><template x-for="item in rating.source_incidents" :key="item.credential_id+'-'+item.generation"><li
                    x-text="new Date(item.occurred_at*1000).toLocaleString()+' · '+item.region_a+' / '+item.region_b+' · 重叠 '+item.overlap_seconds+' 秒 · '+(item.reason==='repeated_credential_sharing'?'再次换密并限级':'首次换密')"></li></template></ul>
            </section></template>
            <h3>人工限级</h3>
            <p x-text="rating.manual_restriction ? '已限制为 L0。原因：'+rating.manual_restriction.reason+'。'+(rating.manual_restriction.until ? '到期时间 '+new Date(rating.manual_restriction.until*1000).toLocaleString() : '长期有效。') : '当前无试点人工限级。'"></p>
            <form @submit.prevent="changeRestriction()" class="row">
                <label>操作原因<input required maxlength="300" x-model="reason"></label>
                <label x-show="!rating.manual_restriction">到期时间（可选，本地时间）<input type="datetime-local" x-model="until"></label>
                <button class="btn-back" type="submit" :disabled="checking || !reason.trim()" x-text="rating.manual_restriction ? '解除人工限级' : '限制到 L0'"></button>
            </form>
        </div></template>
    </section>
</main>
<script>
function deviceTrustGroupOrder() {
    return {
        orderPairs:[], orderStatus:'', orderRequest:0, checkingOrder:false,
        clearOrder() {
            this.orderRequest++;
            this.checkingOrder=false;
            this.orderPairs=[];
            this.orderStatus='';
        },
        formatRule(rule) { return rule.domain+'（'+rule.group+'，权重 '+rule.weight_percent+'%）'; },
        async checkOrder() {
            this.clearOrder();
            const request=this.orderRequest;
            this.checkingOrder=true;
            try {
                const result=await this.api('policy/group-precedence',{groups:this.settings.groups});
                if (request!==this.orderRequest) return;
                this.orderPairs=result.overlaps;
                this.orderStatus=this.orderPairs.length?'以下域名同时命中多条规则，左侧规则先匹配。':'当前分组之间没有重叠的域名规则。';
            } catch(e) { if(request===this.orderRequest) this.orderStatus=e.message; }
            finally { if(request===this.orderRequest) this.checkingOrder=false; }
        }
    };
}
function deviceTrustPolicy() {
    return {
        securePath: @json($secure_path), settings:null, revision:0, ruleVersion:1, status:'正在读取…',
        busy:false, tiers:['L1','L2','L3'], install:'', checking:false, rating:null, ratingStatus:'', reason:'', until:'',
        comparison:null, previewPending:false, previewStatus:'', previewRequest:0,
        sourcePolicy:null, sourceBusy:false, sourceStatus:'',
        registrationPolicy:null, registrationBusy:false, registrationStatus:'',
        columns:[{key:'days',name:'使用日',max:366},{key:'services',name:'服务数',max:1000000},
            {key:'bytes',name:'流量字节',max:9007199254740991},{key:'active_seconds',name:'活跃秒数',max:31622400}],
        lines(text) { return text.split(/[\r\n,，]+/).map(s=>s.trim()).filter(Boolean); },
        init() {
            this.$watch('settings', () => this.invalidatePreview());
        },
        explain(rating, tier, includeShortfall=true) {
            const level=rating.levels[tier];
            if(!rating.enabled) return '试点评级已关闭';
            if(level.reasons.includes('manual_device_restriction')) return '该安装已被人工限制到 L0';
            if(level.reasons.includes('repeated_credential_sharing')) return '新凭证再次出现异地并发，设备暂限 L0';
            if(!level.enabled) return '该等级已关闭';
            if(level.eligible) return '已符合条件';
            if(includeShortfall && level.reasons.includes('thresholds_not_met')) return this.shortfalls(level);
            if(level.reasons.includes('no_effective_usage')) return '等待有效使用记录';
            return '尚未达到门槛';
        },
        shortfalls(level) {
            return this.columns.filter(c=>level.shortfall[c.key]>0)
                .map(c=>c.name+'还需 '+level.shortfall[c.key]).join('，');
        },
        async api(path, data) {
            let auth=localStorage.getItem('authorization')||localStorage.getItem('auth_data');
            if(!auth) {
                const cookie=document.cookie.split(';').map(v=>v.trim()).find(v=>/^(authorization|auth_data)=/.test(v));
                if(cookie) auth=decodeURIComponent(cookie.slice(cookie.indexOf('=')+1));
            }
            if(!auth) throw new Error('请先登录主后台，再刷新本页。');
            const response=await fetch('/api/v1/'+this.securePath+'/device-trust/'+path,{
                method:data===undefined?'GET':'POST',cache:'no-store',
                headers:{'Accept':'application/json','Content-Type':'application/json',authorization:auth},
                body:data===undefined?undefined:JSON.stringify(data)
            });
            const json=await response.json().catch(()=>null);
            if(!response.ok || !json?.data) {
                const error=new Error(json?.message || '读取失败（HTTP '+response.status+'）');
                error.status=response.status;
                throw error;
            }
            return json.data;
        },
        invalidatePreview() {
            this.previewRequest++;
            this.previewPending=false; this.comparison=null; this.previewStatus='';
        },
        async previewDraft() {
            if(this.busy || this.checking || this.previewPending || !this.settings) return;
            this.invalidatePreview();
            if(!this.$refs.policyDraft.reportValidity()) {
                this.previewStatus='请先更正评级设置中标出的字段。'; return;
            }
            const request=this.previewRequest, revision=this.revision, install=this.install;
            this.previewPending=true; this.previewStatus='正在比较现行设置和草案…';
            try {
                const data=await this.api('install/'+encodeURIComponent(install)+'/rating/preview',{revision,settings:this.settings});
                if(request!==this.previewRequest) return;
                if(data.revision!==revision || data.current?.lookup_id!==install || data.preview?.lookup_id!==install) {
                    throw new Error('预览响应与当前安装或设置修订不符，请重新预览。');
                }
                this.comparison=data; this.previewStatus='';
            } catch(e) {
                if(request!==this.previewRequest) return;
                if(e.status===409) this.previewStatus='设置修订已更新。草案仍在本页，请保留所需修改后重新读取设置。';
                else if(e.status===422) this.previewStatus='草案未通过校验。'+e.message;
                else this.previewStatus=e.status>=500 ? '预览暂时不可用，请稍后重试。' : e.message;
            } finally {
                if(request===this.previewRequest) this.previewPending=false;
            }
        },
        apply(snapshot) { this.settings=snapshot.settings; this.revision=snapshot.revision; this.ruleVersion=snapshot.rule_version; },
        async load() {
            this.invalidatePreview();
            this.busy=true;
            try { this.apply(await this.api('policy')); this.status=''; }
            catch(e){ this.status=e.message; }
            finally { this.busy=false; }
        },
        async save() {
            this.invalidatePreview();
            this.busy=true;
            try {
                this.apply(await this.api('policy',{revision:this.revision,settings:this.settings}));
                this.status='设置已保存，修订 '+this.revision+'。'; this.rating=null;
            } catch(e){ this.status=e.message; }
            finally { this.busy=false; }
        },
        async loadSourceSettings() {
            this.sourceBusy=true; this.sourceStatus='';
            try { this.sourcePolicy=await this.api('source-settings'); }
            catch(e){ this.sourceStatus=e.message; }
            finally { this.sourceBusy=false; }
        },
        async loadRegistrationSettings() {
            this.registrationBusy=true;
            try { this.registrationPolicy=await this.api('registration-settings'); this.registrationStatus=''; }
            catch(e){ this.registrationStatus=e.message; }
            finally { this.registrationBusy=false; }
        },
        async saveRegistrationSettings() {
            this.registrationBusy=true;
            try {
                this.registrationPolicy=await this.api('registration-settings',this.registrationPolicy);
                this.registrationStatus='安装注册设置已保存，修订 '+this.registrationPolicy.revision+'。';
            } catch(e){ this.registrationStatus=e.message; }
            finally { this.registrationBusy=false; }
        },
        async saveSourceSettings() {
            this.sourceBusy=true;
            try {
                this.sourcePolicy=await this.api('source-settings',this.sourcePolicy);
                this.sourceStatus='凭证共享设置已保存。';
            } catch(e){ this.sourceStatus=e.message; }
            finally { this.sourceBusy=false; }
        },
        async lookup() {
            this.invalidatePreview();
            this.checking=true; this.rating=null; this.ratingStatus=''; this.reason=''; this.until='';
            try { this.rating=await this.api('install/'+this.install+'/rating'); }
            catch(e){ this.ratingStatus=e.message; }
            finally { this.checking=false; }
        },
        async changeRestriction() {
            if(!this.rating || this.checking || !this.reason.trim()) return;
            const id=this.rating.install_id;
            if(this.rating.lookup_id!==this.install) return;
            const restrict=!this.rating.manual_restriction;
            const until=restrict && this.until ? Math.floor(new Date(this.until).valueOf()/1000) : null;
            if(until!==null && !(until>Date.now()/1000)) { this.ratingStatus='请选择未来的到期时间。'; return; }
            if(!window.confirm('确认'+(restrict?'将该安装限制到 L0':'解除该安装的人工限级')+'？')) return;
            this.invalidatePreview();
            this.checking=true;
            try {
                await this.api('install/restriction',{install_id:id,restricted:restrict,reason:this.reason.trim(),until,revision:this.rating.restriction_revision});
                this.rating=null; this.reason=''; this.until='';
                this.rating=await this.api('install/'+this.install+'/rating');
                this.ratingStatus=restrict?'已限制到 L0。':'已解除人工限级。';
            } catch(e){ this.ratingStatus=e.message; }
            finally { this.checking=false; }
        }
    };
}
</script>
</body>
</html>
