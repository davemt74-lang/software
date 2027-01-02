// Use the real PHP shell, member header, sidebar and navigation scripts. Stub
// the database permissions and serve only local files to the disposable page.
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';
import {fileURLToPath} from 'node:url';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)('playwright');

const root=fileURLToPath(new URL('../',import.meta.url));
const render = mode => execFileSync('php',['-r',`
    function current_user(){return ['id'=>9,'display_name'=>'Studio owner'];}
    function db(){return new PDO('sqlite::memory:');}
    function url($path){return '/cloud'.$path;}
    function e($value){return htmlspecialchars($value,ENT_QUOTES);}
    function has_permission(){return false;}
    function user_has_role(){return false;}
    function user_initials(){return 'SO';}
    function user_avatar_url(){return '';}
    function user_role_labels(){return ['Artist'];}
    function member_agent_voice_toggle_html(){return '';}
    function notification_recent(){return [];}
    function notification_unread_count(){return 0;}
    function csrf_token(){return 'fixture';}
    function vp3_phone_workspace_available_v1(){return $GLOBALS['argv'][1]==='phone';}
    function vp3_phone_workspace_button_v1(){throw new Exception('Inline phone on private page');}
    function vp3_phone_workspace_runtime_v1(){throw new Exception('Inline phone runtime on private page');}
    function member_navigation_menu_links(){
        $links=[['key'=>'music_workspace','url'=>url('/music-workspace.php')]];
        if($GLOBALS['argv'][1]!=='denied'){
            $links[]=['key'=>'vp3_builder','url'=>url('/vp3-builder.php?workspace=1')];
        }
        return $links;
    }
    $_SESSION=['music_workspace_id'=>1];
    require 'includes/vp3-builder-core.php';
    vp3b_page(['brand'=>'vp3','scope'=>'artist:12:workspace:2','actor'=>'9','title'=>'Studio 2',
        'workspaceId'=>2,'back'=>url('/music-workspace.php?workspace=2'),'publish'=>false,
        'endpoint'=>url('/api/vp3-builder.php?workspace=2'),'csrf'=>'fixture','releaseTitle'=>'']);
    if($_SESSION['music_workspace_id']!==1)throw new Exception('Active workspace changed');
`,mode],{cwd:root,encoding:'utf8'});

assert.doesNotMatch(render('denied'),/data-vp3-nav-key="vp3_builder"/);
assert.doesNotMatch(render('no-phone'),/data-phone-window-only/);
const html=render('phone');
assert.doesNotMatch(html,/data-phone-workspace-toggle|VP3_PHONE_WORKSPACE_V1=/);
const origin='https://builder.test/cloud/';
const scripts=['member-shell-v77.js','vp3-builder-navigation.js'];
const styles=['chat.css','chat-header-ui.css','member-page-scroll.css','agent-ui-v034.css','assets/vp3-builder/builder.css'];
const browser=await chromium.launch({executablePath:process.env.CHROMIUM_EXECUTABLE||process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
try {
    const page=await browser.newPage({viewport:{width:390,height:844}});
    const errors=[];
    page.on('pageerror',e=>errors.push(e.message));
    await page.route('**/*',route=>{
        const href=route.request().url();
        if(!href.startsWith(origin))return route.abort();
        const path=href.slice(origin.length).split('?')[0];
        if(path==='vp3-builder.php')return route.fulfill({body:html,contentType:'text/html'});
        if(scripts.includes(path)||styles.includes(path))return route.fulfill({body:readFileSync(root+path),
            contentType:scripts.includes(path)?'text/javascript':'text/css'});
        return route.fulfill({status:204});
    });
    await page.goto(origin+'vp3-builder.php?workspace=2');
    const sidebar=page.locator('#chatSidebar'),toggle=page.locator('#openChatSidebar');
    const focused=()=>page.evaluate(()=>document.activeElement.id);
    const resize=async(width,inert)=>{
        await page.setViewportSize({width,height:844});
        await page.waitForFunction(state=>document.querySelector('#chatSidebar').inert===state
            && !document.body.classList.contains('chat-nav-open'),inert);
    };
    assert.equal(await page.locator('[data-phone-window-only]').getAttribute('href'),'/cloud/phone-call-window-v1.php?owner=9');
    assert.equal(await page.locator('[data-phone-window-only]').isVisible(),true);
    for(const [key,path] of [['vp3_builder','vp3-builder'],['music_workspace','music-workspace'],
        ['music_library','music-library'],['music_releases','music-releases']]){
        const item=sidebar.locator('[data-vp3-nav-key="'+key+'"]');
        assert.equal(await item.getAttribute('href'),'/cloud/'+path+'.php?workspace=2');
        if(key==='vp3_builder')assert.equal(await item.getAttribute('aria-current'),'page');
    }
    await page.keyboard.press('Tab');
    assert.equal(await focused(),'openChatSidebar');
    for(const width of [390,768,820]){
        await resize(width,true);
        await toggle.click();
        await page.waitForFunction(()=>document.activeElement.id==='closeChatSidebar');
        assert.equal(await toggle.getAttribute('aria-expanded'),'true');
        await page.keyboard.press('Escape');
        assert.equal(await focused(),'openChatSidebar');
        assert.equal(await sidebar.evaluate(el=>el.inert),true);
    }
    await toggle.click();
    await page.waitForFunction(()=>document.activeElement.id==='closeChatSidebar');
    // The standard click handler normally stops at 760 px. Test a prevented
    // navigation above that boundary so a rejected unload leaves no overlay.
    const current=sidebar.locator('[data-vp3-nav-key="vp3_builder"]');
    await current.evaluate(link=>link.addEventListener('click',e=>e.preventDefault(),{once:true}));
    await current.click();
    assert.equal(await sidebar.evaluate(el=>el.inert),true);
    await toggle.click();
    await page.waitForFunction(()=>document.activeElement.id==='closeChatSidebar');
    await resize(821,false);
    assert.equal(await sidebar.evaluate(el=>el.closest('body').classList.contains('chat-nav-open')),false);
    await sidebar.locator('.chat-brand').focus();
    await resize(390,true);
    assert.equal(await focused(),'openChatSidebar');
    assert.deepEqual(errors,[]);
    console.log('PASS Builder workspace, permission gate, phone window, keyboard and resize');
} finally {await browser.close();}
