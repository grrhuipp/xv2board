<div role="status" x-show="toast.show" x-transition.opacity :class="toast.type==='success'?'toast-success':'toast-error'" class="toast" x-text="toast.msg"></div>
    <aside class="rail">
        <a class="console-brand" href="#overview">
            <svg viewBox="0 0 32 32" width="34" height="34" aria-hidden="true"><rect width="32" height="32" rx="10" fill="#315ed3"/><path d="M9 23V11Q9 8 12 8H23M9 19Q10 16 14 16H21" stroke="white" stroke-width="2.4" fill="none"/><circle cx="9" cy="23" r="3" fill="white"/><circle cx="23" cy="8" r="3" fill="#7cf4da"/><circle cx="21" cy="16" r="2.5" fill="white"/></svg>
            <span>SmartRoute<small>{{$title}} · App 管理</small></span>
        </a>
        <nav aria-label="App 管理">
            <template x-for="group in groups" :key="group.name">
                <div class="nav-group">
                    <div class="nav-label" x-text="group.name"></div>
                    <template x-for="key in group.keys" :key="key">
                        <a :href="'#'+key" :class="tab===key && 'selected'" :aria-current="tab===key?'page':null">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path :d="pages[key].icon"/></svg>
                            <span x-text="pages[key].name"></span><i x-show="edited(key)" title="有未保存的配置"></i>
                        </a>
                    </template>
                </div>
            </template>
        </nav>
        <div class="rail-footer"><a :href="'/'+securePath">← 返回主后台</a><button @click="openHorizon()">队列监控 ↗</button></div>
        <select aria-label="切换页面" class="mobile-nav input-field" :value="tab" @change="location.hash=$event.target.value">
            <template x-for="group in groups" :key="group.name">
                <optgroup :label="group.name">
                    <template x-for="key in group.keys" :key="key">
                        <option :selected="key===tab" :value="key" x-text="pages[key].name+(edited(key)?' · 未保存':'')"></option>
                    </template>
                </optgroup>
            </template>
        </select>
    </aside>
