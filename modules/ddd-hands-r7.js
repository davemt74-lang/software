// Optional fingers on the local-only pose camera. Pinch continues to own its
// separate gesture source and actions. No recognition or gesture callbacks.
export async function openHands(signal,pair=false){
 const root=new URL('../assets/mediapipe/',import.meta.url);
 if(root.origin!==location.origin||!isSecureContext)throw Error();
 const reply=await fetch(new URL('hand_landmarker.task',root),{signal,credentials:'omit',redirect:'error',mode:'same-origin'});
 if(!reply.ok||Number(reply.headers.get('Content-Length'))>7819105)throw Error();
 const bytes=new Uint8Array(await reply.arrayBuffer());
 const digest=Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',bytes)),n=>n.toString(16).padStart(2,'0')).join('');
 if(bytes.length!==7819105||digest!=='fbc2a30080c3c557093b5ddfc334698132eb341044ccee322ccf8bcf3607cde1')throw Error();
 signal.throwIfAborted();
 const {HandLandmarker,FilesetResolver}=await import(new URL('vision_bundle.mjs',root));
 const files=await FilesetResolver.forVisionTasks(new URL('wasm',root).href);
 signal.throwIfAborted();
 const task=await HandLandmarker.createFromOptions(files,{baseOptions:{modelAssetBuffer:bytes,delegate:'CPU'},
   runningMode:'VIDEO',numHands:pair?4:2,minHandDetectionConfidence:.65,minTrackingConfidence:.65,minHandPresenceConfidence:.65});
 if(signal.aborted){task.close();signal.throwIfAborted()}
 return task;
}
