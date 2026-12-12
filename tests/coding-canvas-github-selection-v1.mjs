import fs from 'node:fs';import assert from 'node:assert/strict';
import vm from 'node:vm';
const s=fs.readFileSync('chat-coding-canvas-v1.js','utf8');
const block=s.slice(s.indexOf('const githubPanel=node('),s.indexOf('const editorAppIcons = node('));
class Element extends EventTarget{
 constructor(t,n){super();this.label=n;this.value='';this.children=[]}
 append(...nodes){this.children.push(...nodes)}
 setAttribute(k,v){this[k]=v}
 replaceChildren(...nodes){this.children=nodes;this.value=nodes[0]?.value||''}
}
const env={node:(...a)=>new Element(...a),button:(n,cb)=>Object.assign(new Element('button',n),{click:cb}),option:(text,value)=>({text,value}),matches:()=>true,editing:()=>true,scope:()=>11,current:{canvas:{id:'fixture'},revision:{id:7,source_hash:'abc'}},sourceBasePath:'',

    prompt:Object.assign(new Element('textarea'),{focus(){}}),report(){},Event};
const commit='a'.repeat(40);
const binding={repository_id:22,repository:'fixture/two',branch:'trunk',commit,url:'https://github.com/fixture/two/tree/'+commit};
const context={connected:true,expected:'rev',binding:null,code_read:true,repositories:[{id:11,full_name:'fixture/one',default_branch:'main'},{id:22,full_name:'fixture/two',default_branch:'trunk'}]};
let captured,release,head=commit;
env.api=async(action,fields)=>{
 if(action==='github_save'){captured=fields;return {github:{...context,binding}};}
 if(action==='github_preview')return new Promise(resolve=>{release=()=>resolve({github:{...binding,path:'app.js',content:'old preview'}});});
 if(action==='github_compare')return {github:{...binding,head}};
 return {github:context};
};
vm.runInNewContext(block+'\nObject.assign(this,{githubAction,githubRepo,githubBranch,githubPreview,githubDiscuss,githubLink,githubAttach,githubPath,githubCode,githubStatus})',env);
const {githubAction:act,githubRepo:repo,githubBranch:branch,githubAttach:attach,githubDiscuss:discuss,githubPreview:preview,githubPath:source,githubCode:code}=env;
const select=id=>{repo.value=String(id);repo.dispatchEvent(new Event('change'));};
const type=value=>{branch.value=value;branch.dispatchEvent(new Event('input'));};
await act('github_context');
assert.equal(branch.value,'main');
type('feature/owned');select(22);assert.equal(branch.value,'trunk');
select(11);assert.equal(branch.value,'feature/owned');
select(22);attach.click();await new Promise(resolve=>setImmediate(resolve));
assert.equal(captured.repository_id,22);assert.equal(captured.branch,'trunk');
assert.equal(preview.disabled,false);source.value='app.js';
const pending=act('github_preview',{path:'app.js'});select(11);release();await pending;
assert.equal(code.hidden,true);assert.equal(code.textContent,'');assert.ok(discuss.disabled&&preview.disabled&&env.githubLink.hidden);
select(22);assert.equal(branch.value,'trunk');
type('other');await act('github_compare',{},true);assert.equal(env.prompt.value,'');
type('trunk');head='c'.repeat(40);await act('github_compare',{},true);
assert.equal(env.prompt.value,'');assert.ok(discuss.disabled);assert.match(attach.textContent,/Update pin to c{12}/);
assert.match(env.githubStatus.textContent,/pinned a{12}.*c{12}/);
attach.click();await new Promise(resolve=>setImmediate(resolve));assert.equal(captured.reviewed_commit,head);
head=commit;await act('github_compare',{},true);assert.match(env.prompt.value,/pinned commit: a{40}/);
env.prompt.value='Keep this draft';await act('github_compare',{},true);assert.equal(env.prompt.value,'Keep this draft');
console.log('Canvas repository selection passed including custom branches, delayed responses, target changes and explicit pin updates.');
