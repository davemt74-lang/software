import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
const {plan,order,effect}=createRequire(import.meta.url)('../admin/stem-adaptive.js');
const rows=new Map([['master',{name:'Master'}],['mix',{name:'Mix'}],['stem-1',{id:1,role:'Guitar'}],
  ['stem-2',{id:2,role:'Vocal',name:'Lead'}]]);
const make=(key,code,value,extra={})=>({key,duration:7000,peak:-2,channels:2,crest:14,fullScale:3,
  bands:[5,5,55,25,10],events:[{code,from:2000,to:2002,value}],...extra});
const instrument=make('stem-1','peak',-2),vocal=make('stem-2','peak',-4);
const timeline=(key,e)=>[{time:e.from/1000,end:e.to/1000}];
const ranked=(list,uses=timeline,active=()=>true)=>plan(list,rows,uses,active);
const guitar=ranked([instrument]);
const pair=[instrument,vocal];
const space=items=>items.filter(i=>i.vocal);
const results=[];
function check(label,ok){assert.ok(ok,label);results.push(label);}
check('Master overload ranks ahead of stem suggestions',
  ranked([instrument,make('master','clip',3)])[0].key==='master');
check('Current mix headroom is flagged above the target',
  ranked([make('mix','peak',-.4)])[0].priority===5&&!ranked([make('mix','peak',-2)]).length);
const silent=ranked([make('stem-1','silent',0,{peak:null})]);
check('Silent files require review without a proposed edit',silent.length===1&&silent[0].review);
check('Mono loss is review only',ranked([make('master','phase',-15)])[0].review);
check('Stereo placement respects source and channel count',ranked([make('mix','balance',16)])[0].review&&
  !ranked([make('master','balance',14,{channels:1})]).length&&!ranked([make('stem-1','balance',16)])[0].review);
check('Repeated markers collapse to the first instance per issue',
  ranked([{...instrument,events:Array(4).fill({code:'clip',from:0,to:1,value:4})}]).filter(i=>!i.strategy).length===1);
check('A concentrated band proposes its matching EQ frequency',guitar.some(i=>i.strategy==='eq3')&&
  !ranked([{...instrument,bands:[20,20,20,20,20]}]).some(i=>i.strategy.startsWith('eq')));
check('Transient suggestions require measurable crest and usable peak',guitar.some(i=>i.strategy==='compression')&&
  !ranked([{...instrument,crest:5}]).some(i=>i.strategy==='compression'));
check('Vocal space requires an overlapping unmuted part with shared band energy',
  space(ranked(pair))[0].vocal==='stem-2'&&!space(ranked(pair,timeline,key=>key!=='stem-2')).length&&
  !space(ranked(pair,(key,e)=>key==='stem-2'?[{time:3,end:5}]:timeline(key,e))).length&&
  !space(ranked([instrument,{...vocal,bands:[80,10,5,4,1]}])).length);
check('Separate placements select the one with the vocal',space(ranked(pair,(key,e)=>key==='stem-2'?
  [{time:3,end:5}]:[...timeline(key,e),{time:4,end:4.1}]))[0].placement===1);
assert.equal(results.length,10);
console.log('PHASE9_1='+JSON.stringify(results));
const permutations=new Set();
for(const a of [0,.4,.8])for(const b of [0,.7]){
  const draws=[a,b];permutations.add(order(true,()=>draws.shift()).join('/'));
}
assert.equal(permutations.size,6);
assert.deepEqual(order(false),['original','standard','personal']);
assert.throws(()=>effect('eq3',instrument,{id:1},{plugins:Array(6)}),/free insert/);
assert.equal(effect('compression',instrument,{id:1},{plugins:[]}).value(20),-4);
assert.equal(effect('space4',instrument,{id:1},{plugins:[]}).plan.control,'eq5.b4');
