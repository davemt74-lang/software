// The standard member shell owns the drawer. Keep closed navigation out of
// the keyboard order at the same breakpoint as chat.css, even after resize.
(() => {
    const drawer = document.getElementById('chatSidebar');
    const toggle = document.getElementById('openChatSidebar');
    if (!drawer || !toggle) return;
    const narrow = matchMedia('(max-width: 820px)');
    const sync = () => {
        const expanded = narrow.matches && document.body.classList.contains('chat-nav-open');
        const hidden = narrow.matches && !expanded;
        if (hidden && drawer.contains(document.activeElement)) toggle.focus();
        drawer.inert = hidden;
        toggle.setAttribute('aria-expanded', String(expanded));
    };
    const close = () => {
        document.body.classList.remove('chat-nav-open');
        sync();
    };
    narrow.addEventListener('change', close);
    drawer.addEventListener('click', event => {
        if (narrow.matches && event.target.closest('a[href]')) close();
    });
    new MutationObserver(sync).observe(document.body, {attributes:true, attributeFilter:['class']});
    sync();
})();
