"""Real PHP register, QR sheet rendering and read-back. No device or printer needed.

Run with Python Playwright, PyMuPDF and PHP SQLite. The fake picker only stores
synthetic bytes in memory. Real drive identification and print quality still need
qualification on physical hardware.
"""
import argparse
import base64
import json
import os
from pathlib import Path
import subprocess
import tempfile

import fitz
from playwright.sync_api import sync_playwright, expect


ROOT = Path(__file__).resolve().parents[1]
args = argparse.ArgumentParser()
args.add_argument('store', type=Path, nargs='?')
args.add_argument('--engine', choices=['chromium', 'webkit'])
args.add_argument('--volume', action='store_true', help='Exercise 100 distinct QR cards on both paper sizes')
args.add_argument('--usb-only', action='store_true', help='Repeat USB station checks without the QR sheet matrix')
args = args.parse_args()
FIXTURE = r"""
require_once 'includes/vp3-dispatch.php';
[$dir,$action,$params]=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
$factory=static fn(string $id)=>['digest'=>hash('sha256',$id),'bytes'=>strlen($id),
    'rootId'=>substr(vp3b_hash($id),0,32),'children'=>[]];
$d=new Vp3Dispatch($dir,str_repeat('a',32),str_repeat('b',32),
   ['digest'=>vp3b_hash('single'),'revision'=>vp3b_hash('artist'),'tracks'=>1],
   ['factory'=>$factory,'origin'=>'https://private.example.invalid']);
try {
  echo vp3b_encode($d->atomic(fn()=>Vp3Production::execute($d,$action,$params)));
} catch (Vp3BuilderProblem $e) {
  echo vp3b_encode(['error'=>$e->getMessage()]);
}
"""
HTML = """<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="assets/vp3-builder/builder.css">
<link rel="stylesheet" href="assets/vp3-builder/production.css">
<script src="assets/vendor/qrcode-generator-2.0.4.js"></script>
<script src="assets/vp3-builder/production.js"></script>
<script src="assets/vp3-builder/dispatch.js"></script>
<script src="/decoder.js"></script></head><body><div id="vp3-builder"><div id="notice"></div><main id="desk" class="wrap"></main></div></body></html>"""
APP = """async () => {
  window.attempts=0;
  window.written=null;
  window.showDirectoryPicker=async()=>({
    kind:'directory', name:'TEST',
    async *values(){ if(window.occupied)yield 'untouched.txt'; },
    async getFileHandle(name,options){
      if(options) window.attempts++;
      return {
        async getFile(){return window.written||new Blob([]);},
        async createWritable(){return {
          async write(blob){window.written=blob;},async close(){},async abort(){}
        };},
        async isSameEntry(){return true;}
      };
    }
  });
  const api=async (action,data={})=>{
    const result=await runTest(action,data);
    if(result.error)throw Error(result.error);
    if(result.cards) window.lastCards=result.cards;
    return result;
  };
  await Vp3Production.mount(document.querySelector('main'), {
    api,offer:{title:'Blue <img src=x>',artist:'Test studio',bytes:32},
    status(){},refresh:async()=>{},factoryURL:unit=>'/fixture/'+unit
  });
}"""
DECODE = """async bytes=>{
  const img=new Image();
  img.src='data:image/png;base64,'+bytes;
  await img.decode();
  const c=document.createElement('canvas');
  c.width=img.width;c.height=img.height;
  const g=c.getContext('2d');
  g.drawImage(img,0,0);
  const read=g.getImageData(0,0,c.width,c.height);
  return jsQR(read.data,c.width,c.height,{inversionAttempts:'dontInvert'})?.data;
}"""


def check_stock_readiness(page):
    """Control both responses explicitly so the mobile approval race is deterministic."""
    size=page.viewport_size
    page.set_viewport_size({'width':390,'height':860})
    page.evaluate("""async () => {
        window.actions=[];
        const request=async (op,{action})=>{
            if(op==='orders' && action==='list') return {catalog:[],registers:[],orders:[],stock:[]};
            actions.push(action);
            return new Promise((resolve,reject)=>{window.stock={action,resolve,reject};});
        };
        await Vp3Desk.open(document.querySelector('main'),{
            request,info:{offer:{title:'Test',artist:'Artist',tracks:1,bytes:32,amount:999}},
            status:(text)=>document.querySelector('#notice').textContent=text,escape:String
        });
    }""")
    approved=page.locator('[data-prod=approved]')
    retry=page.get_by_role('button',name='Retry loading stock')

    def pending(action):
        page.wait_for_function('action=>window.stock?.action===action',arg=action)
        expect(approved).to_have_count(0)
        expect(page.locator('[data-do=create]')).to_have_count(0)

    def fail():
        page.evaluate("stock.reject(new Error('Stock offline'));window.stock=null")
        expect(retry).to_be_visible()
        expect(approved).to_have_count(0)
        retry.click()
        pending('runs')

    page.click('[data-tab=production]')
    pending('runs')
    fail()
    page.evaluate("stock.resolve({runs:[{id:'run1',quantity:1,kind:'qr'}]});window.stock=null")
    pending('get')
    fail()
    page.evaluate("stock.resolve({runs:[]});window.stock=null")
    expect(approved).to_be_visible()
    quantity=page.locator('[data-prod=quantity]')
    quantity.fill('100')
    approved.check()
    expect(approved).to_be_checked()
    quantity.fill('99')
    expect(approved).not_to_be_checked()
    approved.check()
    page.locator('[data-prod=kind]').select_option('usb')
    expect(approved).not_to_be_checked()
    approved.check()
    page.locator('[data-prod=numbered]').check()
    expect(approved).not_to_be_checked()
    approved.check()
    page.click('[data-do=reload]')
    page.wait_for_function("window.stock?.action==='runs'")
    expect(page.locator('.vp-prod')).to_have_attribute('inert','')
    fail()
    page.evaluate("stock.resolve({runs:[]});window.stock=null")
    expect(approved).to_be_visible()
    expect(approved).not_to_be_checked()
    assert page.evaluate('actions')==['runs','runs','get','runs','runs','runs']
    page.set_viewport_size(size)


def exercise(browser, repo, engine):
    with tempfile.TemporaryDirectory() as directory:
        def server(action, data):
            result = subprocess.run(['php', '-r', FIXTURE], cwd=repo,
                input=json.dumps([directory, action, data]), text=True, capture_output=True, check=True)
            assert not result.stderr, result.stderr
            return json.loads(result.stdout)

        page = browser.new_page(viewport={'width': 390 if engine == 'webkit' else 1240, 'height': 850})
        page.set_default_timeout(90000 if args.volume else 15000)
        page.expose_function('runTest', server)
        errors=[]
        page.on('pageerror',lambda e: errors.append(str(e)))
        # Only serve the installed asset path, including the lazy USB module.
        prefix='cloud/' if repo==ROOT else ''
        site='https://private.example.invalid/'+prefix
        def handle(route):
            path = route.request.url.split('.invalid/',1)[-1]
            if path == prefix:
                route.fulfill(body=HTML,content_type='text/html')
            elif path.startswith('fixture/'):
                assert all(route.request.headers.get('x-vp3-'+key) for key in ('station','job','signature'))
                route.fulfill(body=path.split('/')[1],content_type='application/octet-stream')
            elif path == 'decoder.js':
                route.fulfill(path=ROOT/'assets/vendor/jsQR-1.4.0.js',content_type='text/javascript')
            elif path.startswith(prefix+'assets/'):
                route.fulfill(path=repo/path[len(prefix):],content_type='text/css' if path.endswith('.css') else 'text/javascript')
            else:
                route.abort()
        page.route('**/*',handle)
        page.goto(site)
        check_stock_readiness(page)
        assert not errors,errors
        print('PASS',repo.name,engine,'mobile stock readiness, failed reads, retry and approval invalidation',flush=True)
        page.reload()
        page.evaluate(APP)
        def control(key):
            return page.locator(f'[data-prod="{key}"]')
        def click(key):
            page.locator(f'[data-do="{key}"]').click()
            page.wait_for_function("!document.querySelector('.vp-prod').inert")
        def save(key):
            with page.expect_download(timeout=90000 if args.volume else 20000) as action:
                click(key)
            return action.value.path().read_bytes()
        def decoded(sheet, cell):
            rect=sheet.get_image_rects(cell[0])[0]
            pix=sheet.get_pixmap(matrix=fitz.Matrix(4,4),clip=rect)
            return page.evaluate(DECODE,base64.b64encode(pix.tobytes('png')).decode())
        def small():
            assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1')

        try:
            small()
            if args.volume:
                for paper in ['letter','a4']:
                    control('paper').select_option(paper)
                    for count in [1,4,5,7,8,9,100]:
                        up=8 if count==100 else max(4,min(8,count))
                        control('up').select_option(str(up))
                        control('quantity').fill(str(count))
                        control('approved').check()
                        click('create')
                        save('proof')
                        control('checked').check()
                        click('select')
                        click('print')
                        cards=page.evaluate('window.lastCards')
                        assert len(set(c['code'] for c in cards))==count
                        pdf=fitz.open(stream=save('pdf'),filetype='pdf')
                        assert len(pdf)==(count+up-1)//up
                        for i,sheet in enumerate(pdf):
                            cells=sheet.get_images()
                            assert len(cells)==min(up,count-i*up)
                            for position in {0,len(cells)-1}:
                                assert decoded(sheet,cells[position])==cards[i*up+position]['url']
                        pdf.close()
                        control('matched').check()
                        click('confirm')
                        assert json.loads(save('report'))['run']['counts']=={'ready':count}
                        print('PASS',repo.name,engine,paper,count,'copies, first and last QR on every sheet',flush=True)
                return
            for up in ([] if args.usb_only else [4,5,6,7,8] if engine=='chromium' else [8]):
                paper='letter' if up%2==0 else 'a4'
                control('paper').select_option(paper)
                control('up').select_option(str(up))
                control('side').select_option('left' if up==4 else 'right')
                pdf=fitz.open(stream=save('proof'),filetype='pdf')
                assert len(pdf)==1 and len(pdf[0].get_images())==up
                assert round(pdf[0].rect.width)==(612 if paper=='letter' else 595)
                if up in [4,8]:
                    assert decoded(pdf[0],pdf[0].get_images()[0]).startswith(site+'vp3-claim.php#proof')
                pdf.close()
            assert server('runs',{})=={'runs':[]}
            for up in ([] if args.usb_only else [4,8] if engine=='chromium' else [8]):
                control('quantity').fill(str(up+1))
                control('approved').check()
                click('create')
                control('up').select_option(str(up))
                save('proof')
                control('checked').check()
                click('select')
                click('print')
                cards=page.evaluate('window.lastCards')
                assert len(cards)==up+1
                pdf=fitz.open(stream=save('pdf'),filetype='pdf')
                assert len(pdf)==2 and len(pdf[0].get_images())==up and len(pdf[1].get_images())==1
                for sheet,position in [(0,0),(0,up-1),(1,0)]:
                    url=decoded(pdf[sheet],pdf[sheet].get_images()[position])
                    assert url==cards[up*sheet+position]['url']
                pdf.close()
                control('matched').check()
                click('confirm')
                page.locator('[data-cell="3"]').check()
                control('control').check()
                click('reprint')
                pdf=fitz.open(stream=save('pdf'),filetype='pdf')
                assert len(pdf[0].get_images())==1
                rect=pdf[0].get_image_rects(pdf[0].get_images()[0][0])[0]
                assert rect.y0>80 and rect.x0<40
                assert decoded(pdf[0],pdf[0].get_images()[0])!=cards[2]['url']
                pdf.close()
                control('matched').check()
                click('confirm')
                receipt=save('report')
                assert all(c['code'].encode() not in receipt for c in cards)
                assert json.loads(receipt)['run']['counts']=={'ready':up+1}
                small()
                print('PASS', repo.name,engine,up,'per page, QR scans, empty cells, selective replacement and secret-free report',flush=True)

            control('kind').select_option('usb')
            control('quantity').fill('2')
            control('approved').check()
            click('create')
            save('proof')
            control('checked').check()
            click('start:1')
            save('pdf')
            control('volume').fill('TEST')
            control('safe').check()
            control('capacity').fill('4')
            click('write')
            expect(control('result')).to_contain_text('available')
            control('capacity').fill('65536')
            page.evaluate('window.occupied=true')
            click('write')
            expect(control('result')).to_contain_text('occupied')
            assert page.evaluate('window.attempts')==0
            page.on('dialog',lambda d:d.accept())
            click('interrupt')
            control('control').check()
            click('start:1')
            save('pdf')
            page.evaluate('window.occupied=false')
            control('capacity').fill('65536')
            control('volume').fill('TEST')
            control('safe').check()
            click('write')
            assert page.evaluate('window.attempts')==1
            expect(control('result')).to_contain_text('Read-back matched')
            control('ejected').check()
            control('insert').fill('wrong')
            click('finish')
            expect(control('result')).to_contain_text('public reference')
            control('insert').fill(page.evaluate('lastCards[0].insert'))
            click('finish')
            click('start:2')
            save('pdf')
            control('capacity').fill('65536')
            control('volume').fill('TEST')
            control('safe').check()
            data=save('manual')
            assert data.decode()==page.evaluate('lastCards[0].unit')
            control('readback').set_input_files({'name':'card.vp3','buffer':data,'mimeType':'application/octet-stream'})
            click('verify')
            control('insert').fill(page.evaluate('lastCards[0].insert'))
            control('ejected').check()
            click('finish')
            small()
            receipt=json.loads(save('report'))
            assert receipt['run']['counts']=={'ready':2} and receipt['slots'][0]['attempts']==2
            assert not errors,errors
            print('PASS',repo.name,engine,'USB capacity, occupied-drive refusal, hold, retry, read-back, insert and manual transfer',flush=True)
        except BaseException:
            print(errors,control('result').inner_text(),page.locator('body').inner_text()[:1400],flush=True)
            raise
        finally:
            page.close()


with sync_playwright() as p:
    for engine in [args.engine] if args.engine else ['chromium','webkit']:
        options={'executable_path':os.environ['CHROMIUM_EXECUTABLE']} if engine=='chromium' and os.getenv('CHROMIUM_EXECUTABLE') else {}
        with getattr(p,engine).launch(**options) as browser:
            exercise(browser,ROOT,engine)
            if args.store:
                exercise(browser,args.store.resolve(),engine)
