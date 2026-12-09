import assert from 'node:assert/strict';
import {createServer} from 'node:http';
import {readFile} from 'node:fs/promises';
import {createRequire} from 'node:module';
const {chromium} = createRequire(import.meta.url)(process.env.PLAYWRIGHT_MODULE || 'playwright');
const files = ['chat-soundcheck.js','chat-tools.js','chat-tools.css'];
const assets = new Map(await Promise.all(files.map(async name =>
  ['/' + name, await readFile(new URL('../' + name, import.meta.url))])));
const server = createServer((request,response) => {
  if (request.url === '/') {
    response.setHeader('Content-Type','text/html; charset=utf-8');
    response.end('<meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/chat-tools.css"><main class="chat-main" style="position:fixed;inset:0;display:flex;flex-direction:column;justify-content:flex-end"><div class="chat-composer-shell" id="chatComposerShell"><form id="chatForm"><input id="chatInput"></form></div></main><script src="/chat-tools.js"></script><script src="/chat-soundcheck.js"></script>');
  } else if (assets.has(request.url)) {
    response.setHeader('Content-Type',request.url.endsWith('.js')?'application/javascript; charset=utf-8':'text/css');
    response.end(assets.get(request.url));
  } else { response.writeHead(404); response.end(); }
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const origin = 'http://127.0.0.1:' + server.address().port;
let browser;
try {
  browser = await chromium.launch({args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH});
  for (const width of [1280,375]) {
    const page = await browser.newPage({viewport:{width,height:812}});
    const errors = [];
    page.on('pageerror',e=>errors.push(e.message));
    await page.addInitScript(() => {
      const devices = navigator.mediaDevices;
      devices.enumerateDevices = async () => [{kind:'audioinput',deviceId:'external',label:'Fixture USB input'}];
      devices.getUserMedia = async constraints => {
        window.lastInput = constraints.audio.deviceId?.exact || 'default';
        if (window.mode === 'deny') throw new DOMException('', 'NotAllowedError');
        const graph = new AudioContext();
        await graph.resume();
        const source = graph.createOscillator(), gain = graph.createGain(), dest = graph.createMediaStreamDestination();
        gain.gain.value = window.mode === 'clip' ? 1.3 : window.mode === 'quiet' ? 0.002 : 0.15;
        source.connect(gain).connect(dest);
        source.start();
        const track = dest.stream.getAudioTracks()[0];
        window.testTrack = track;
        Object.defineProperty(track,'label',{get:()=> 'Fixture USB input'});
        if (window.mode === 'pending') await new Promise(resolve=>window.allow=resolve);
        return dest.stream;
      };
    });
    await page.goto(origin);
    const open = async () => {
      await page.getByRole('button',{name:'Chat tools',exact:true}).click();
      await page.getByRole('button',{name:'Soundcheck'}).click();
      return page.getByRole('dialog',{name:'Soundcheck'});
    };
    let dialog = await open();
    await dialog.getByLabel('Microphone').selectOption('external');
    for (const [mode,message] of [['good','Level looks good'],[width===375?'quiet':'clip',width===375?'Weak signal':'Clipping detected']]) {
      await page.evaluate(mode=>window.mode=mode,mode);
      await dialog.getByRole('button',{name:/Record/}).click();
      await dialog.getByText(new RegExp(message)).waitFor({timeout:15000});
      assert.equal(await page.evaluate(()=>window.lastInput),'external');
      assert.equal(await page.evaluate(()=>window.testTrack.readyState),'ended');
      assert.match(await dialog.innerText(),/Recording input · Fixture USB input/);
      const audio = dialog.locator('audio');
      await audio.evaluate(async node=>{await node.play();node.pause();});
      assert.ok(await dialog.evaluate(d=>d.scrollWidth<=d.clientWidth+1));
    }
    await page.evaluate(()=>window.mode='deny');
    await dialog.getByRole('button',{name:/Record/}).click();
    await dialog.getByText(/access was declined/).waitFor();
    assert.equal(await dialog.locator('audio').isVisible(),false);
    await page.evaluate(()=>window.mode='pending');
    await dialog.getByRole('button',{name:/Record/}).click();
    await page.waitForFunction(()=>typeof window.allow==='function');
    await dialog.getByRole('button',{name:'Close'}).click();
    await page.evaluate(()=>window.allow());
    await page.waitForFunction(()=>window.testTrack.readyState==='ended');
    dialog = await open();
    await page.evaluate(()=>window.mode='good');
    await dialog.getByRole('button',{name:/Record/}).click();
    await dialog.getByText(/Recording ·/).waitFor();
    await page.evaluate(()=>window.testTrack.dispatchEvent(new Event('ended')));
    await dialog.getByText(/Microphone disconnected/).waitFor();
    assert.equal(await page.evaluate(()=>window.testTrack.readyState),'ended');
    await dialog.getByRole('button',{name:'Close'}).click();
    assert.deepEqual(errors,[]);
    console.log('PASS Soundcheck at '+width+'px · input selection, classification, playback, denial, disconnection and late permission cleanup');
    await page.close();
  }
} finally {
  await browser?.close();
  await new Promise(resolve=>server.close(resolve));
}
