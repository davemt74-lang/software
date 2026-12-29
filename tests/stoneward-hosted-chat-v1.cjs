'use strict';
// Exercise the actual browser validator without booting Chat or issuing any requests.
const { strict: assert } = require('node:assert');
const { readFileSync } = require('node:fs');
const { runInNewContext } = require('node:vm');
const source = readFileSync(require.resolve('../chat.js'), 'utf8');
const start = source.indexOf('function connectedSitePlaybackTrack(');
const end = source.indexOf('function connectedSitePlaybackEndpoint(',start);
assert.ok(start > 0 && end > start);
const location = {origin:'https://vp3.example.com'};
const parse = runInNewContext(source.slice(start,end)+'\nconnectedSitePlaybackTrack',{URL,location});
const origin='https://artist.example.com';
const play=['a'.repeat(32),'1800000000','b'.repeat(64),'c'.repeat(64)].join('.');
const path='/api/stoneward-hosted-v1.php?track_id=fixture-01&play='+play;
const hosted={origin,title:'Example',artist:'Fixture',mime:'audio/wav',url:path,position_seconds:10};
const local={...hosted,mime:'audio/mpeg',url:origin+'/api/stoneward-vp3-audio.php?track_id=fixture-02'};
assert.equal(parse(hosted).url.href,location.origin+path);
assert.equal(parse(hosted).artistSite.origin,origin);
assert.equal(parse(hosted).position,10);
assert.equal(parse(local).url.href,local.url);
assert.equal(parse(local).artistSite.origin,parse(hosted).artistSite.origin);
for(const changed of [
  {url:origin+path},{url:'//external.example.org'+path},{url:'https://vp3.example.com'+path},
  {origin:'http://artist.example.com'},{origin:'https://someone@artist.example.com'},{origin:origin+'/other'},
  {url:path+'#fragment'},{url:path+'&next=1'},{url:path.slice(0,-1)},{url:path.replace('fixture-01','%66ixture-01')},
  {url:local.url+'&play='+play},{url:local.url.replace('artist.','external.')},{url:'data:audio/wav,'},
])assert.equal(parse({...hosted,...changed}),null);
console.log('PASS Chat accepts canonical local and VP3-hosted Stoneward sources and rejects altered paths, origins, parameters and credentials');
