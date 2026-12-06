// Local browser smoke test. Requires playwright-core, Edge, the test site URL
// (ending in /smart-route) and a file containing that site's admin token.
// POSTs are intercepted. Pass --lab-write ONLY for a disposable database.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require('playwright-core');

async function main(url,tokenFile,mode) {
    const target=new URL(url);
    assert.equal(target.hostname,'127.0.0.1');
    assert.ok(target.pathname.endsWith('/smart-route'));
    const write=mode==='--lab-write';
    const browser=await chromium.launch({channel:process.env.BROWSER_CHANNEL || 'msedge'});
    try {
        const guest=await browser.newPage();
        await guest.goto(url);
        await guest.getByRole('link',{name:'去主后台登录 ↗'}).waitFor();
        assert.equal(await guest.locator('[role=alert]:visible').count(),0);
        assert.ok(await guest.locator('.kpis').isHidden());
        await guest.close();
        const p=await browser.newPage({viewport:{width:1440,height:920}});
        p.setDefaultTimeout(12000);
        let calls=[], errors=[], saves=[], fault='';
        p.on('pageerror',e=>errors.push(e.message));
        p.on('dialog',dialog=>dialog.accept());
        await p.addInitScript(({origin,t})=>{
            if (location.origin===origin) localStorage.setItem('authorization',t);
            window.vm=()=>Alpine.$data(document.querySelector('.console'));
        },{origin:target.origin,t:fs.readFileSync(tokenFile,'utf8').trim()});
        await p.route('**/*',async route=>{
            const req=route.request(), u=new URL(req.url());
            if (u.origin!==target.origin) return route.abort();
            if (u.pathname.startsWith('/api/')) calls.push(u.pathname);
            if (req.method()==='POST' && u.pathname.endsWith('/smart-route/save')) {
                saves.push(req.postDataJSON());
                if (fault==='false-ok') return route.fulfill({json:{data:true}});
                if (write) return route.continue();
            }
            if (req.method()!=='GET') return route.abort();
            if (fault==='overview' && u.pathname.endsWith('/overview')) return route.fulfill({status:503,json:{message:'维护中'}});
            if (fault==='auth' && u.pathname.endsWith('/fetch')) return route.fulfill({status:403,json:{}});
            if (fault==='old' && u.pathname.endsWith('/fetch')) {
                const resp=await route.fetch();
                const headers=resp.headers();
                delete headers['x-smartroute-partial-save'];
                return route.fulfill({response:resp,headers});
            }
            return route.continue();
        });
        const settle=()=>p.waitForFunction(()=>window.Alpine && document.querySelector('.console') &&
            vm().requests?.every(k=>vm().reads[k]&&!vm().reads[k].loading) &&
            !Object.values(vm().operationReads).some(s=>s.busy) && !vm().saving);
        const go=async key=>{
            if(p.viewportSize().width<=860) await p.locator('.mobile-nav').selectOption(key);
            else await p.locator('nav a[href="#'+key+'"]').click();
            await p.waitForFunction(k=>vm().tab===k,key);
            await settle();
        };
        await p.goto(url);
        await settle();
        assert.equal(calls.length,3,'initial reads must be lazy and run once');
        const pages=await p.evaluate(()=>Object.keys(vm().pages));
        for (const width of [1440,980,390,320]) {
            await p.setViewportSize({width,height:width>1000?920:844});
            for (const key of pages) {
                await go(key);
                const status=await p.evaluate(()=>({
                    fits:document.documentElement.scrollWidth<=innerWidth,
                    title:document.querySelector('h1').textContent===vm().page.name,
                    errors:[...document.querySelectorAll('[role=alert]')].filter(el=>el.offsetWidth&&el.innerText.trim()).map(el=>el.innerText)
                }));
                assert.deepEqual(status,{fits:true,title:true,errors:[]},key+' at '+width+'px '+JSON.stringify(status));
                if (process.env.SCREEN_DIR && [390,1440].includes(width) && ['overview','devices','ingress','environment','upgrade','audience'].includes(key)) {
                    await p.screenshot({path:process.env.SCREEN_DIR+'/'+key+width+'.png',fullPage:key==='overview'});
                }
            }
        }
        await p.setViewportSize({width:1440,height:920});
        await go('overview');
        await p.locator('.dist-row').first().click();
        await p.waitForFunction(()=>vm().tab==='devices' && vm().deviceFilterTier==='intl_only');
        await settle();
        assert.ok(await p.evaluate(()=>vm().operationReads.device.ready));
        await go('device');
        const field=p.locator('[x-model\\.number="cfg.device.new_device_burst_threshold"]');
        const save=p.getByRole('button',{name:'保存本页'});
        const original=await field.inputValue(), next=original==='8'?'9':'8';
        await field.fill(next);
        await go('overview');
        await go('device');
        assert.equal(await field.inputValue(),next);
        fault='false-ok';
        await save.click(); await settle();
        assert.match(await p.locator('.save-panel').innerText(),/不一致/);
        assert.deepEqual(saves[0],{device:{new_device_burst_threshold:Number(next)}});
        assert.ok(await save.isEnabled());
        fault='';
        await p.getByRole('button',{name:'撤销更改'}).click();
        assert.equal(await field.inputValue(),original);
        if (write) {
            for (const [key,section,name] of [
                ['device','device','new_device_burst_threshold'],['upgrade','upgrade_public_intl','active_days'],
                ['downgrade','downgrade','cooldown_hours'],['first_open','first_open','max_probe_nodes'],
                ['provider','provider','grant_ttl_seconds'],['security','security','nonce_ttl_seconds'],
                ['telemetry','performance','manifest_ttl_seconds'],['environment','cellular_bypass','bypass_tier']
            ]) {
                await go(key);
                const select = key==='environment';
                const control=p.locator('[x-model'+(select?'':'\\.number')+'="cfg.'+section+'.'+name+'"]');
                await control.evaluate(el=>{const container=el.closest('details');if(container)container.open=true;});
                const old=await control.inputValue();
                const changed=select ? (old==='intl_only'?'public_intl':'intl_only') :
                    String(Number(old)+(Number(old)<Number(await control.getAttribute('max')) ? 1 : -1));
                for(const val of [changed,old]) {
                    if(select) await control.selectOption(val);
                    else await control.fill(val);
                    await save.click(); await settle();
                    assert.equal(await p.evaluate(k=>vm().saveErrors[k],key),'',key);
                    assert.equal(await control.inputValue(),val);
                    assert.ok(await save.isDisabled());
                }
            }
        }
        fault='overview';
        await go('overview');
        assert.equal(await p.locator('.kpi strong').first().innerText(),'—');
        assert.ok(await p.evaluate(()=>vm().loaded&&vm().ready('runtime')));
        fault='';
        await p.getByRole('button',{name:'重试'}).click(); await settle();
        assert.ok(await p.evaluate(()=>vm().ready('overview')));
        await p.goto(url.replace(/smart-route$/,'app-audience'));
        await settle();
        assert.ok(await p.evaluate(()=>vm().tab==='audience'&&vm().ready('audience')));
        fault='auth';
        await p.goto(url+'#device'); await settle();
        assert.ok(await field.isHidden());
        fault='old';
        await p.getByRole('button',{name:'重试'}).click(); await settle();
        assert.ok(await field.isDisabled());
        assert.deepEqual(errors,[]);
        console.log(pages.length+' pages × 4 sizes, draft, readback mismatch, failure/retry, legacy URL and permissions passed. Live saves: '+(saves.length-1));
    } finally { await browser.close(); }
}
main(...process.argv.slice(2)).catch(e=>{console.error(e);process.exitCode=1;});
