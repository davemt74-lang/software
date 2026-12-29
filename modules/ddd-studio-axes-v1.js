// Basis change for one reviewed transform. The caller is responsible for the
// review and provenance. This is not an asset reader or an approval path.
// Both frames are right handed. Rotation rows act on column vectors, and
// bounds enclose the object in LOCAL coordinates, before its rigid pose.
export function usdToDdd(box){
 const keys=['version','reviewed','axes','units','position','rotation','bounds'];
 const data=(o,k)=>Object.getOwnPropertyDescriptor(o,k)?.enumerable===true&&
  Object.hasOwn(Object.getOwnPropertyDescriptor(o,k),'value');
 if(!box||Object.getPrototypeOf(box)!==Object.prototype||Reflect.ownKeys(box).length!==keys.length||
    !keys.every(k=>data(box,k))||box.version!==1||box.reviewed!==true||
    box.axes!=='USD-Z-up'||box.units!=='m'){
  throw new TypeError('Expected a reviewed v1 USD Z-up transform in metres.');
 }
 const tuple=(v,n,valid)=>Array.isArray(v)&&Object.getPrototypeOf(v)===Array.prototype&&
  v.length===n&&Reflect.ownKeys(v).length===n+1&&
  Array.from({length:n},(_,i)=>data(v,i)&&valid(v[i])).every(Boolean);
 const xyz=v=>tuple(v,3,Number.isFinite);
 const {position,rotation,bounds}=box;
 if(!xyz(position)||!tuple(rotation,3,xyz)||!tuple(bounds,2,xyz)||
    !bounds[0].every((x,i)=>x<bounds[1][i])){
  throw new TypeError('Expected a finite 3D pose and ordered local bounds.');
 }

 // Orthonormal rows alone would still allow a reflection.
 const dot=([x,y,z],[a,b,c])=>x*a+y*b+z*c;
 const [[x,y,z],[a,b,c],last]=rotation;
 const det=dot([y*c-z*b,z*a-x*c,x*b-y*a],last);
 if(!(Math.abs(det-1)<=1e-6&&rotation.every((r,i)=>rotation.every((s,j)=>
     Math.abs(dot(r,s)-(i===j?1:0))<=1e-6)))){
  throw new RangeError('Rotation must be right-handed and orthonormal.');
 }

 // C(x,y,z) = (x,z,-y). Conjugate R by C so local and world axes
 // both change. Reversing Y also swaps its lower and upper limits.
 const vector=(x,y,z)=>Object.freeze([x||0,y||0,z||0]);
 const convert=([x,y,z])=>vector(x,z,-y);
 const [u,v,w]=rotation.map(convert); // R Cᵀ
 const [lo,hi]=bounds;
 return Object.freeze({
  version:1,reviewed:true,axes:'DDD-Y-up',units:'m',converted:true,
  position:convert(position),
  rotation:Object.freeze([u,w,vector(-v[0],-v[1],-v[2])]),
  bounds:Object.freeze([vector(lo[0],lo[2],-hi[1]),vector(hi[0],hi[2],-lo[1])])
 });
}
