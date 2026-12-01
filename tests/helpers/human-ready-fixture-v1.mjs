// Successful provider readiness for retained camera journeys. Failure/retry
// coverage uses the independent, stateful fixture in agent-eyes-startup-browser.
export function readyHumanFixture(source){
 const assets={blazeface:'blazeface',facemesh:'facemesh',faceres:'faceres',handtrack:'handtrack',handskeleton:'handlandmark-lite'};
 const fields=`version='3.3.6';tf={getBackend:()=> 'webgl'};
 models={models:{},loaded:()=>${JSON.stringify(Object.keys(assets))},stats:()=>({modelStats:${JSON.stringify(Object.values(assets).map(name=>({name,loaded:true})))}})};
 async init(){} reset(){}`;
 return source.replace(/(export class Human\s*\{)/,'$1'+fields);
}
