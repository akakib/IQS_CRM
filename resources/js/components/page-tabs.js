// In-page tabs for <x-tabs> with '#key' URLs: one panel at a time, the
// address keeps #key so a reload or a shared link opens the same tab.
export default function pageTabs(initial) {
    return {
        tab: initial,
        init() {
            let fromHash = location.hash.slice(1);
            // Saved a form on a tab (owner 2026-12-07): the page comes back on the same tab, not the first one.
            if (!fromHash) {
                try {
                    const back = JSON.parse(sessionStorage.getItem('iqs_tab_back'));
                    if (back && back.path === location.pathname + location.search && Date.now() - back.at < 15000) fromHash = back.hash;
                } catch (e) {}
            }
            if (fromHash && this.$root.querySelector(`a[href="#${CSS.escape(fromHash)}"]`)) {
                this.tab = fromHash;
                if (!location.hash) history.replaceState(null, '', '#' + fromHash);
            }
        },
        go(key) {
            this.tab = key;
            history.replaceState(null, '', '#' + key);
        },
    };
}
