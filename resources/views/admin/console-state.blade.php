groups: [
            {name:'日常管理', keys:['overview','devices','audit','runtime','audience']},
            {name:'路由与评级', keys:['ingress','rules','environment','upgrade','downgrade','first_open']},
            {name:'高级设置', keys:['device','provider','security','telemetry']}
        ],
        pages: {
            overview:    {name:'运行概览', note:'查看已绑定设备、入口层级和上报队列。', icon:'M3 3h8v8H3z M15 3h6v8h-6z M3 15h8v6H3z M15 15h6v6h-6z'},
            devices:     {name:'账号与设备', note:'按账号查找设备，查看评级原因，处理封禁与解绑。', icon:'M13 17H3V5h14v3 M1 20h11 M15 10h7v10h-7z'},
            audit:       {name:'审计日志', note:'追溯设备、信任等级和后台操作记录。', icon:'M6 3h12v18H6z M9 8h6 M9 12h6 M9 16h3'},
            runtime:     {name:'运行状态', note:'查看节点清单请求、缓存和上报处理情况。', icon:'M2 13h5l3-9 4 16 3-7h5'},
            audience:    {name:'版本与设备分布', note:'按最近活跃时间筛选，查看 App 版本、系统和地区分布。', icon:'M3 4v16h18 M8 16v-5 M13 16V6 M18 16V9'},
            ingress:     {name:'节点入口', note:'管理节点映射、共用入口池和全局兜底。', icon:'M3 6h18l-4-4 M21 18H3l4 4', sections:['global_ingress']},
            rules:       {name:'自定义规则', note:'按入口层级维护下发给客户端的规则包。', icon:'M8 7l-5 5 5 5 M16 7l5 5-5 5 M14 4l-4 16'},
            environment: {name:'网络与入口层级', note:'设置各网络环境的入口范围，管理蜂窝网络直通。', icon:'M3 8q9-9 18 0 M6 12q6-6 12 0 M9 16q3-3 6 0 M12 19v1', sections:['environment','cellular_bypass']},
            upgrade:     {name:'行为评级', note:'设置评估范围和各入口层级的升级条件。', icon:'M3 19l7-8 4 3 7-9 M15 5h6v6', sections:['evaluation','fast_check','upgrade_public_intl','upgrade_domestic_limited','upgrade_domestic_sensitive']},
            downgrade:   {name:'降级与异常测速', note:'查看异常测速处理方式，设置降级和冷却条件。', icon:'M3 5l7 8 4-3 7 9 M15 19h6v-6', sections:['downgrade']},
            first_open:  {name:'节点检测', note:'配置 App 首次打开与日常使用时的节点检测策略。', icon:'M3 18a10 10 0 1 1 18 0H3z M12 14l5-5', sections:['first_open']},
            device:      {name:'新设备注册', note:'调整新设备的注册限制，查看套餐配额说明。', icon:'M17 8V3H5v18h12v-4 M14 12h8 M18 8v8 M10 18h2', sections:['device']},
            provider:    {name:'规则下发与验签', note:'管理拉取规则包的授权、编码和请求验签。', icon:'M12 3l9 5v9l-9 5-9-5V8z M3 8l9 5 9-5 M12 13v9', sections:['provider']},
            security:    {name:'请求安全', note:'设置请求限制、防重放与证书指纹。', icon:'M12 2l8 4v5q0 7-8 11-8-4-8-11V6z M8 12l3 3 5-6', sections:['security']},
            telemetry:   {name:'上报与缓存', note:'调整会话校验、队列处理与缓存时间。', icon:'M3 8h8 M15 8h6 M3 16h4 M11 16h10 M11 5h4v6h-4z M7 13h4v6H7z', sections:['telemetry','performance']},
        },
        reads: {},
        audience: {dimensions:{}},
        days: 0,
        baseline: {},
        saveErrors: {},
        partialSave: false,
        toastTimer: null,

        init() {
            // Alpine calls init() once when it creates the component.
            this.navigate();
            window.addEventListener('hashchange', () => this.navigate());
            window.addEventListener('beforeunload', event => {
                if (this.saving || this.hasOperationEdits() || Object.keys(this.pages).some(k=>this.dirty(k))) {
                    event.preventDefault();
                    event.returnValue = '';
                }
            });
        },

        get page() { return this.pages[this.tab]; },
        get isSettings() { return this.tab!=='ingress' && !!this.page.sections; },
        get requests() {
            if (this.tab==='overview') return ['overview','runtime','config'];
            if (this.page.sections) return ['config'];
            return ['runtime','audience'].includes(this.tab) ? [this.tab] : [];
        },
        navigate() {
            const key = location.hash.slice(1);
            this.tab = Object.prototype.hasOwnProperty.call(this.pages,key) ? key
                : location.pathname.endsWith('/app-audience') ? 'audience' : 'overview';
            window.scrollTo(0,0);
            this.$nextTick(() => {
                const nav = document.querySelector('.rail nav');
                const item = nav.querySelector('.selected');
                if (item) item.scrollIntoView({block:'nearest'});
            });
            this.refresh();
            switch (this.tab) {
                case 'devices': this.loadDevices(); break;
                case 'audit': this.loadAuditLogs(); break;
                case 'ingress': this.loadPools(); this.loadIngressServers(); break;
                case 'rules': this.loadPackages(); break;
            }
        },
        refresh() {
            for (const name of this.requests) {
                if (name!=='config' || !this.loaded || this.tab==='overview') this.read(name);
            }
        },
        ready(name) { return !!this.reads[name]?.time; },
        async read(name) {
            if (name==='config' && (this.saving || this.reads.config?.loading)) return;
            const path = {config:'/smart-route/fetch', overview:'/smart-route/overview',
                runtime:'/smart-route/runtime/status', audience:'/stat/getAppAudience?limit=15&days='+Number(this.days)};
            this.reads[name] = {loading:true, error:'', time:''};
            const state = this.reads[name];
            try {
                const {data} = await this.apiFetch(path[name]);
                if (this.reads[name] !== state) return;
                const required = {
                    overview:['total_devices','active_devices_24h','trust_distribution','tier_distribution'],
                    config: Object.keys(this.cfg),
                    runtime:['manifest','ingress','device_touch','telemetry_queue','series'],
                    audience:['total_devices','dimensions']
                };
                if (required[name].some(key=>data[key]==null)) throw new Error('服务端返回的数据不完整，请检查后台版本');
                if (name==='config') {
                    // Merge untouched fields without discarding drafts when returning to the overview.
                    const baseline = this.copy(data);
                    if (this.loaded) {
                        for (const section of Object.keys(this.cfg)) {
                            for (const [field,value] of Object.entries(this.cfg[section])) {
                                if (JSON.stringify(value)!==JSON.stringify(this.baseline[section][field])) {
                                    data[section][field]=value;
                                }
                            }
                        }
                    }
                    this.baseline = baseline;
                    this.cfg = data;
                    this.loaded = true;
                } else this[name] = data;
                state.time = new Date().toLocaleTimeString('zh-CN',{hour12:false});
            } catch (e) {
                state.error = e.message;
            } finally {
                state.loading = false;
            }
        },
        loadRuntimeStatus() { return this.read('runtime'); },
        num(value) { return value == null ? '—' : Number(value).toLocaleString('zh-CN'); },
        metric(name, value) { return this.ready(name) ? this.num(value) : '—'; },
        percent(count,total) { return total ? (count/total*100).toFixed(1)+'%' : '0%'; },
        queueLabel() {
            if (!this.ready('runtime')) return '未读取';
            const h = this.runtime.queue_health;
            if (!h) return '未提供监测数据';
            if (h.status==='healthy' && h.failed_1h>0) return '近 1 小时有失败';
            if (h.status==='healthy' && !h.enqueued_5m && !h.processed_5m) return '近 5 分钟无活动';
            return {healthy:'未发现积压异常',sync_driver:'同步处理',degraded:'需检查',down:'疑似停滞'}[h.status] || '无法判断';
        },
        queueTone() {
            const h = this.runtime.queue_health;
            if (!this.ready('runtime') || !h) return '';
            if (h.status==='down') return 'bad';
            if (h.failed_1h>0 || ['degraded','unknown'].includes(h.status)) return 'warn';
            return h.status==='healthy' && h.processed_5m>0 ? 'ok' : '';
        },
        ineffectiveFastCheck(rule) {
            if (!Number(rule?.enabled)) return false;
            const destinations = Number(rule.check_destinations) && rule.distinct_destinations>0;
            const activity = (Number(rule.check_traffic) && rule.effective_bytes_mb>0)
                || (Number(rule.check_sessions) && rule.stable_sessions>0);
            return !destinations || !activity;
        },
        edited(key) {
            return this.dirty(key) || (key==='ingress' && (this.mappingDirty() || this.poolDirty()))
                || (key==='rules' && this.packageDirty());
        },
        filterDevices(tier='',trust='') {
            this.deviceSearch=''; this.deviceShowUnbound=false;
            this.deviceFilterTier=tier; this.deviceFilterTrust=trust; this.devicePage=1;
        },
        copy(value) { return JSON.parse(JSON.stringify(value)); },
        dirty(key) {
            return this.loaded && (this.pages[key].sections || []).some(section=>
                JSON.stringify(this.cfg[section])!==JSON.stringify(this.baseline[section]));
        },
        resetPage() {
            if (this.saving || !this.dirty(this.tab)) return;
            if (!window.confirm('撤销本页未保存的配置更改？')) return;
            for (const section of this.page.sections) this.cfg[section] = this.copy(this.baseline[section]);
            this.saveErrors[this.tab]='';
        },
        async savePage() {
            const key = this.tab;
            if (!this.partialSave || this.saving || this.reads.config?.loading || !this.dirty(key)) return;
            const body = {};
            for (const section of this.page.sections) {
                for (const [field,value] of Object.entries(this.cfg[section])) {
                    if (JSON.stringify(value)===JSON.stringify(this.baseline[section][field])) continue;
                    (body[section] ||= {})[field] = value;
                }
            }
            for (const el of this.$root.querySelectorAll('input,select,textarea')) {
                const attr = el.getAttributeNames().find(a=>a.startsWith('x-model'));
                const [root,section,field] = (attr && el.getAttribute(attr) || '').split('[')[0].split('.');
                if (root==='cfg' && body[section] && (!field || field in body[section]) && !el.checkValidity()) {
                    const details = el.closest('details');
                    if (details) details.open=true;
                    el.reportValidity();
                    this.saveErrors[key]='请检查输入值是否在允许范围内。';
                    return;
                }
            }
            if (body.cellular_bypass && Number(this.cfg.cellular_bypass.enabled) &&
                !window.confirm('蜂窝直通会跳过正常行为评级。确认按所选层级直通？')) return;
            this.saving = true;
            this.saveErrors[key]='';
            let sent=false;
            try {
                await this.apiFetch('/smart-route/save', 'POST', body);
                sent=true;
                const {data} = await this.apiFetch('/smart-route/fetch');
                for (const [section,fields] of Object.entries(body)) {
                    for (const [field,value] of Object.entries(fields)) {
                        const got = data[section]?.[field];
                        const expected = section==='global_ingress' && field.endsWith('_port') && !value ? 0 : value;
                        if (got===undefined || (Array.isArray(expected) ? JSON.stringify(got)!==JSON.stringify(expected) : String(got)!==String(expected).trim())) {
                            throw new Error('读回的 '+section+'.'+field+' 与输入值不一致。请刷新核对。');
                        }
                    }
                }
                for (const section of Object.keys(body)) {
                    this.baseline[section]=this.copy(data[section]);
                    this.cfg[section]=data[section];
                }
                this.showToast(this.pages[key].name+'已保存并核对');
            } catch (e) {
                this.saveErrors[key]=(sent?'已提交，未能核对。':'保存未确认。')+e.message;
                this.showToast(this.saveErrors[key], 'error');
            } finally {
                this.saving=false;
            }
        },
        showToast(msg, type='success') {
            clearTimeout(this.toastTimer);
            this.toast = {show:true,msg,type};
            this.toastTimer = setTimeout(()=>this.toast.show=false,type==='error'?7000:3200);
        },
