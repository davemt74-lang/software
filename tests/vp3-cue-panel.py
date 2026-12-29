"""Private cue panel with synthetic stereo input, the real worklet and the local audio preparer."""
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import wave

from playwright.sync_api import expect, sync_playwright


ROOT = Path(__file__).resolve().parents[1]
MODULES = {'cue-panel.mjs', 'cue-worklet.mjs', 'cue-trial.mjs'}
PAGE = b"""<!doctype html><meta charset=utf-8>
<details open><summary>Private test</summary></details>
<script type=module>
import {mountCue} from './cue-panel.mjs'
window.sources=[]
mountCue(document.querySelector('details'),()=>window.sources)
</script>"""


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_GET(self):
        if self.path == '/':
            content, mime = PAGE, 'text/html'
        elif self.path[1:] in MODULES and self.path.startswith('/'):
            content = (ROOT / 'assets/vp3-builder' / self.path[1:]).read_bytes()
            mime = 'text/javascript'
        else:
            return self.send_error(404)
        self.send_response(200)
        self.send_header('Content-Type', mime)
        self.send_header('Content-Length', str(len(content)))
        self.end_headers()
        self.wfile.write(content)


# No microphone permissions. Two generated channels use different shapes.
# Respond to the unpredictable DOM cue, without injecting a trial result.
SYNTH = """() => {
  window.calls=[]
  // Drive the synthetic destination and the consumer from one sample clock.
  // Separate Chromium device clocks can starve a synthetic stream in CI.
  window.AudioContext=class extends AudioContext {
    constructor(...options) {
      super(...options)
      window.loopback=this
    }
  }
  window.allow=false
  navigator.mediaDevices.getUserMedia=async options=>{
    calls.push(options)
    if(!window.allow) throw new DOMException('Declined','NotAllowedError')
    const c=window.generator=window.loopback
    const dest=c.createMediaStreamDestination()
    const merge=c.createChannelMerger(2)
    merge.connect(dest)
    // A 40 ms window has one calibration marker per channel. The room
    // channel has an independently varying level and a different pulse.
    const step=Math.round(c.sampleRate*.04)
    const gains=[]
    for(let channel=0;channel<2;channel++) {
      const samples=c.createBuffer(1,step*2,c.sampleRate)
      const signal=samples.getChannelData(0)
      for(const i of [0,1]) {
          const pos=i*step+Math.round(c.sampleRate*(channel?.012:.011))
          for(let k=0;k<8;k++) signal[pos+k]=(channel ? (i?.51:.47) : .66)*(k%2===0?1:-1)
      }
      const src=c.createBufferSource()
      src.buffer=samples
      src.loop=true
      const gain=c.createGain()
      gains.push(gain)
      src.connect(gain)
      gain.connect(merge,0,channel)
      src.start(0)
    }
    await c.resume()
    await new Promise(resolve=>setTimeout(resolve,150))
    const node=document.querySelector('strong')
    const watch=new MutationObserver(()=>{
      if(node.textContent==='PAUSE NOW') {
        watch.disconnect()
        window.responded=true
        for(const gain of gains) gain.gain.setValueAtTime(.5,c.currentTime+.36)
      }
    })
    watch.observe(node,{childList:true})
    window.track=dest.stream.getTracks()[0]
    return dest.stream
  }
}"""


def prepare(path):
    with wave.open(str(path), 'rb') as audio:
        assert audio.getnchannels() == 1 and audio.getsampwidth() == 2
        assert audio.getframerate() in (44100, 48000)
        assert audio.getnframes() == 4 * audio.getframerate()
    result = subprocess.check_output(['node', '--input-type=module', '-e', """
        import {readFile} from 'node:fs/promises'
        import {prepareAudio} from './tools/vp3m/prepare-audio.mjs'
        const wav=await readFile(process.argv[1])
        const result=await prepareAudio(new Blob([wav]),{approve:async p=>p.digest})
        console.log(JSON.stringify({type:result.sourceType,prepared:Buffer.from(result.digest).toString('hex')}))
    """, str(path)], cwd=ROOT, timeout=30)
    output = json.loads(result)
    assert output['type'] == 'wav' and re.fullmatch('[0-9a-f]{64}', output['prepared'])
    return {'id': 'abc', 'digest': hashlib.sha256(path.read_bytes()).hexdigest(), 'prepared': output['prepared']}


def exercise(browser, base):
    context = browser.new_context(permissions=[], service_workers='block')
    page = context.new_page()
    errors, requests = [], []
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.on('request', lambda req: requests.append((req.method, req.url)))
    page.goto(base)
    page.evaluate(SYNTH)
    run = page.get_by_role('button', name='Run simulation')
    sim = page.locator('details > p[role=status]')
    for case in ('clean', 'duplicate', 'removed', 'leak', 'drift', 'interruption',
                 'backing', 'declined', 'playback', 'route'):
        page.get_by_label('Simulated input').select_option(case)
        run.click()
        expect(sim).to_have_text('Simulation only · ' + ('matched' if case == 'clean' else 'withheld'))
    live = page.locator('strong')
    start = page.get_by_role('button', name='Start private capture')
    consent = page.locator('input[type=checkbox]')
    save = page.get_by_role('link', name='Save private direct WAV')
    start.click()
    expect(live).to_contain_text('consent first')
    assert not page.evaluate('calls.length')
    for field, value in [('Response window', '4'), ('Direct latency', '10'),
                         ('Room latency', '10'), ('Calibration uncertainty', '5')]:
        page.get_by_label(field).fill(value)
    consent.check()
    start.click()
    expect(live).to_contain_text('Trial withheld')
    expect(save).to_have_count(0)
    expect(consent).not_to_be_checked()
    page.evaluate('window.allow=true')
    # A busy host can miss the worklet's 100 ms deadline. An interruption
    # must be withheld and release all resources before a fresh attempt.
    for attempt in range(3):
        page.evaluate('window.responded=false')
        consent.check()
        start.click()
        expect(live).to_have_text(re.compile('^(Recording stopped|Trial withheld)'), timeout=9500)
        if live.inner_text().startswith('Recording stopped'):
            break
        expect(save).to_have_count(0)
        expect(consent).not_to_be_checked()
        assert page.evaluate('generator.state==="closed" && track.readyState==="ended"')
        print('Interrupted synthetic capture safely withheld')
    expect(live).to_have_text('Recording stopped. No public claim.')
    assert page.evaluate('responded && track.readyState==="ended"')
    assert page.evaluate('calls.length') == attempt + 2
    assert all(call == {'audio': {'channelCount': {'exact': 2}, 'echoCancellation': False,
                                  'autoGainControl': False, 'noiseSuppression': False}}
               for call in page.evaluate('calls'))
    assert page.evaluate('generator.state==="closed"')
    result = page.locator('details div > p').last
    expect(result).to_contain_text('Withheld')
    with page.expect_download() as event:
        save.click()
    download = event.value
    assert download.suggested_filename == 'Private-direct.wav'
    prepared = prepare(download.path())
    page.evaluate('(source)=>window.sources=[source]', prepared)
    expect(result).to_contain_text('Private draft match', timeout=3000)
    expect(result).to_contain_text('No identity or published release claim')
    page.evaluate('sources.push({...sources[0]})')
    expect(result).to_contain_text('Withheld')
    page.evaluate('sources.pop()')
    expect(result).to_contain_text('Private draft match')
    for replacement in [dict(prepared, id='other'), dict(prepared, prepared='1' * 64),
                        dict(prepared, digest='2' * 64), None]:
        page.evaluate('(source)=>window.sources=source?[source]:[]', replacement)
        expect(result).to_contain_text('Withheld')
        page.evaluate('(source)=>window.sources=[source]', prepared)
        expect(result).to_contain_text('Private draft match')
    page.evaluate('window.sources=[]')
    expect(result).to_contain_text('Withheld')
    page.locator('summary').click()
    expect(page.locator('details a')).to_have_count(0)
    expect(consent).not_to_be_checked()
    assert not errors, errors
    assert all(method == 'GET' and url in {base, *(base+x for x in MODULES)}
               for method, url in requests), requests
    context.close()


if __name__ == '__main__':
    with ThreadingHTTPServer(('127.0.0.1', 0), Handler) as server, sync_playwright() as pw:
        threading.Thread(target=server.serve_forever, daemon=True).start()
        browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM_EXECUTABLE'))
        try:
            exercise(browser, 'http://127.0.0.1:%d/' % server.server_port)
            print('PASS', ROOT.name, 'private capture simulation, denial, stereo worklet, WAV, prepared source and removal')
        finally:
            browser.close()
            server.shutdown()
