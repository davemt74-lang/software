// Local HTTPS only. A Secure, host-only browser cookie needs a TLS origin,
// even on Chromium builds which do not treat plain loopback HTTP as secure.
import {execFileSync} from 'node:child_process';
import {readFileSync,mkdtempSync,rmSync} from 'node:fs';
import {join} from 'node:path';
import {tmpdir} from 'node:os';
import http from 'node:http';
import https from 'node:https';
import {pathToFileURL} from 'node:url';

export async function tlsBrowserSite(port,secondPort=port){
  for(const p of [port,secondPort])if(!Number.isInteger(p)||p<1||p>65535)throw Error('Expected local fixture port');
  const dir=mkdtempSync(join(tmpdir(),'vp3-test-tls-'));
  let front;
  try{
    execFileSync('openssl',['req','-x509','-nodes','-newkey','ec','-pkeyopt','ec_paramgen_curve:prime256v1',
      '-keyout',dir+'/key','-out',dir+'/cert','-days','1','-subj','/CN=127.0.0.1'],{stdio:'ignore'});
    front=https.createServer({key:readFileSync(dir+'/key'),cert:readFileSync(dir+'/cert')},(req,res)=>{
      const upstream=http.request({host:'127.0.0.1',
        port:req.url.split('?')[0]==='/api/browser-return-v1.php'?secondPort:port,
        path:req.url,method:req.method,headers:{...req.headers,connection:'close'}},r=>{
        res.writeHead(r.statusCode,{...r.headers,connection:'keep-alive'});r.pipe(res);
      });
      upstream.on('error',()=>{if(!res.headersSent)res.writeHead(502);res.end();});
      req.pipe(upstream);
    });
  }finally{rmSync(dir,{recursive:true,force:true});}
  await new Promise((resolve,reject)=>front.once('error',reject).listen(0,'127.0.0.1',resolve));
  return {url:'https://127.0.0.1:'+front.address().port,close(){front.closeAllConnections();front.close();}};
}

if(process.argv[1]&&pathToFileURL(process.argv[1]).href===import.meta.url){
  const site=await tlsBrowserSite(Number(process.argv[2]));
  console.log(site.url);
  process.on('SIGTERM',()=>site.close());
}
