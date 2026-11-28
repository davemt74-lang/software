import assert from 'node:assert/strict';
import {VP3ProfileWebMCPRuntimeV100} from '../profile-webmcp-v100.js';

class ModelContext{
  constructor(){this.tools=new Map();}
  async registerTool(tool,{signal}={}){this.tools.set(tool.name,tool);signal?.addEventListener('abort',()=>this.tools.delete(tool.name),{once:true});}
}
const nativeManifest={
  manifest_version:'vp3.profile.webmcp.v1',
  surface:'native_profile',
  profile_username:'demo',
  capabilities:{profile:true},
  allowed_tools:['vp3.profile.get'],
  protocol:{
    contract:'vp3.profile.webmcp.negotiation.v1',
    surface:'native_profile',
    supported_manifest_versions:['vp3.profile.webmcp.v1'],
    supported_release_versions:['profile-webmcp-release-v196-20260929'],
    current_runtime_build:'profile-webmcp-runtime-v100-20260928',
    downgrade_consequential_protection:false
  }
};
const nativeEvents=[];
const nativeRequests=[];
const native=new VP3ProfileWebMCPRuntimeV100({
  documentObject:{modelContext:new ModelContext()},
  sessionProof:'proof',
  fetchImpl:async(url,options)=>{nativeRequests.push(JSON.parse(options.body));return {ok:true,status:200,async json(){return {ok:true,profile:{username:'demo'}};}};},
  onEvent:e=>nativeEvents.push(e)
});
await native.start(nativeManifest);
let d=native.diagnostics();
assert.equal(d.registration_count,1);
assert.equal(d.expected_registration_count,1);
assert.equal(d.registration_match,true);
assert.equal(d.protocol_compatible,true);
await native.registrations.get('vp3.profile.get').controller.signal;
await native.documentObject.modelContext.tools.get('vp3.profile.get').execute({},{});
d=native.diagnostics();
assert.equal(d.last_success,'vp3.profile.get');
assert.equal(typeof d.updated_at,'number');
assert.equal('input' in d,false);
assert.equal('confirmation_token' in d,false);
assert.equal(nativeRequests.at(-1).telemetry.registered_tool_count,1);
assert.equal(nativeRequests.at(-1).telemetry.expected_tool_count,1);
assert.equal('input' in nativeRequests.at(-1).telemetry,false);
assert.equal('confirmation_token' in nativeRequests.at(-1).telemetry,false);
await native.syncManifest({...nativeManifest,allowed_tools:['vp3.profile.get','vp3.profile.capabilities.get']});
await native.documentObject.modelContext.tools.get('vp3.profile.get').execute({},{});
assert.equal(nativeRequests.at(-1).telemetry.registered_tool_count,2);
assert.equal(nativeRequests.at(-1).telemetry.expected_tool_count,2);
native.stop();assert.equal(native.registrationObserved,false);assert.equal(native.registrations.size,0);

await import('../profile-webmcp-external-v120.js');
const {ExternalRuntime}=globalThis.VP3ProfileWebMCPExternalV120;
const externalManifest={
  manifest_version:'vp3.profile.webmcp.v1',
  surface:'external_site',
  property_id:7,
  profile_username:'demo',
  capabilities:{profile:true},
  allowed_tools:['vp3.profile.get'],
  session:{authenticated:false,visitor_profile_known:false},
  external:{read_only:true,stateful_profile_agent:false,transactional_actions:false,scheduling_enabled:false,commerce_enabled:false,campaigns_enabled:false},
  protocol:{
    contract:'vp3.profile.webmcp.negotiation.v1',
    surface:'external_site',
    supported_manifest_versions:['vp3.profile.webmcp.v1'],
    supported_release_versions:['profile-webmcp-release-v196-20260929'],
    current_runtime_build:'profile-webmcp-external-v120-20260928',
    downgrade_consequential_protection:false
  }
};
const key='a'.repeat(40);
const externalRequests=[];
const external=new ExternalRuntime({
  documentObject:{modelContext:new ModelContext()},
  endpoint:'https://vp3.example/api/profile-webmcp-external-v120.php',
  publicKey:key,
  fetchImpl:async(url,options)=>{
    externalRequests.push({url,options,body:options.body?JSON.parse(options.body):null});
    if(options.method==='GET')return {ok:true,status:200,async json(){return {ok:true,manifest:externalManifest};}};
    return {ok:false,status:503,async json(){return {ok:false,error:{code:'TEMP_UNAVAILABLE',message:'temporary'}};}};
  }
});
await external.start();
assert.equal(new URL(externalRequests[0].url).searchParams.has('registered_tool_count'),false,'initial GET has no fabricated registration result');
let e=external.diagnostics();
assert.equal(e.registration_match,true);
await external.registrations.get('vp3.profile.get');
await external.documentObject.modelContext.tools.get('vp3.profile.get').execute({},{});
e=external.diagnostics();
assert.equal(e.last_failure,'vp3.profile.get');
assert.equal(e.last_code,'TEMP_UNAVAILABLE');
assert.equal('input' in e,false);
assert.equal(externalRequests.at(-1).body.telemetry.registered_tool_count,1);
assert.equal(externalRequests.at(-1).body.telemetry.expected_tool_count,1);
await external.loadManifest();
assert.equal(new URL(externalRequests.at(-1).url).searchParams.get('registered_tool_count'),'1');
external.stop();assert.equal(external.registrationObserved,false);
assert.equal(new URL(external.gatewayUrl()).searchParams.has('registered_tool_count'),false);

// Failure to register a browser tool must survive into the actual wire report.
for(const kind of ['native','external']){
  const context=new ModelContext();context.registerTool=async tool=>{if(tool.name==='vp3.profile.get')throw new Error('provider rejected registration');context.tools.set(tool.name,tool);};
  const runtime=kind==='native'?new VP3ProfileWebMCPRuntimeV100({documentObject:{modelContext:context},sessionProof:'proof',fetchImpl:native.fetchImpl}):new ExternalRuntime({documentObject:{modelContext:context},endpoint:external.endpoint,publicKey:key,fetchImpl:external.fetchImpl});
  const manifest={...(kind==='native'?nativeManifest:externalManifest),allowed_tools:['vp3.profile.get','vp3.profile.capabilities.get']};
  if(kind==='native')await runtime.start(manifest);else await runtime.syncManifest(manifest);
  assert.equal(runtime.diagnostics().registration_match,false);
  await context.tools.get('vp3.profile.capabilities.get').execute({},{});
  const body=kind==='native'?nativeRequests.at(-1):externalRequests.at(-1).body;
  assert.equal(body.telemetry.registered_tool_count,1);assert.equal(body.telemetry.expected_tool_count,2);
  runtime.stop();
}

console.log('PROFILE_WEBMCP_HEALTH_V201_RUNTIME=PASS');
